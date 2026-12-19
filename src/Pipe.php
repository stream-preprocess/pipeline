<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Pattern\AllOf;
use StreamPreprocess\Pipeline\Pattern\AnyOf;
use StreamPreprocess\Pipeline\Pattern\Ext;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use StreamPreprocess\Pipeline\Pattern\Not;
use function array_filter;
use function array_reverse;
use function class_exists;
use function count;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;
use function usort;

/**
 * @phpstan-type before_registration = array{kind: 'before', callback: Closure(StreamRequest): StreamRequest}
 * @phpstan-type middleware_registration = array{kind: 'middleware', callback: MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse}
 * @phpstan-type transform_registration = array{kind: 'transform', callback: TransformerInterface|Closure(StreamResponse): StreamResponse}
 * @phpstan-type registration = before_registration|middleware_registration|transform_registration
 * @phpstan-type handler = array{
 *   kind: 'before',
 *   callback: Closure(StreamRequest): StreamRequest,
 *   priority: int,
 *   pattern: ?PathPatternInterface,
 *   order: int,
 * }|array{
 *   kind: 'middleware',
 *   callback: MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse,
 *   priority: int,
 *   pattern: ?PathPatternInterface,
 *   order: int,
 * }|array{
 *   kind: 'transform',
 *   callback: TransformerInterface|Closure(StreamResponse): StreamResponse,
 *   priority: int,
 *   pattern: ?PathPatternInterface,
 *   order: int,
 * }
 */
final class Pipe
{
    /** @phpstan-var list<handler> */
    private static array $handlers = [];

    /**
     * @param Closure(StreamRequest): StreamRequest $before
     */
    public static function before(Closure $before, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::add([
            'kind' => 'before',
            'callback' => $before,
        ], $priority, $pattern);
    }

    /**
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $middleware
     */
    public static function middleware(MiddlewareInterface|Closure $middleware, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::add([
            'kind' => 'middleware',
            'callback' => $middleware,
        ], $priority, $pattern);
    }

    /**
     * @param TransformerInterface|Closure(StreamResponse): StreamResponse $transformer
     */
    public static function transform(TransformerInterface|Closure $transformer, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::add([
            'kind' => 'transform',
            'callback' => $transformer,
        ], $priority, $pattern);
    }

    /**
     * @phpstan-param registration $registration
     */
    private static function add(array $registration, int|Priority $priority, ?PathPatternInterface $pattern): void
    {
        if (!FileWrapperState::$registered) {
            class_exists(FileStreamWrapper::class);
            class_exists(ExtRegistry::class);
            if (!stream_wrapper_unregister('file')) {
                throw new \RuntimeException('Unable to unregister file wrapper.');
            }
            if (!stream_wrapper_register('file', FileStreamWrapper::class)) {
                stream_wrapper_restore('file');
                throw new \RuntimeException('Unable to register file wrapper.');
            }
            FileWrapperState::$registered = true;
            FileWrapperState::$active = true;
        }
        self::$handlers[] = $registration + [
            'priority' => $priority instanceof Priority ? $priority->value : $priority,
            'pattern' => $pattern,
            'order' => count(self::$handlers),
        ];
    }

    public static function reset(): void
    {
        self::$handlers = [];
        ExtRegistry::reset();
        if (FileWrapperState::$registered) {
            if (FileWrapperState::$active) {
                stream_wrapper_restore('file');
            }
            FileWrapperState::$registered = false;
            FileWrapperState::$active = false;
        }
    }

    /**
     * Tests a path using the pipeline's pattern rules and current extension exclusions.
     * A null pattern matches every path.
     * Extension exclusions are captured when this call begins.
     */
    public static function matches(?PathPatternInterface $pattern, string $path): bool
    {
        return self::matchesWithExclusions($pattern, $path, ExtRegistry::snapshot());
    }

    /**
     * @param array<string, list<string>> $exclusions
     */
    private static function matchesWithExclusions(?PathPatternInterface $pattern, string $path, array $exclusions): bool
    {
        if ($pattern === null) {
            return true;
        }
        if ($pattern instanceof Ext) {
            return $pattern->matches($path) && !ExtRegistry::matchesExclusions($path, $exclusions[$pattern->extension] ?? []);
        }
        if ($pattern instanceof AllOf) {
            foreach ($pattern->patterns as $child) {
                if (!self::matchesWithExclusions($child, $path, $exclusions)) {
                    return false;
                }
            }

            return true;
        }
        if ($pattern instanceof AnyOf) {
            foreach ($pattern->patterns as $child) {
                if (self::matchesWithExclusions($child, $path, $exclusions)) {
                    return true;
                }
            }

            return false;
        }
        if ($pattern instanceof Not) {
            return !self::matchesWithExclusions($pattern->pattern, $path, $exclusions);
        }

        return $pattern->matches($path);
    }

    /**
     * @internal
     * @return (Closure(StreamRequest): StreamResponse)|null
     */
    public static function resolve(string $path): ?Closure
    {
        $handlers = self::matchingHandlers($path);
        if ($handlers === []) {
            return null;
        }

        return static fn (StreamRequest $request): StreamResponse => self::processHandlers($request, $handlers, self::nativeLoader());
    }

    /**
     * @internal
     */
    public static function process(StreamRequest $request, HandlerInterface $loader): StreamResponse
    {
        $handlers = self::matchingHandlers($request->path);
        if ($handlers === []) {
            return $loader->handle($request);
        }

        return self::processHandlers($request, $handlers, $loader);
    }

    /**
     * @phpstan-return list<handler>
     */
    private static function matchingHandlers(string $path): array
    {
        $exclusions = ExtRegistry::snapshot();
        $handlers = array_filter(self::$handlers, static fn (array $item): bool => self::matchesWithExclusions($item['pattern'], $path, $exclusions));
        usort($handlers, static fn (array $a, array $b): int => [$a['priority'], $a['order']] <=> [$b['priority'], $b['order']]);

        return $handlers;
    }

    /**
     * @phpstan-param list<handler> $handlers
     */
    private static function processHandlers(StreamRequest $request, array $handlers, HandlerInterface $loader): StreamResponse
    {
        foreach ($handlers as $item) {
            if ($item['kind'] === 'before') {
                $callback = $item['callback'];
                $request = $callback($request);
            }
        }
        $transformers = [];
        foreach ($handlers as $item) {
            if ($item['kind'] === 'transform') {
                $transformers[] = $item['callback'];
            }
        }
        $terminal = self::createTerminal($transformers, $loader);
        foreach (array_reverse($handlers) as $item) {
            if ($item['kind'] === 'middleware') {
                $terminal = self::wrapMiddleware($item['callback'], $terminal);
            }
        }

        return $terminal->handle($request);
    }

    /**
     * @param list<TransformerInterface|Closure(StreamResponse): StreamResponse> $transformers
     */
    private static function createTerminal(array $transformers, HandlerInterface $loader): HandlerInterface
    {
        return new class($transformers, $loader) implements HandlerInterface {
            /**
             * @param list<TransformerInterface|Closure(StreamResponse): StreamResponse> $transformers
             */
            public function __construct(
                private array $transformers,
                private HandlerInterface $loader,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                $response = $this->loader->handle($request);
                foreach ($this->transformers as $callback) {
                    $response = $callback instanceof TransformerInterface ? $callback->transform($response) : $callback($response);
                }

                return $response;
            }
        };
    }

    private static function nativeLoader(): HandlerInterface
    {
        return new class() implements HandlerInterface {
            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(static function () use ($request) {
                    $stream = FileStreamWrapper::nativeOpen($request->path, $request->mode, $request->options, $request->context);
                    if ($stream === false) {
                        throw new NativeStreamOpenException();
                    }

                    return $stream;
                });
            }
        };
    }

    /**
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $callback
     */
    private static function wrapMiddleware(MiddlewareInterface|Closure $callback, HandlerInterface $next): HandlerInterface
    {
        return new class($callback, $next) implements HandlerInterface {
            /**
             * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $callback
             */
            public function __construct(
                private MiddlewareInterface|Closure $callback,
                private HandlerInterface $next,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return $this->callback instanceof MiddlewareInterface ? $this->callback->process($request, $this->next) : ($this->callback)($request, $this->next);
            }
        };
    }
}
