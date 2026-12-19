<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use Closure;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\MiddlewareInterface;
use StreamPreprocess\Pipeline\PathPatternInterface;
use StreamPreprocess\Pipeline\Pattern\AllOf;
use StreamPreprocess\Pipeline\Pattern\AnyOf;
use StreamPreprocess\Pipeline\Pattern\Ext;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use StreamPreprocess\Pipeline\Pattern\Not;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use StreamPreprocess\Pipeline\TransformerInterface;
use function array_filter;
use function array_reverse;
use function count;
use function usort;

/**
 * @internal
 *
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
final class Pipeline
{
    /** @phpstan-var list<handler> */
    private array $handlers = [];

    /**
     * @param Closure(StreamRequest): StreamRequest $before
     */
    public function before(Closure $before, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        $this->add([
            'kind' => 'before',
            'callback' => $before,
        ], $priority, $pattern);
    }

    /**
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $middleware
     */
    public function middleware(MiddlewareInterface|Closure $middleware, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        $this->add([
            'kind' => 'middleware',
            'callback' => $middleware,
        ], $priority, $pattern);
    }

    /**
     * @param TransformerInterface|Closure(StreamResponse): StreamResponse $transformer
     */
    public function transform(TransformerInterface|Closure $transformer, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        $this->add([
            'kind' => 'transform',
            'callback' => $transformer,
        ], $priority, $pattern);
    }

    public function reset(): void
    {
        $this->handlers = [];
    }

    /**
     * @param array<string, list<string>>|null $exclusions
     */
    public function resolve(string $path, HandlerInterface $loader, ?array $exclusions = null): ?HandlerInterface
    {
        $handlers = $this->matchingHandlers($path, $exclusions ?? ExtRegistry::snapshot());
        if ($handlers === []) {
            return null;
        }

        return self::compileHandlers($handlers, $loader);
    }

    /**
     * @param array<string, list<string>>|null $exclusions
     */
    public function process(StreamRequest $request, HandlerInterface $loader, ?array $exclusions = null): StreamResponse
    {
        $resolved = $this->resolve($request->path, $loader, $exclusions);
        if ($resolved === null) {
            return $loader->handle($request);
        }

        return $resolved->handle($request);
    }

    /**
     * @param array<string, list<string>> $exclusions
     */
    public static function matchesWithExclusions(?PathPatternInterface $pattern, string $path, array $exclusions): bool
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
     * @phpstan-param registration $registration
     */
    private function add(array $registration, int|Priority $priority, ?PathPatternInterface $pattern): void
    {
        $this->handlers[] = $registration + [
            'priority' => $priority instanceof Priority ? $priority->value : $priority,
            'pattern' => $pattern,
            'order' => count($this->handlers),
        ];
    }

    /**
     * @param array<string, list<string>> $exclusions
     * @phpstan-return list<handler>
     */
    private function matchingHandlers(string $path, array $exclusions): array
    {
        $handlers = array_filter($this->handlers, static fn (array $item): bool => self::matchesWithExclusions($item['pattern'], $path, $exclusions));
        usort($handlers, static fn (array $a, array $b): int => [$a['priority'], $a['order']] <=> [$b['priority'], $b['order']]);

        return $handlers;
    }

    /**
     * @phpstan-param list<handler> $handlers
     */
    private static function compileHandlers(array $handlers, HandlerInterface $loader): HandlerInterface
    {
        $before = [];
        $transformers = [];
        foreach ($handlers as $item) {
            if ($item['kind'] === 'before') {
                $before[] = $item['callback'];
            } elseif ($item['kind'] === 'transform') {
                $transformers[] = $item['callback'];
            }
        }
        $terminal = self::createTerminal($transformers, $loader);
        foreach (array_reverse($handlers) as $item) {
            if ($item['kind'] === 'middleware') {
                $terminal = self::wrapMiddleware($item['callback'], $terminal);
            }
        }
        if ($before === []) {
            return $terminal;
        }

        return new class($before, $terminal) implements HandlerInterface {
            /**
             * @param list<Closure(StreamRequest): StreamRequest> $before
             */
            public function __construct(
                private array $before,
                private HandlerInterface $next,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                foreach ($this->before as $callback) {
                    $request = $callback($request);
                }

                return $this->next->handle($request);
            }
        };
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
