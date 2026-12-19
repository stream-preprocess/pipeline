<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function rename;
use function rewind;
use function stream_context_create;
use function stream_get_contents;
use function strlen;
use function unlink;

#[CoversClass(Pipe::class)]
#[CoversClass(Internal\Pipeline::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\AllOf::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class DirectExecutionComparisonTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    /**
     * @return iterable<string, list{'wrapper'|'direct'}>
     */
    public static function executionModes(): iterable
    {
        yield 'stream wrapper' => ['wrapper'];
        yield 'direct process' => ['direct'];
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testExecutionOrderMatchesBetweenWrapperAndDirectExecution(string $mode): void
    {
        $path = $this->createTemporaryFile('compare-order-');
        $this->assertSame(4, file_put_contents($path, 'base'));
        $pattern = Pattern::suffix($path);

        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };

        Pipe::before(static function (StreamRequest $request) use ($events): StreamRequest {
            $events->items[] = 'before:late';

            return $request;
        }, 10, $pattern);
        Pipe::before(static function (StreamRequest $request) use ($events): StreamRequest {
            $events->items[] = 'before:first';

            return $request;
        }, 0, $pattern);
        Pipe::before(static function (StreamRequest $request) use ($events): StreamRequest {
            $events->items[] = 'before:second';

            return $request;
        }, 0, $pattern);

        $middleware = static function (string $name) use ($events): \Closure {
            return static function (StreamRequest $request, HandlerInterface $next) use ($events, $name): StreamResponse {
                $events->items[] = 'middleware:' . $name . ':before';
                $response = $next->handle($request);
                $events->items[] = 'middleware:' . $name . ':after';

                return $response;
            };
        };
        Pipe::middleware($middleware('late'), 10, $pattern);
        Pipe::middleware($middleware('first'), 0, $pattern);
        Pipe::middleware($middleware('second'), 0, $pattern);

        $transform = function (string $name) use ($events): \Closure {
            return function (StreamResponse $response) use ($events, $name): StreamResponse {
                $events->items[] = 'transform:' . $name;
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return StreamResponse::fromResource($this->memoryStream($contents . '|' . $name));
            };
        };
        Pipe::transform($transform('final'), Priority::Final, $pattern);
        Pipe::transform($transform('macro'), Priority::Macro, $pattern);
        Pipe::transform($transform('normal'), Priority::Normal, $pattern);

        $result = $this->execute($mode, $path, $this->lazyMemoryLoader('base'));

        $this->assertSame('base|macro|normal|final', $result);
        $this->assertSame([
            'before:first',
            'before:second',
            'before:late',
            'middleware:first:before',
            'middleware:second:before',
            'middleware:late:before',
            'transform:macro',
            'transform:normal',
            'transform:final',
            'middleware:late:after',
            'middleware:second:after',
            'middleware:first:after',
        ], $events->items);
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testUnmatchedPathBypassesAllHandlers(string $mode): void
    {
        $path = $this->createTemporaryFile('compare-unmatched-');
        $this->assertSame(8, file_put_contents($path, 'original'));
        $otherPattern = Pattern::suffix('.never-matches');

        Pipe::before(static function (StreamRequest $request): StreamRequest {
            self::fail('Unmatched before must not run.');
        }, pattern: $otherPattern);
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            self::fail('Unmatched middleware must not run.');
        }, pattern: $otherPattern);
        Pipe::transform(static function (StreamResponse $response): StreamResponse {
            self::fail('Unmatched transform must not run.');
        }, pattern: $otherPattern);

        $loaderCalls = 0;
        $receivedRequest = null;
        $loader = new class($loaderCalls, $receivedRequest, $this->memoryStream('original')) implements HandlerInterface {
            /**
             * @param resource $stream
             */
            public function __construct(
                private int &$calls,
                private ?StreamRequest &$received,
                private mixed $stream,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                ++$this->calls;
                $this->received = $request;

                return StreamResponse::fromResource($this->stream);
            }
        };

        $result = $this->execute($mode, $path, $loader);

        $this->assertSame('original', $result);
        if ($mode === 'direct') {
            $this->assertSame(1, $loaderCalls);
            $this->assertNotNull($receivedRequest);
            $this->assertSame($path, $receivedRequest->path);
        } else {
            $this->assertSame(0, $loaderCalls);
        }
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testMiddlewareShortCircuitSkipsLoaderAndTransforms(string $mode): void
    {
        $path = '/nonexistent-compare-short-circuit.php';
        $pattern = Pattern::suffix($path);

        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            return StreamResponse::fromResource($this->memoryStream('short-circuited'));
        }, pattern: $pattern);
        Pipe::transform(static function (StreamResponse $response): StreamResponse {
            self::fail('Transform must not run when middleware short-circuits.');
        }, pattern: $pattern);

        $loader = new class() implements HandlerInterface {
            public function handle(StreamRequest $request): StreamResponse
            {
                TestCase::fail('Loader must not run when middleware short-circuits.');
            }
        };

        $this->assertSame('short-circuited', $this->execute($mode, $path, $loader));
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testBeforeChangesRequestWithoutRematchingPatterns(string $mode): void
    {
        $originalPath = $this->createTemporaryFile('compare-before-orig-');
        $redirectedPath = $this->createTemporaryFile('compare-before-dest-');
        $this->assertSame(4, file_put_contents($originalPath, 'orig'));
        $this->assertSame(10, file_put_contents($redirectedPath, 'redirected'));

        $context = stream_context_create([
            'file' => [
                'marker' => 'updated',
            ],
        ]);
        $seenByMiddleware = null;
        $seenByLoader = null;

        Pipe::before(
            static fn (StreamRequest $request): StreamRequest => new StreamRequest(
                $redirectedPath,
                $request->mode,
                $request->options,
                [
                    'from' => $request->path,
                ],
                $context,
            ),
            pattern: Pattern::suffix($originalPath),
        );
        Pipe::middleware(
            static function (StreamRequest $request, HandlerInterface $next) use (&$seenByMiddleware): StreamResponse {
                $seenByMiddleware = $request;

                return $next->handle($request);
            },
            pattern: Pattern::suffix($originalPath),
        );
        Pipe::transform(
            static function (StreamResponse $response): StreamResponse {
                self::fail('Handlers matching only the redirected path must not run.');
            },
            pattern: Pattern::suffix($redirectedPath),
        );

        $loader = new class($seenByLoader, $this->memoryStream('redirected')) implements HandlerInterface {
            /**
             * @param resource $stream
             */
            public function __construct(
                private ?StreamRequest &$seen,
                private mixed $stream,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                $this->seen = $request;

                return StreamResponse::fromResource($this->stream);
            }
        };

        $result = $this->execute($mode, $originalPath, $loader);

        $this->assertSame('redirected', $result);
        $this->assertNotNull($seenByMiddleware);
        $this->assertSame($redirectedPath, $seenByMiddleware->path);
        $this->assertSame($originalPath, $seenByMiddleware->getAttribute('from'));
        $this->assertSame($context, $seenByMiddleware->context);
        if ($mode === 'direct') {
            $this->assertSame($seenByMiddleware, $seenByLoader);
        }
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testLazyLoaderIsSkippedWhenMiddlewareReplacesResponse(string $mode): void
    {
        $path = $this->createTemporaryFile('compare-lazy-skip-');
        $this->assertTrue(unlink($path));
        $pattern = Pattern::suffix($path);

        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            $next->handle($request);

            return StreamResponse::fromResource($this->memoryStream('replaced'));
        }, pattern: $pattern);

        $loaderOpened = 0;
        $loader = new class($loaderOpened) implements HandlerInterface {
            public function __construct(
                private int &$opened,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(function (): never {
                    ++$this->opened;
                    throw new RuntimeException('Lazy loader must not be evaluated.');
                });
            }
        };

        $this->assertSame('replaced', $this->execute($mode, $path, $loader));
        $this->assertSame(0, $loaderOpened);
    }

    public function testDirectExecutionDefersLazyLoaderUntilGetStreamAndPropagatesFailures(): void
    {
        $path = '/virtual/lazy-failure.php';
        $pattern = Pattern::suffix($path);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $pattern);

        $failure = new RuntimeException('open failed');
        $loader = new class($failure) implements HandlerInterface {
            public int $opened = 0;

            public function __construct(
                private RuntimeException $failure,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(function (): never {
                    ++$this->opened;
                    throw $this->failure;
                });
            }
        };

        $response = Pipe::process(new StreamRequest($path), $loader);
        $this->assertSame(0, $loader->opened);

        try {
            $response->getStream();
            self::fail('Lazy loader failure must propagate on getStream().');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }
        $this->assertSame(1, $loader->opened);
    }

    public function testDirectExecutionPropagatesImmediateLoaderFailureBeforeTransforms(): void
    {
        $path = '/virtual/eager-failure.php';
        $pattern = Pattern::suffix($path);
        Pipe::transform(static function (StreamResponse $response): StreamResponse {
            self::fail('Transform must not run when loader fails eagerly.');
        }, pattern: $pattern);

        $failure = new RuntimeException('eager failure');
        $loader = new class($failure) implements HandlerInterface {
            public function __construct(
                private RuntimeException $failure,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                throw $this->failure;
            }
        };

        try {
            Pipe::process(new StreamRequest($path), $loader);
            self::fail('Eager loader failure must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testMiddlewareCanRecoverFromLazyLoaderFailure(string $mode): void
    {
        $path = $this->createTemporaryFile('compare-recover-');
        $this->assertTrue(unlink($path));
        $pattern = Pattern::suffix($path);

        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            try {
                $response = $next->handle($request);
                $response->getStream();

                return $response;
            } catch (NativeStreamOpenException) {
                return StreamResponse::fromResource($this->memoryStream('recovered'));
            }
        }, pattern: $pattern);

        $loader = new class() implements HandlerInterface {
            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(static function (): never {
                    throw new NativeStreamOpenException('simulated failure');
                });
            }
        };

        $result = $mode === 'wrapper'
            ? @file_get_contents($path)
            : $this->execute('direct', $path, $loader);

        $this->assertSame('recovered', $result);
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testExclusionAddedDuringPatternEvaluationUsesSnapshot(string $mode): void
    {
        $temporaryPath = $this->createTemporaryFile('compare-snapshot-');
        $path = $this->trackTemporaryFile($temporaryPath . '.php');
        $this->assertTrue(rename($temporaryPath, $path));
        $this->assertSame(4, file_put_contents($path, 'body'));

        $mutatingPattern = new class($path) implements PathPatternInterface {
            public function __construct(
                private string $target,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path === $this->target) {
                    ExtRegistry::get('php')->exclude('.php');
                }

                return false;
            }
        };

        $transformCalls = 0;
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $mutatingPattern);
        Pipe::transform(function (StreamResponse $response) use (&$transformCalls): StreamResponse {
            ++$transformCalls;
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':transformed'));
        }, pattern: Pattern::allOf(Pattern::ext('php'), Pattern::suffix($path)));

        $first = $this->execute($mode, $path, $this->lazyMemoryLoader('body'));
        $second = $this->execute($mode, $path, $this->lazyMemoryLoader('body'));

        $this->assertSame('body:transformed', $first);
        $this->assertSame('body', $second);
        $this->assertSame(1, $transformCalls);
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testResetDuringEvaluationDoesNotAbortInFlightPipeline(string $mode): void
    {
        $path = $this->createTemporaryFile('compare-reset-mid-');
        $this->assertSame(4, file_put_contents($path, 'body'));
        $pattern = Pattern::suffix($path);

        $transformCalls = 0;
        Pipe::before(static function (StreamRequest $request): StreamRequest {
            Pipe::reset();

            return $request;
        }, pattern: $pattern);
        Pipe::transform(function (StreamResponse $response) use (&$transformCalls): StreamResponse {
            ++$transformCalls;
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':done'));
        }, pattern: $pattern);

        $first = $this->execute($mode, $path, $this->lazyMemoryLoader('body'));
        $second = $this->execute($mode, $path, $this->lazyMemoryLoader('body'));

        $this->assertSame('body:done', $first);
        $this->assertSame('body', $second);
        $this->assertSame(1, $transformCalls);
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    #[DataProvider('executionModes')]
    public function testResetDuringPatternEvaluationUsesHandlerSnapshot(string $mode): void
    {
        $path = $this->createTemporaryFile('compare-reset-pattern-');
        $this->assertSame(4, file_put_contents($path, 'body'));

        $resettingPattern = new class($path) implements PathPatternInterface {
            public function __construct(
                private string $target,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path === $this->target) {
                    Pipe::reset();
                }

                return false;
            }
        };

        $transformCalls = 0;
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $resettingPattern);
        Pipe::transform(function (StreamResponse $response) use (&$transformCalls): StreamResponse {
            ++$transformCalls;
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':done'));
        }, pattern: Pattern::suffix($path));

        $first = $this->execute($mode, $path, $this->lazyMemoryLoader('body'));
        $second = $this->execute($mode, $path, $this->lazyMemoryLoader('body'));

        $this->assertSame('body:done', $first);
        $this->assertSame('body', $second);
        $this->assertSame(1, $transformCalls);
    }

    /**
     * @param 'wrapper'|'direct' $mode
     */
    private function execute(string $mode, string $path, HandlerInterface $loader): string
    {
        if ($mode === 'wrapper') {
            $contents = file_get_contents($path);
            $this->assertNotFalse($contents);

            return $contents;
        }

        $stream = Pipe::process(new StreamRequest($path), $loader)->getStream();
        try {
            $contents = stream_get_contents($stream);
            $this->assertNotFalse($contents);

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    private function lazyMemoryLoader(string $contents): HandlerInterface
    {
        return new class($contents, $this) implements HandlerInterface {
            public function __construct(
                private string $contents,
                private DirectExecutionComparisonTest $test,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(fn () => $this->test->createMemoryStream($this->contents));
            }
        };
    }

    /**
     * @return resource
     */
    public function createMemoryStream(string $contents): mixed
    {
        return $this->memoryStream($contents);
    }

    /**
     * @return resource
     */
    private function memoryStream(string $contents): mixed
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $this->assertSame(strlen($contents), fwrite($stream, $contents));
        $this->assertTrue(rewind($stream));

        return $stream;
    }
}
