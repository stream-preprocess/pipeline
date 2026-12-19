<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function closedir;
use function error_reporting;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function opendir;
use function readdir;
use function rename;
use function restore_error_handler;
use function rewind;
use function rewinddir;
use function set_error_handler;
use function stream_context_create;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;
use function sys_get_temp_dir;
use function unlink;
use const E_ALL;

#[CoversClass(Pipe::class)]
#[CoversClass(Internal\Pipeline::class)]
#[CoversClass(FileStreamWrapper::class)]
#[CoversClass(StreamRequest::class)]
#[CoversClass(StreamResponse::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\AllOf::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Not::class)]
#[UsesClass(Pattern\Suffix::class)]
#[RunTestsInSeparateProcesses]
final class PipelineTest extends TestCase
{
    use CreatesTemporaryFiles;
    use EnsuresClassesLoaded;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    #[DataProvider('patternMatchCases')]
    public function testRegisteredPatternsAreEvaluatedOncePerRead(bool $matches): void
    {
        $path = $this->createTemporaryFile('pipeline-match-once-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $pattern = new class($path, $matches) implements PathPatternInterface {
            public int $calls = 0;

            public function __construct(
                private string $path,
                private bool $result,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path === $this->path) {
                    ++$this->calls;
                }

                return $path === $this->path && $this->result;
            }
        };
        $secondPattern = clone $pattern;
        $calls = new class() {
            public int $count = 0;
        };
        $handler = static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        };
        Pipe::before($handler, pattern: $pattern);
        Pipe::before($handler, pattern: $secondPattern);

        $this->assertSame('data', file_get_contents($path));
        $this->assertSame(1, $pattern->calls);
        $this->assertSame(1, $secondPattern->calls);
        $this->assertSame($matches ? 2 : 0, $calls->count);
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function patternMatchCases(): iterable
    {
        yield 'matched' => [true];
        yield 'unmatched' => [false];
    }

    public function testEmptyAllOfMatchesAnyPath(): void
    {
        $this->assertTrue(Pipe::matches(Pattern::allOf(), 'example.php'));
    }

    public function testAllOfUsesRegistryAwareMatchingForNegatedExtension(): void
    {
        ExtRegistry::get('php')->exclude('.blade.php');
        $pattern = Pattern::allOf(Pattern::not(Pattern::ext('php')));

        $this->assertTrue(Pipe::matches($pattern, 'view.blade.php'));
        $this->assertFalse(Pipe::matches($pattern, 'view.php'));
    }

    public function testResetRestoresNativeWrapperAndAllowsRegistrationAgain(): void
    {
        $path = $this->createTemporaryFile('pipeline-reset-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $calls = new class() {
            public int $count = 0;
        };
        $handler = static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        };
        try {
            Pipe::before($handler, pattern: Pattern::suffix($path));
            $this->assertTrue(FileWrapperState::$active);
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);
            Pipe::reset();
            $this->assertFalse(FileWrapperState::$active);
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);
            $native = fopen($path, 'r');
            $this->assertNotFalse($native);
            $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
            fclose($native);
            Pipe::before($handler, pattern: Pattern::suffix($path));
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(2, $calls->count);
        } finally {
            Pipe::reset();

        }
    }

    public function testExistingFileWrapperIsReplacedAndResetRestoresNativeWrapper(): void
    {
        $path = $this->createTemporaryFile('pipeline-previous-wrapper-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $pattern = Pattern::suffix($path);
        $calls = new class() {
            public int $count = 0;
        };
        $handler = static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        };
        $this->ensureClassesLoaded([
            NativeOpenGuard::class,
            FileStreamWrapper::class,
            FileWrapperState::class,
            HandlerInterface::class,
            Internal\Pipeline::class,
            StreamRequest::class,
            StreamResponse::class,
            ExtRegistry::class,
            Priority::class,
            Pipe::class,
        ]);
        $pipelineInstalled = false;
        try {
            $removed = stream_wrapper_unregister('file');
            $registered = stream_wrapper_register('file', NativeOpenGuard::class);
            $previousError = null;
            try {
                file_get_contents($path);
            } catch (\RuntimeException $error) {
                $previousError = $error;
            }
            Pipe::before($handler, pattern: $pattern);
            $pipelineInstalled = true;
            $this->assertTrue($removed);
            $this->assertTrue($registered);
            $this->assertInstanceOf(\RuntimeException::class, $previousError);
            $this->assertSame('Native open must bypass the registered wrapper.', $previousError->getMessage());
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);

            Pipe::reset();
            $native = fopen($path, 'r');
            $this->assertNotFalse($native);
            try {
                $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
            } finally {
                fclose($native);
            }
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);
        } finally {
            Pipe::reset();
            if (!$pipelineInstalled) {
                stream_wrapper_restore('file');
            }
        }
    }

    public function testTransformOrderingAndRegistry(): void
    {
        $temporaryPath = $this->createTemporaryFile('pipeline');
        $path = $this->trackTemporaryFile($temporaryPath . '.php');
        $this->assertTrue(rename($temporaryPath, $path));
        file_put_contents($path, 'start');
        $transform = function (string $suffix): \Closure {
            return function (StreamResponse $response) use ($suffix): StreamResponse {
                $stream = fopen('php://temp', 'w+');
                $this->assertNotFalse($stream);
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);
                fwrite($stream, $contents . $suffix);
                rewind($stream);

                return StreamResponse::fromResource($stream);
            };
        };
        Pipe::transform($transform('final'), Priority::Final, Pattern::allOf(Pattern::ext('php'), Pattern::suffix($path)));
        Pipe::transform($transform('macro'), Priority::Macro, Pattern::allOf(Pattern::ext('php'), Pattern::suffix($path)));
        self::assertSame('startmacrofinal', file_get_contents($path));
        ExtRegistry::get('php')->exclude('.php');
        self::assertSame('start', file_get_contents($path));
        Pipe::transform($transform('suffix'), pattern: Pattern::suffix($path));
        self::assertSame('startsuffix', file_get_contents($path));

    }

    public function testMiddlewareShortCircuitsLoaderAndTransform(): void
    {
        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            $stream = fopen('php://temp', 'w+');
            $this->assertNotFalse($stream);
            fwrite($stream, 'cached');
            rewind($stream);

            return StreamResponse::fromResource($stream);
        }, pattern: Pattern::suffix('.cached'));
        Pipe::transform(static function (StreamResponse $response): StreamResponse { self::fail('Transform must not run'); }, pattern: Pattern::suffix('.cached'));
        self::assertSame('cached', file_get_contents('/nonexistent.cached'));
    }

    public function testTransformerObjectRunsBeforeClosureByPriority(): void
    {
        $path = $this->createTemporaryFile('pipeline-transform-');
        $this->assertNotFalse(file_put_contents($path, 'original'));
        $transformer = new class() implements TransformerInterface {
            public int $calls = 0;

            public function transform(StreamResponse $response): StreamResponse
            {
                ++$this->calls;

                return $response->withAttribute('transformed', true);
            }
        };
        $pattern = Pattern::suffix($path);
        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $this->assertTrue($response->getAttribute('transformed'));

            return $response;
        }, Priority::Final, $pattern);
        Pipe::transform($transformer, Priority::Macro, $pattern);
        $this->assertSame('original', file_get_contents($path));
        $this->assertSame(1, $transformer->calls);
    }

    public function testMiddlewareWrapsInPriorityAndRegistrationOrder(): void
    {
        $path = $this->createTemporaryFile('pipeline-order-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        $pattern = Pattern::suffix($path);
        $middleware = static function (string $name) use ($events): \Closure {
            return static function (StreamRequest $request, HandlerInterface $next) use ($events, $name): StreamResponse {
                $events->items[] = $name . ':before';
                $response = $next->handle($request);
                $events->items[] = $name . ':after';

                return $response;
            };
        };
        Pipe::middleware($middleware('late'), 10, $pattern);
        Pipe::middleware($middleware('first'), 0, $pattern);
        Pipe::middleware($middleware('second'), 0, $pattern);
        Pipe::transform(static function (StreamResponse $response) use ($events): StreamResponse {
            $events->items[] = 'transform';

            return $response;
        }, pattern: $pattern);
        try {
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame([
                'first:before', 'second:before', 'late:before', 'transform',
                'late:after', 'second:after', 'first:after',
            ], $events->items);
        } finally {
            Pipe::reset();

        }
    }

    public function testBeforeHandlersRunInPriorityAndRegistrationOrder(): void
    {
        $path = $this->createTemporaryFile('pipeline-before-order-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };
        $pattern = Pattern::suffix($path);
        foreach ([
            'late' => 30,
            'first' => 0,
            'middle' => 10,
            'second' => 0,
        ] as $name => $priority) {
            Pipe::before(static function (StreamRequest $request) use ($events, $name): StreamRequest {
                $events->items[] = $name;

                return $request;
            }, $priority, $pattern);
        }
        try {
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(['first', 'second', 'middle', 'late'], $events->items);
        } finally {
            Pipe::reset();

        }
    }

    public function testBeforeClosurePassesAttributesToMiddlewareObject(): void
    {
        $path = $this->createTemporaryFile('pipeline-attribute-test-');
        $pattern = Pattern::suffix($path);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request->withAttribute('marker', 'present'), pattern: $pattern);
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $middleware = new class(StreamResponse::fromResource($stream)) implements MiddlewareInterface {
            public ?StreamRequest $request = null;

            public function __construct(
                private readonly StreamResponse $response,
            ) {
            }

            public function process(StreamRequest $request, HandlerInterface $handler): StreamResponse
            {
                $this->request = $request;

                return $this->response;
            }
        };
        Pipe::middleware($middleware, pattern: $pattern);
        $this->assertSame('', file_get_contents($path));
        $this->assertNotNull($middleware->request);
        $this->assertSame('present', $middleware->request->getAttribute('marker'));
    }

    public function testLazyResponseEvaluatedAfterResetLeavesNativeWrapperActive(): void
    {
        $path = $this->createTemporaryFile('pipeline-lazy-after-reset-');
        $this->assertSame(8, file_put_contents($path, 'original'));
        $replacement = fopen('php://temp', 'w+');
        $this->assertNotFalse($replacement);
        $this->assertSame(11, fwrite($replacement, 'replacement'));
        $this->assertTrue(rewind($replacement));
        $captured = new class() {
            public ?StreamResponse $response = null;
        };
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $next) use ($captured, $replacement): StreamResponse {
            $captured->response = $next->handle($request);

            return StreamResponse::fromResource($replacement);
        }, pattern: Pattern::suffix($path));
        $this->assertSame('replacement', file_get_contents($path));
        $this->assertNotNull($captured->response);

        Pipe::reset();
        $original = $captured->response->getStream();
        try {
            $this->assertSame('original', stream_get_contents($original));
        } finally {
            fclose($original);
        }
        $native = fopen($path, 'r');
        $this->assertNotFalse($native);
        $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
        fclose($native);

        $calls = new class() {
            public int $count = 0;
        };
        Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        }, pattern: Pattern::suffix($path));
        $this->assertSame('original', file_get_contents($path));
        $this->assertSame(1, $calls->count);
    }

    public function testErrorFromMiddlewarePropagatesAndOpeningStateIsRestored(): void
    {
        $error = new \Error('middleware failure');
        $calls = 0;
        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next) use ($error, &$calls): StreamResponse {
            if (++$calls === 1) {
                throw $error;
            }
            $stream = fopen('php://temp', 'w+');
            $this->assertNotFalse($stream);
            fwrite($stream, 'recovered');
            rewind($stream);

            return StreamResponse::fromResource($stream);
        }, pattern: Pattern::suffix('/pipeline-error-test'));

        try {
            file_get_contents('/pipeline-error-test');
            self::fail('The middleware error must propagate.');
        } catch (\Error $caught) {
            $this->assertSame($error, $caught);
        }

        $this->assertSame('recovered', file_get_contents('/pipeline-error-test'));
        $this->assertSame(2, $calls);
    }

    public function testMiddlewareExceptionPropagates(): void
    {
        $exception = new \RuntimeException('middleware failure');
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $next) use ($exception): StreamResponse {
            throw $exception;
        }, pattern: Pattern::suffix('/pipeline-exception-test'));

        try {
            file_get_contents('/pipeline-exception-test');
            self::fail('The middleware exception must propagate.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function testMissingNativeFileReturnsFalseAndRespectsSuppression(): void
    {
        $path = $this->createTemporaryFile('pipeline-missing-');
        $this->assertTrue(unlink($path));
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        $warnings = new class() {
            public int $count = 0;

            public string $first = '';
        };
        $previousReporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message) use ($warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                ++$warnings->count;
                if ($warnings->count === 1) {
                    $warnings->first = $message;
                }
            }

            return true;
        });
        try {
            $this->assertFalse(file_get_contents($path));
            $this->assertGreaterThan(0, $warnings->count);
            $this->assertStringContainsString('Failed to open stream', $warnings->first);
            $warningCount = $warnings->count;
            $this->assertFalse(@file_get_contents($path));
            $this->assertSame($warningCount, $warnings->count);
        } finally {
            restore_error_handler();
            error_reporting($previousReporting);
        }
    }

    public function testMiddlewareCanRecoverFromNativeOpenFailure(): void
    {
        $path = $this->createTemporaryFile('pipeline-recover-');
        $this->assertTrue(unlink($path));
        Pipe::middleware(function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            try {
                $response = $next->handle($request);
                $response->getStream();

                return $response;
            } catch (NativeStreamOpenException) {
                $stream = fopen('php://temp', 'w+');
                $this->assertNotFalse($stream);
                fwrite($stream, 'fallback');
                rewind($stream);

                return StreamResponse::fromResource($stream);
            }
        }, pattern: Pattern::suffix($path));

        $this->assertSame('fallback', @file_get_contents($path));
    }

    public function testExceptionFromNativeWarningHandlerPropagates(): void
    {
        $path = $this->createTemporaryFile('pipeline-warning-');
        $this->assertTrue(unlink($path));
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        $exception = new ErrorException('native warning');
        set_error_handler(static function () use ($exception): never {
            throw $exception;
        });
        try {
            file_get_contents($path);
            self::fail('The warning handler exception must propagate.');
        } catch (ErrorException $caught) {
            $this->assertSame($exception, $caught);
        } finally {
            restore_error_handler();
        }
    }

    public function testDirectoryStreamCanBeOpenedReadRewoundAndClosed(): void
    {
        $path = $this->createTemporaryFile('pipeline-dir-');
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));

        $this->assertFalse(@opendir($path));
        $directory = opendir(sys_get_temp_dir());
        $this->assertNotFalse($directory);
        $first = readdir($directory);
        $this->assertNotFalse($first);
        rewinddir($directory);
        $this->assertSame($first, readdir($directory));
        closedir($directory);
    }

    public function testExplicitContextReachesMiddleware(): void
    {
        $path = $this->createTemporaryFile('pipeline-context-');
        $this->assertNotFalse(file_put_contents($path, 'contents'));
        $context = stream_context_create([
            'file' => [
                'marker' => 'explicit',
            ],
        ]);
        $seen = null;
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $next) use (&$seen): StreamResponse {
            $seen = $request->context;

            return $next->handle($request);
        }, pattern: Pattern::suffix($path));
        $this->assertSame('contents', file_get_contents($path, false, $context));
        $this->assertSame($context, $seen);
    }
}
