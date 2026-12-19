<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use ErrorException;
use Fiber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function basename;
use function dirname;
use function error_reporting;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function get_include_path;
use function realpath;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function set_include_path;
use function str_contains;
use function str_replace;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;
use function symlink;
use function unlink;
use const E_ALL;
use const E_NOTICE;
use const E_WARNING;
use const PATH_SEPARATOR;

#[CoversClass(FileStreamWrapper::class)]
#[CoversClass(Pipe::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(Pattern\AnyOf::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class IncludeTest extends TestCase
{
    use CreatesTemporaryFiles;
    use EnsuresClassesLoaded;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testResetHasRestoredTheNativeWrapper(): void
    {
        $this->ensureClassesLoaded([
            FileWrapperState::class,
            ExtRegistry::class,
            FileStreamWrapper::class,
            Pipe::class,
        ]);
        $notice = new class() {
            public bool $alreadyNative = false;
        };
        $reporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message) use ($notice): bool {
            if ($level === E_NOTICE && str_contains($message, 'was never changed')) {
                $notice->alreadyNative = true;
            }

            return true;
        });
        try {
            Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
            Pipe::reset();
            stream_wrapper_restore('file');
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }
        $this->assertTrue($notice->alreadyNative);
    }

    public function testNativeOpenFromWrapperBypassesRegisteredWrapper(): void
    {
        $path = $this->createTemporaryFile('pipeline-native-guard-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $this->ensureClassesLoaded([
            FileWrapperState::class,
            ExtRegistry::class,
            FileStreamWrapper::class,
            NativeOpenGuard::class,
        ]);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
        try {
            $removed = stream_wrapper_unregister('file');
            $guardRegistered = stream_wrapper_register('file', NativeOpenGuard::class);
            $wrapper = new FileStreamWrapper();
            $openedPath = null;
            $opened = $wrapper->stream_open($path, 'r+', 0, $openedPath);
            $contents = $wrapper->stream_read(4);
            $wrapper->stream_close();
        } finally {
            Pipe::reset();
        }
        $this->assertTrue($removed);
        $this->assertTrue($guardRegistered);
        $this->assertTrue($opened);
        $this->assertSame('data', $contents);
    }

    public function testResetDuringNativeOpenDoesNotReinstallTheWrapper(): void
    {
        $path = $this->createTemporaryFile('pipeline-native-reset-');
        $this->assertTrue(unlink($path));
        $this->ensureClassesLoaded([
            NativeStreamOpenException::class,
            StreamRequest::class,
            StreamResponse::class,
        ]);
        $pattern = Pattern::suffix($path);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $pattern);
        $state = new class() {
            public bool $paused = false;

            public bool $alreadyNative = false;
        };
        $reporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message) use ($state): bool {
            if ($level === E_NOTICE && str_contains($message, 'was never changed')) {
                $state->alreadyNative = true;
            }
            if ($level === E_WARNING && !$state->paused) {
                $state->paused = true;
                Fiber::suspend('paused');
            }

            return true;
        });
        $fiber = new Fiber(static fn (): string|false => file_get_contents($path));
        try {
            $started = $fiber->start();
            Pipe::reset();
            $fiber->resume();
            $result = $fiber->getReturn();
            stream_wrapper_restore('file');
            $alreadyNative = $state->alreadyNative;
        } finally {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            Pipe::reset();
            @stream_wrapper_restore('file');
            restore_error_handler();
            error_reporting($reporting);
        }
        $this->assertSame('paused', $started);
        $this->assertFalse($result);
        $this->assertTrue($alreadyNative);
    }

    public function testNativeOpenBypassesRegisteredPipeline(): void
    {
        $path = $this->createTemporaryFile('pipeline-native-bypass-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $this->ensureClassesLoaded([
            FileStreamWrapper::class,
            FileWrapperState::class,
            NativeOpenGuard::class,
        ]);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
        $this->assertTrue(stream_wrapper_unregister('file'));
        $this->assertTrue(stream_wrapper_register('file', NativeOpenGuard::class));
        try {
            $stream = FileStreamWrapper::nativeOpen($path, 'r');
            $this->assertNotFalse($stream);
            try {
                $this->assertSame('data', stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
        }
    }

    public function testNativeOpenWithoutPipelineLeavesNativeWrapperActive(): void
    {
        $path = $this->createTemporaryFile('pipeline-native-inactive-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $this->ensureClassesLoaded([FileStreamWrapper::class, FileWrapperState::class, ExtRegistry::class]);
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        try {
            $stream = FileStreamWrapper::nativeOpen($path, 'r');
            $this->assertNotFalse($stream);
            $this->assertSame('data', stream_get_contents($stream));
            fclose($stream);
            Pipe::reset();
            $native = fopen($path, 'r');
            $this->assertNotFalse($native);
            $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
            fclose($native);
        } finally {
            restore_error_handler();
        }
    }

    public function testNativeOpenWithoutPipelineDoesNotReplaceAnotherWrapper(): void
    {
        $path = $this->createTemporaryFile('pipeline-foreign-wrapper-');
        $this->ensureClassesLoaded([FileStreamWrapper::class, FileWrapperState::class, NativeOpenGuard::class]);
        $this->assertTrue(stream_wrapper_unregister('file'));
        $this->assertTrue(stream_wrapper_register('file', NativeOpenGuard::class));
        try {
            $first = null;
            try {
                FileStreamWrapper::nativeOpen($path, 'r');
            } catch (RuntimeException $exception) {
                $first = $exception;
            }
            $second = null;
            try {
                fopen($path, 'r');
            } catch (RuntimeException $exception) {
                $second = $exception;
            }
        } finally {
            stream_wrapper_restore('file');
        }
        $this->assertInstanceOf(RuntimeException::class, $first);
        $this->assertSame('Native open must bypass the registered wrapper.', $first->getMessage());
        $this->assertInstanceOf(RuntimeException::class, $second);
        $this->assertSame('Native open must bypass the registered wrapper.', $second->getMessage());
    }

    public function testIncludeExecutesTransformedCodeOnEveryCallWithOriginalFileIdentity(): void
    {
        $path = $this->createTemporaryFile('pipeline-include-');
        $this->assertNotFalse(file_put_contents($path, '<?php return ["original", __FILE__, __DIR__];'));
        $canonical = realpath($path);
        $this->assertNotFalse($canonical);
        $this->registerTransformer(Pattern::suffix($path));
        try {
            $expected = ['transformed', $canonical, dirname($canonical)];
            $this->assertSame($expected, include $path);
            $this->assertSame($expected, include $path);
        } finally {
            Pipe::reset();
        }
    }

    public function testRequireOnceDeduplicatesAliasesAndDistinguishesDifferentFiles(): void
    {
        $first = $this->createTemporaryFile('pipeline-once-a-');
        $second = $this->createTemporaryFile('pipeline-once-b-');
        $link = $this->createTemporaryFile('pipeline-once-link-');
        $this->assertTrue(unlink($link));
        $this->assertTrue(symlink($first, $link));
        $this->assertNotFalse(file_put_contents($first, '<?php $GLOBALS["pipeline_include_events"][] = "original-a";'));
        $this->assertNotFalse(file_put_contents($second, '<?php $GLOBALS["pipeline_include_events"][] = "original-b";'));
        $GLOBALS['pipeline_include_events'] = [];
        $this->registerTransformer(Pattern::anyOf(Pattern::suffix($first), Pattern::suffix($second)));
        try {
            require_once $first;
            require_once dirname($first) . '/./' . basename($first);
            require_once 'file://' . $first;
            require_once $link;
            require_once $second;
            $this->assertSame(['transformed-a', 'transformed-b'], $GLOBALS['pipeline_include_events']);
        } finally {
            Pipe::reset();
            unset($GLOBALS['pipeline_include_events']);
        }
    }

    public function testIncludeResolvesFilesFromIncludePath(): void
    {
        $path = $this->createTemporaryFile('pipeline-include-path-');
        $this->assertNotFalse(file_put_contents($path, '<?php return ["original", __FILE__];'));
        $canonical = realpath($path);
        $this->assertNotFalse($canonical);
        $previous = get_include_path();
        set_include_path(dirname($path) . PATH_SEPARATOR . $previous);
        $this->registerTransformer(Pattern::suffix(basename($path)));
        try {
            $this->assertSame(['transformed', $canonical], include basename($path));
        } finally {
            Pipe::reset();
            set_include_path($previous);
        }
    }

    private function registerTransformer(PathPatternInterface $pattern): void
    {
        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $source = stream_get_contents($response->getStream());
            $this->assertNotFalse($source);
            $stream = fopen('php://temp', 'w+');
            $this->assertNotFalse($stream);
            fwrite($stream, str_replace('original', 'transformed', $source));
            rewind($stream);

            return StreamResponse::fromResource($stream);
        }, pattern: $pattern);
    }
}
