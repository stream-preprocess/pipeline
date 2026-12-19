<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Internal\Pipeline;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function class_exists;
use function interface_exists;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;

final class Pipe
{
    private static ?Pipeline $pipeline = null;

    private static ?HandlerInterface $nativeLoader = null;

    /**
     * @param Closure(StreamRequest): StreamRequest $before
     */
    public static function before(Closure $before, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::ensureWrapperRegistered();
        self::pipeline()->before($before, $priority, $pattern);
    }

    /**
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $middleware
     */
    public static function middleware(MiddlewareInterface|Closure $middleware, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::ensureWrapperRegistered();
        self::pipeline()->middleware($middleware, $priority, $pattern);
    }

    /**
     * @param TransformerInterface|Closure(StreamResponse): StreamResponse $transformer
     */
    public static function transform(TransformerInterface|Closure $transformer, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::ensureWrapperRegistered();
        self::pipeline()->transform($transformer, $priority, $pattern);
    }

    public static function reset(): void
    {
        self::$pipeline?->reset();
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
        return Pipeline::matchesWithExclusions($pattern, $path, ExtRegistry::snapshot());
    }

    /**
     * @internal
     * @return (Closure(StreamRequest): StreamResponse)|null
     */
    public static function resolve(string $path): ?Closure
    {
        $resolved = self::$pipeline?->resolve($path, self::nativeLoader());
        if ($resolved === null) {
            return null;
        }

        return static fn (StreamRequest $request): StreamResponse => $resolved->handle($request);
    }

    /**
     * @internal
     */
    public static function process(StreamRequest $request, HandlerInterface $loader): StreamResponse
    {
        if (self::$pipeline === null) {
            return $loader->handle($request);
        }

        return self::$pipeline->process($request, $loader);
    }

    private static function ensureWrapperRegistered(): void
    {
        if (!FileWrapperState::$registered) {
            class_exists(FileStreamWrapper::class);
            class_exists(ExtRegistry::class);
            interface_exists(HandlerInterface::class);
            class_exists(Pipeline::class);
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
    }

    private static function pipeline(): Pipeline
    {
        return self::$pipeline ??= new Pipeline();
    }

    private static function nativeLoader(): HandlerInterface
    {
        return self::$nativeLoader ??= new class() implements HandlerInterface {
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
}
