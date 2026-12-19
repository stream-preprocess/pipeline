<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use Fiber;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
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
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\AnyOf::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class FiberTest extends TestCase
{
    use CreatesTemporaryFiles;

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
