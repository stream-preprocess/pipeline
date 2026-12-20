<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use LogicException;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Internal\Pipeline as InternalPipeline;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function class_exists;
use function interface_exists;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;

final class Pipe
{
    private static ?InternalPipeline $pipeline = null;

    private static ?Pipeline $attached = null;

    private static ?HandlerInterface $nativeLoader = null;

    /**
     * Attaches a standalone Pipeline instance to the global file:// stream wrapper.
     *
     * Calling {@see Pipe::reset()} detaches the pipeline and restores the native wrapper
     * without clearing the attached Pipeline's own handlers or exclusions.
     */
    public static function attach(Pipeline $pipeline): void
    {
        self::ensureWrapperRegistered();
        self::$attached = $pipeline;
    }

    /**
     * @param Closure(StreamRequest): StreamRequest $before
     */
    public static function before(Closure $before, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::assertNotAttached();
        self::ensureWrapperRegistered();
        self::pipeline()->before($before, $priority, $pattern);
    }

    /**
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $middleware
     */
    public static function middleware(MiddlewareInterface|Closure $middleware, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::assertNotAttached();
        self::ensureWrapperRegistered();
        self::pipeline()->middleware($middleware, $priority, $pattern);
    }

    /**
     * @param TransformerInterface|Closure(StreamResponse): StreamResponse $transformer
     */
    public static function transform(TransformerInterface|Closure $transformer, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): void
    {
        self::assertNotAttached();
        self::ensureWrapperRegistered();
        self::pipeline()->transform($transformer, $priority, $pattern);
    }

    public static function reset(): void
    {
        self::$attached = null;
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
        if (self::$attached !== null) {
            return self::$attached->matches($pattern, $path);
        }

        return InternalPipeline::matchesWithExclusions($pattern, $path, ExtRegistry::snapshot());
    }

    /**
     * @internal
     * @return (Closure(StreamRequest): StreamResponse)|null
     */
    public static function resolve(string $path): ?Closure
    {
        $resolved = self::$attached !== null
            ? self::$attached->resolve($path, self::nativeLoader())
            : self::$pipeline?->resolve($path, self::nativeLoader());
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
        if (self::$attached !== null) {
            return self::$attached->process($request, $loader);
        }
        if (self::$pipeline === null) {
            return $loader->handle($request);
        }

        return self::$pipeline->process($request, $loader);
    }

    private static function assertNotAttached(): void
    {
        if (self::$attached !== null) {
            throw new LogicException('Cannot register handlers on Pipe while a Pipeline is attached. Register handlers on the Pipeline or call Pipe::reset() first.');
        }
    }

    private static function ensureWrapperRegistered(): void
    {
        if (!FileWrapperState::$registered) {
            class_exists(FileStreamWrapper::class);
            class_exists(ExtRegistry::class);
            interface_exists(HandlerInterface::class);
            class_exists(InternalPipeline::class);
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

    private static function pipeline(): InternalPipeline
    {
        return self::$pipeline ??= new InternalPipeline();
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
