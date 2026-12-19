<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use Fiber;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function implode;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function stream_get_meta_data;
use function unlink;

#[CoversClass(FileStreamWrapper::class)]
#[CoversClass(Pipe::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\AnyOf::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class FiberTest extends TestCase
{
    use CreatesTemporaryFiles;
    use EnsuresClassesLoaded;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testFibersCanReadWhenEachPipelineInvocationFinishesBeforeSwitching(): void
    {
        $firstPath = $this->createTemporaryFile('pipeline-fiber-first-');
        $secondPath = $this->createTemporaryFile('pipeline-fiber-second-');
        $this->assertSame(5, file_put_contents($firstPath, 'first'));
        $this->assertSame(6, file_put_contents($secondPath, 'second'));
        $calls = new class() {
            /** @var list<string> */
            public array $paths = [];
        };
        $pattern = Pattern::anyOf(Pattern::suffix($firstPath), Pattern::suffix($secondPath));
        Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
            $calls->paths[] = $request->path;

            return $request;
        }, pattern: $pattern);
        $first = new Fiber(static function () use ($firstPath): void {
            Fiber::suspend(file_get_contents($firstPath));
        });
        $second = new Fiber(static fn (): string|false => file_get_contents($secondPath));
        try {
            $this->assertSame('first', $first->start());
            $second->start();
            $this->assertSame('second', $second->getReturn());
            $first->resume();
            $this->assertSame([$firstPath, $secondPath], $calls->paths);
            Pipe::reset();
            $native = fopen($firstPath, 'r');
            $this->assertNotFalse($native);
            $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
            fclose($native);
        } finally {
            if ($first->isSuspended()) {
                $first->resume();
            }
            Pipe::reset();
        }
    }

    public function testConcurrentReadsBothRunHandlersWhileFirstFiberIsSuspended(): void
    {
        $firstPath = $this->createTemporaryFile('pipeline-fiber-first-');
        $secondPath = $this->createTemporaryFile('pipeline-fiber-second-');
        $this->assertSame(5, file_put_contents($firstPath, 'first'));
        $this->assertSame(6, file_put_contents($secondPath, 'second'));
        $calls = new class() {
            /** @var list<string> */
            public array $paths = [];
        };
        $pattern = Pattern::anyOf(Pattern::suffix($firstPath), Pattern::suffix($secondPath));
        Pipe::before(static function (StreamRequest $request) use ($firstPath, $calls): StreamRequest {
            $calls->paths[] = $request->path;
            if ($request->path === $firstPath) {
                Fiber::suspend('paused');
            }

            return $request;
        }, pattern: $pattern);
        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $stream = fopen('php://temp', 'w+');
            $this->assertNotFalse($stream);
            $this->assertSame(11, fwrite($stream, 'transformed'));
            $this->assertTrue(rewind($stream));

            return $response->withResource($stream);
        }, pattern: $pattern);

        $first = new Fiber(static fn (): string|false => file_get_contents($firstPath));
        $second = new Fiber(static fn (): string|false => file_get_contents($secondPath));
        try {
            $this->assertSame('paused', $first->start());
            $second->start();
            $this->assertSame('transformed', $second->getReturn());
            $this->assertSame([$firstPath, $secondPath], $calls->paths);
            $first->resume();
            $this->assertSame('transformed', $first->getReturn());
        } finally {
            if ($first->isSuspended()) {
                $first->resume();
            }
            Pipe::reset();
        }
    }

    public function testNestedReadInSameFiberBypassesHandlersWithoutSkippingLaterReads(): void
    {
        $outerPath = $this->createTemporaryFile('pipeline-fiber-outer-');
        $innerPath = $this->createTemporaryFile('pipeline-fiber-inner-');
        $this->assertSame(5, file_put_contents($outerPath, 'outer'));
        $this->assertSame(5, file_put_contents($innerPath, 'inner'));
        $state = new class() {
            /** @var list<string> */
            public array $paths = [];

            public string|false $nested = false;
        };
        $pattern = Pattern::anyOf(Pattern::suffix($outerPath), Pattern::suffix($innerPath));
        Pipe::before(static function (StreamRequest $request) use ($outerPath, $innerPath, $state): StreamRequest {
            $state->paths[] = $request->path;
            if ($request->path === $outerPath) {
                $state->nested = file_get_contents($innerPath);
            }

            return $request;
        }, pattern: $pattern);
        $fiber = new Fiber(static fn (): string|false => file_get_contents($outerPath));
        $fiber->start();
        $this->assertSame('outer', $fiber->getReturn());
        $this->assertSame('inner', $state->nested);
        $this->assertSame([$outerPath], $state->paths);
        $this->assertSame('inner', file_get_contents($innerPath));
        $this->assertSame([$outerPath, $innerPath], $state->paths);
    }

    public function testInterleavedFibersPreserveReentrancyState(): void
    {
        $outerPath = $this->createTemporaryFile('pipeline-fiber-interleaved-outer-');
        $innerPath = $this->createTemporaryFile('pipeline-fiber-interleaved-inner-');
        $otherPath = $this->createTemporaryFile('pipeline-fiber-interleaved-other-');
        $this->assertSame(5, file_put_contents($outerPath, 'outer'));
        $this->assertSame(5, file_put_contents($innerPath, 'inner'));
        $this->assertSame(5, file_put_contents($otherPath, 'other'));
        $state = new class() {
            /** @var list<string> */
            public array $paths = [];

            public string|false $nested = false;
        };
        $pattern = Pattern::anyOf(Pattern::suffix($outerPath), Pattern::suffix($innerPath), Pattern::suffix($otherPath));
        Pipe::before(static function (StreamRequest $request) use ($outerPath, $innerPath, $state): StreamRequest {
            $state->paths[] = $request->path;
            if ($request->path === $outerPath) {
                Fiber::suspend('paused');
                $state->nested = file_get_contents($innerPath);
            }

            return $request;
        }, pattern: $pattern);
        $first = new Fiber(static fn (): string|false => file_get_contents($outerPath));
        $second = new Fiber(static fn (): string|false => file_get_contents($otherPath));
        try {
            $this->assertSame('paused', $first->start());
            $second->start();
            $this->assertSame('other', $second->getReturn());
            $first->resume();
            $this->assertSame('outer', $first->getReturn());
            $this->assertSame('inner', $state->nested);
            $this->assertSame([$outerPath, $otherPath], $state->paths);
            $this->assertSame('inner', file_get_contents($innerPath));
            $this->assertSame([$outerPath, $otherPath, $innerPath], $state->paths);
        } finally {
            if ($first->isSuspended()) {
                $first->resume();
            }
            Pipe::reset();
        }
    }

    public function testCompletedReadDoesNotKeepIdleFiberInReentrancyMap(): void
    {
        $path = $this->createTemporaryFile('pipeline-fiber-idle-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        $fiber = new Fiber(static function () use ($path): void {
            Fiber::suspend(file_get_contents($path));
        });
        try {
            $this->assertSame('data', $fiber->start());
            $isTracked = Closure::bind(static function () use ($fiber): bool {
                return isset(self::$fiberOpenDepths[$fiber]);
            }, null, FileStreamWrapper::class);
            $this->assertFalse($isTracked());
        } finally {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            Pipe::reset();
        }
    }

    public function testRegistrationAfterResetRemainsActiveWhenSuspendedReadResumes(): void
    {
        $path = $this->createTemporaryFile('pipeline-fiber-reregister-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $pattern = Pattern::suffix($path);
        $calls = new class() {
            public int $count = 0;
        };
        Pipe::before(static function (StreamRequest $request): StreamRequest {
            Fiber::suspend('paused');

            return $request;
        }, pattern: $pattern);
        $fiber = new Fiber(static fn (): string|false => file_get_contents($path));
        try {
            $this->assertSame('paused', $fiber->start());
            Pipe::reset();
            Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
                ++$calls->count;

                return $request;
            }, pattern: $pattern);
            $fiber->resume();
            $this->assertSame('data', $fiber->getReturn());
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);
        } finally {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            Pipe::reset();
        }
    }

    public function testExceptionAfterFiberSuspensionDoesNotAffectOtherReads(): void
    {
        $firstPath = $this->createTemporaryFile('pipeline-fiber-error-');
        $secondPath = $this->createTemporaryFile('pipeline-fiber-recovery-');
        $this->assertSame(5, file_put_contents($firstPath, 'first'));
        $this->assertSame(6, file_put_contents($secondPath, 'second'));
        $error = new LogicException('handler failed');
        $calls = new class() {
            /** @var list<string> */
            public array $paths = [];
        };
        $pattern = Pattern::anyOf(Pattern::suffix($firstPath), Pattern::suffix($secondPath));
        Pipe::before(static function (StreamRequest $request) use ($firstPath, $error, $calls): StreamRequest {
            $calls->paths[] = $request->path;
            if ($request->path === $firstPath) {
                Fiber::suspend('paused');
                throw $error;
            }

            return $request;
        }, pattern: $pattern);
        $first = new Fiber(static fn (): string|false => file_get_contents($firstPath));
        $second = new Fiber(static fn (): string|false => file_get_contents($secondPath));
        $this->assertSame('paused', $first->start());
        $second->start();
        $this->assertSame('second', $second->getReturn());
        $caught = null;
        try {
            $first->resume();
        } catch (LogicException $exception) {
            $caught = $exception;
        }
        $this->assertSame($error, $caught);
        $this->assertSame('second', file_get_contents($secondPath));
        $this->assertSame([$firstPath, $secondPath, $secondPath], $calls->paths);
    }

    public function testResetDuringSuspendedReadKeepsNativeWrapperAfterResume(): void
    {
        $path = $this->createTemporaryFile('pipeline-fiber-reset-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        Pipe::before(static function (StreamRequest $request): StreamRequest {
            Fiber::suspend('paused');

            return $request;
        }, pattern: Pattern::suffix($path));
        $fiber = new Fiber(static fn (): string|false => file_get_contents($path));
        try {
            $this->assertSame('paused', $fiber->start());
            Pipe::reset();
            $native = fopen($path, 'r');
            $this->assertNotFalse($native);
            $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
            fclose($native);

            $fiber->resume();
            $this->assertSame('data', $fiber->getReturn());
            $afterResume = fopen($path, 'r');
            $this->assertNotFalse($afterResume);
            $this->assertSame('plainfile', stream_get_meta_data($afterResume)['wrapper_type']);
            fclose($afterResume);
        } finally {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            Pipe::reset();
        }
    }

    #[DataProvider('patternResetCases')]
    public function testResetDuringPatternEvaluationPreservesHandlerSnapshot(bool $matches, bool $reregister): void
    {
        $this->ensureClassesLoaded([NativeStreamOpenException::class, StreamRequest::class, StreamResponse::class]);
        $path = $this->createTemporaryFile('pipeline-fiber-pattern-reset-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $firstPattern = new class($path, $matches) implements PathPatternInterface {
            public int $calls = 0;

            public function __construct(
                private string $path,
                private bool $matches,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path !== $this->path) {
                    return false;
                }
                ++$this->calls;
                Fiber::suspend('matching');

                return $this->matches;
            }
        };
        $secondPattern = new class($path, $matches) implements PathPatternInterface {
            public int $calls = 0;

            public function __construct(
                private string $path,
                private bool $matches,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path !== $this->path) {
                    return false;
                }
                ++$this->calls;

                return $this->matches;
            }
        };
        $calls = new class() {
            public int $old = 0;

            public int $new = 0;
        };
        $oldHandler = static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->old;

            return $request;
        };
        Pipe::before($oldHandler, pattern: $firstPattern);
        Pipe::before($oldHandler, pattern: $secondPattern);

        $reading = new Fiber(static fn (): string|false => file_get_contents($path));
        $resetting = new Fiber(static function () use ($path, $reregister, $calls): string|false {
            Pipe::reset();
            $nativeResult = file_get_contents($path);
            if ($reregister) {
                Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
                    ++$calls->new;

                    return $request;
                }, pattern: Pattern::suffix($path));
            }

            return $nativeResult;
        });
        try {
            $this->assertSame('matching', $reading->start());
            $this->assertSame(1, $firstPattern->calls);
            $this->assertSame(0, $secondPattern->calls);
            $resetting->start();
            $this->assertSame('data', $resetting->getReturn());
            $this->assertSame(0, $calls->old);
            $this->assertSame(0, $calls->new);

            $reading->resume();
            $this->assertSame('data', $reading->getReturn());
            $this->assertSame(1, $firstPattern->calls);
            $this->assertSame(1, $secondPattern->calls);
            $this->assertSame($matches ? 2 : 0, $calls->old);
            $this->assertSame(0, $calls->new);

            $this->assertSame('data', file_get_contents($path));
            $this->assertSame($matches ? 2 : 0, $calls->old);
            $this->assertSame($reregister ? 1 : 0, $calls->new);
            if (!$reregister) {
                $native = fopen($path, 'r');
                $this->assertNotFalse($native);
                $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
                fclose($native);
            }
        } finally {
            if ($reading->isSuspended()) {
                $reading->resume();
            }
            Pipe::reset();
        }
    }

    /**
     * @return iterable<string, list{bool, bool}>
     */
    public static function patternResetCases(): iterable
    {
        yield 'matched, reset' => [true, false];
        yield 'unmatched, reset' => [false, false];
        yield 'matched, reset and register' => [true, true];
        yield 'unmatched, reset and register' => [false, true];
    }

    public function testResetDuringPatternEvaluationPreservesExclusionsAndNewRegistrationUsesResetState(): void
    {
        $this->ensureClassesLoaded([NativeStreamOpenException::class, StreamRequest::class, StreamResponse::class]);
        $path = $this->trackTemporaryFile($this->createTemporaryFile('pipeline-fiber-exclusion-') . '.php');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $extension = Pattern::ext('php');
        ExtRegistry::get('php')->exclude('.php');
        $this->assertFalse(Pipe::matches($extension, $path));
        $pattern = new class($path) implements PathPatternInterface {
            public function __construct(
                private string $path,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path === $this->path) {
                    Fiber::suspend('matching');
                }

                return false;
            }
        };
        $calls = new class() {
            public int $old = 0;

            public int $new = 0;
        };
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $pattern);
        Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->old;

            return $request;
        }, pattern: $extension);
        $reading = new Fiber(static fn (): string|false => file_get_contents($path));
        $resetting = new Fiber(static function () use ($calls, $extension): void {
            Pipe::reset();
            Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
                ++$calls->new;

                return $request;
            }, pattern: $extension);
        });
        try {
            $this->assertSame('matching', $reading->start());
            $resetting->start();
            $reading->resume();
            $this->assertSame('data', $reading->getReturn());
            $this->assertSame(0, $calls->old);
            $this->assertSame(0, $calls->new);
            $this->assertTrue(Pipe::matches($extension, $path));
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(0, $calls->old);
            $this->assertSame(1, $calls->new);
        } finally {
            if ($reading->isSuspended()) {
                $reading->resume();
            }
            Pipe::reset();
        }
    }

    public function testExclusionAddedDuringPatternEvaluationAppliesToLaterReads(): void
    {
        $this->ensureClassesLoaded([NativeStreamOpenException::class, StreamRequest::class, StreamResponse::class]);
        $path = $this->trackTemporaryFile($this->createTemporaryFile('pipeline-fiber-exclusion-add-') . '.php');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $registry = ExtRegistry::get('php');
        $pattern = new class($path) implements PathPatternInterface {
            private bool $paused = false;

            public function __construct(
                private string $path,
            ) {
            }

            public function matches(string $path): bool
            {
                if ($path === $this->path && !$this->paused) {
                    $this->paused = true;
                    Fiber::suspend('matching');
                }

                return false;
            }
        };
        $calls = new class() {
            public int $count = 0;
        };
        $extension = Pattern::ext('php');
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $pattern);
        Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        }, pattern: $extension);
        $reading = new Fiber(static fn (): string|false => file_get_contents($path));
        $changing = new Fiber(static function () use ($registry): void {
            $registry->exclude('.php');
        });
        try {
            $this->assertSame('matching', $reading->start());
            $changing->start();
            $reading->resume();
            $this->assertSame('data', $reading->getReturn());
            $this->assertSame(1, $calls->count);
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);
        } finally {
            if ($reading->isSuspended()) {
                $reading->resume();
            }
            Pipe::reset();
        }
    }

    public function testResetDuringSuspendedNativeOpenKeepsNativeWrapperAfterResume(): void
    {
        $missingPath = $this->createTemporaryFile('pipeline-fiber-native-missing-');
        $this->assertTrue(unlink($missingPath));
        $otherPath = $this->createTemporaryFile('pipeline-fiber-native-other-');
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($missingPath));
        $state = new class() {
            public bool $paused = false;

            /** @var list<string> */
            public array $warnings = [];
        };
        set_error_handler(static function (int $level, string $message) use ($state): bool {
            $state->warnings[] = $message;
            if (!$state->paused) {
                $state->paused = true;
                Fiber::suspend('native warning');
            }

            return true;
        });
        $fiber = new Fiber(static fn (): string|false => file_get_contents($missingPath));
        try {
            $this->assertSame('native warning', $fiber->start());
            Pipe::reset();
            $fiber->resume();
            $this->assertFalse($fiber->getReturn());
            $native = fopen($otherPath, 'r');
            $this->assertNotFalse($native);
            $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
            fclose($native);
            $this->assertStringNotContainsString('nothing to restore', implode("\n", $state->warnings));
        } finally {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            restore_error_handler();
            Pipe::reset();
        }
    }
}
