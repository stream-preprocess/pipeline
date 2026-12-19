<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use function basename;
use function clearstatcache;
use function dirname;
use function error_reporting;
use function fclose;
use function fflush;
use function file_put_contents;
use function fopen;
use function fseek;
use function fstat;
use function ftell;
use function ftruncate;
use function get_include_path;
use function getcwd;
use function is_link;
use function is_resource;
use function lstat;
use function realpath;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function set_include_path;
use function stat;
use function stream_context_create;
use function stream_context_get_options;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_set_timeout;
use function stream_set_write_buffer;
use function stream_socket_pair;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function symlink;
use function sys_get_temp_dir;
use function unlink;
use const E_ALL;
use const E_WARNING;
use const PATH_SEPARATOR;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_REPORT_ERRORS;
use const STREAM_SOCK_STREAM;
use const STREAM_USE_PATH;

#[CoversClass(FileStreamWrapper::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class FileStreamWrapperTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testDirectoryCallbacksArePublicAndReturnTrueOnSuccess(): void
    {
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
        try {
            $wrapper = new FileStreamWrapper();
            $this->assertTrue($wrapper->dir_opendir(sys_get_temp_dir(), 0));
            $first = $wrapper->dir_readdir();
            $this->assertNotFalse($first);
            $this->assertTrue($wrapper->dir_rewinddir());
            $this->assertSame($first, $wrapper->dir_readdir());
            $this->assertTrue($wrapper->dir_closedir());
        } finally {
            Pipe::reset();
        }
    }

    #[DataProvider('contextCases')]
    public function testNativeOpenUsesIncludePathOnlyWhenRequested(bool $withContext): void
    {
        $path = $this->createTemporaryFile('pipeline-native-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $previous = get_include_path();
        set_include_path(dirname($path) . PATH_SEPARATOR . $previous);
        $name = basename($path);
        $context = $withContext ? stream_context_create([
            'file' => [
                'marker' => 'explicit',
            ],
        ]) : null;
        $native = $context === null ? fopen($name, 'rb', true) : fopen($name, 'rb', true, $context);
        $this->assertNotFalse($native);
        $expectedOptions = stream_context_get_options($native);
        fclose($native);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        try {
            $this->assertFalse(@FileStreamWrapper::nativeOpen($name, 'rb'));
            $this->assertFalse(@FileStreamWrapper::nativeOpen($name, 'rb', 0, $context));
            $this->assertFalse(@FileStreamWrapper::nativeOpen($name, 'rb', STREAM_REPORT_ERRORS, $context));
            $stream = FileStreamWrapper::nativeOpen($name, 'rb', STREAM_USE_PATH, $context);
            $this->assertNotFalse($stream);
            try {
                $this->assertSame('data', stream_get_contents($stream));
                $this->assertSame($expectedOptions, stream_context_get_options($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
            set_include_path($previous);

        }
    }

    public function testNativeOpenPassesExplicitContextToStreamWrapper(): void
    {
        $this->assertTrue(stream_wrapper_register('pipeline-context', ContextRecordingStream::class));
        try {
            $context = stream_context_create([
                'pipeline-context' => [
                    'marker' => 'explicit',
                ],
            ]);
            Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
            $stream = FileStreamWrapper::nativeOpen('pipeline-context://source', 'rb', context: $context);
            $this->assertNotFalse($stream);
            try {
                $this->assertSame($context, ContextRecordingStream::$receivedContext);
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
            stream_wrapper_unregister('pipeline-context');
        }
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function contextCases(): iterable
    {
        yield 'default context' => [false];
        yield 'explicit context' => [true];
    }

    #[DataProvider('contextCases')]
    public function testUnmatchedReadPreservesIncludePathAndContext(bool $withContext): void
    {
        $path = $this->createTemporaryFile('pipeline-unmatched-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $previous = get_include_path();
        set_include_path(dirname($path) . PATH_SEPARATOR . $previous);
        $context = $withContext ? stream_context_create([
            'file' => [
                'marker' => 'explicit',
            ],
        ]) : null;
        try {
            $name = basename($path);
            $native = $context === null ? fopen($name, 'rb', true) : fopen($name, 'rb', true, $context);
            $this->assertNotFalse($native);
            $expectedOptions = stream_context_get_options($native);
            fclose($native);

            Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix('.unmatched'));
            $this->assertFalse($context === null ? @fopen($name, 'rb', false) : @fopen($name, 'rb', false, $context));
            $stream = $context === null ? fopen($name, 'rb', true) : fopen($name, 'rb', true, $context);
            $this->assertNotFalse($stream);
            try {
                $this->assertSame('data', stream_get_contents($stream));
                $this->assertSame($expectedOptions, stream_context_get_options($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
            set_include_path($previous);
        }
    }

    public function testUnmatchedOpenPreservesNativeFailureWarning(): void
    {
        $path = $this->createTemporaryFile('pipeline-missing-');
        $this->assertTrue(unlink($path));
        $warnings = new class() {
            /** @var list<array{int, string, bool}> */
            private array $items = [];

            public function record(int $level, string $message): void
            {
                $this->items[] = [$level, $message, (error_reporting() & $level) !== 0];
            }

            /**
             * @return list<array{int, string, bool}>
             */
            public function drain(): array
            {
                $items = $this->items;
                $this->items = [];

                return $items;
            }
        };
        $previousReporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message) use ($warnings): bool {
            $warnings->record($level, $message);

            return true;
        });
        try {
            $this->assertFalse(fopen($path, 'rb'));
            $nativeWarnings = $warnings->drain();
            $this->assertCount(1, $nativeWarnings);
            $this->assertFalse(@fopen($path, 'rb'));
            $nativeSuppressedWarnings = $warnings->drain();
            $this->assertCount(1, $nativeSuppressedWarnings);
            Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix('.unmatched'));
            $this->assertFalse(fopen($path, 'rb'));
            $pipelineWarnings = $warnings->drain();
            // PHP emits an additional wrapper failure warning after stream_open returns false.
            $this->assertCount(2, $pipelineWarnings);
            $this->assertSame([E_WARNING, $nativeWarnings[0][1], true], $pipelineWarnings[0]);
            $this->assertStringContainsString('stream_open', $pipelineWarnings[1][1]);
            $this->assertFalse(@fopen($path, 'rb'));
            $suppressedWarnings = $warnings->drain();
            $this->assertCount(2, $suppressedWarnings);
            $this->assertSame($nativeSuppressedWarnings[0], $suppressedWarnings[0]);
            $this->assertFalse($suppressedWarnings[1][2]);
        } finally {
            Pipe::reset();
            restore_error_handler();
            error_reporting($previousReporting);
        }
    }

    public function testSeekTruncateAndStatOnNativeStream(): void
    {
        $path = $this->createTemporaryFile('pipeline-seek-');
        $this->assertSame(6, file_put_contents($path, 'abcdef'));
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix('.unmatched'));
        try {
            $stream = fopen($path, 'r+');
            $this->assertNotFalse($stream);
            try {
                $this->assertSame(0, fseek($stream, 2));
                $this->assertSame(2, ftell($stream));
                $this->assertSame('cdef', stream_get_contents($stream));
                $this->assertTrue(ftruncate($stream, 3));
                $this->assertTrue(fflush($stream));
                $info = fstat($stream);
                $this->assertNotFalse($info);
                $this->assertSame(3, $info['size']);
                $this->assertTrue(rewind($stream));
                $this->assertSame('abc', stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();

        }
    }

    public function testStatAndLstatDistinguishSymlinkFromTarget(): void
    {
        $path = $this->createTemporaryFile('pipeline-stat-');
        $link = $this->createTemporaryFile('pipeline-link-');
        $this->assertTrue(unlink($link));
        $this->assertTrue(symlink($path, $link));
        $targetStat = stat($path);
        $linkStat = lstat($link);
        $this->assertNotFalse($targetStat);
        $this->assertNotFalse($linkStat);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        try {
            clearstatcache(true, $link);
            $actualStat = stat($link);
            $this->assertNotFalse($actualStat);
            $this->assertSame($targetStat['ino'], $actualStat['ino']);
            clearstatcache(true, $link);
            $actualLstat = lstat($link);
            $this->assertNotFalse($actualLstat);
            $this->assertSame($linkStat['ino'], $actualLstat['ino']);
            clearstatcache(true, $link);
            $this->assertTrue(is_link($link));
        } finally {
            Pipe::reset();
        }
    }

    public function testStreamOptionsAreForwardedToUnderlyingSocket(): void
    {
        $path = $this->createTemporaryFile('pipeline-socket-');
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => StreamResponse::fromResource($sockets[0]), pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            try {
                $this->assertTrue(stream_set_blocking($stream, false));
                $this->assertTrue(stream_set_blocking($stream, true));
                $this->assertTrue(stream_set_timeout($stream, 1, 1000));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
            fclose($sockets[1]);
        }
    }

    public function testClosingWrapperClosesUnderlyingStream(): void
    {
        $path = $this->createTemporaryFile('pipeline-close-');
        $underlying = fopen('php://temp', 'w+');
        $this->assertNotFalse($underlying);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => StreamResponse::fromResource($underlying), pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            $this->assertTrue(fclose($stream));
            $this->assertFalse(is_resource($underlying));
        } finally {
            Pipe::reset();
            if (is_resource($underlying)) {
                fclose($underlying);
            }
        }
    }

    public function testWriteBufferResultMatchesUnderlyingStream(): void
    {
        $path = $this->createTemporaryFile('pipeline-buffer-');
        $native = fopen($path, 'r+');
        $this->assertNotFalse($native);
        $expected = stream_set_write_buffer($native, 1024);
        fclose($native);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r+');
            $this->assertNotFalse($stream);
            try {
                $this->assertSame($expected, stream_set_write_buffer($stream, 1024));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
        }
    }

    public function testWriteBufferSizeIsForwardedWhenUnderlyingStreamSupportsIt(): void
    {
        $path = $this->createTemporaryFile('pipeline-buffer-supported-');
        BufferRecordingStream::$bufferSize = null;
        $this->assertTrue(stream_wrapper_register('pipeline-buffer-test', BufferRecordingStream::class));
        $underlying = fopen('pipeline-buffer-test://resource', 'w');
        $this->assertNotFalse($underlying);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => StreamResponse::fromResource($underlying), pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            try {
                $this->assertSame(0, stream_set_write_buffer($stream, 1024));
                $this->assertSame(1024, BufferRecordingStream::$bufferSize);
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
            stream_wrapper_unregister('pipeline-buffer-test');
        }
    }

    public function testReadBufferResultMatchesNativeFile(): void
    {
        $path = $this->createTemporaryFile('pipeline-read-buffer-');
        $native = fopen($path, 'r');
        $this->assertNotFalse($native);
        $expected = [stream_set_read_buffer($native, 1024), stream_set_read_buffer($native, 0)];
        fclose($native);
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            try {
                $this->assertSame($expected, [stream_set_read_buffer($stream, 1024), stream_set_read_buffer($stream, 0)]);
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
        }
    }

    public function testReadBufferSizeAndFailureAreForwardedToUnderlyingStream(): void
    {
        $path = $this->createTemporaryFile('pipeline-read-buffer-delegate-');
        BufferRecordingStream::$bufferSize = null;
        BufferRecordingStream::$allowReadBuffer = true;
        $this->assertTrue(stream_wrapper_register('pipeline-read-buffer-test', BufferRecordingStream::class));
        $underlying = fopen('pipeline-read-buffer-test://resource', 'r');
        $this->assertNotFalse($underlying);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => StreamResponse::fromResource($underlying), pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            try {
                $this->assertSame(0, stream_set_read_buffer($stream, 2048));
                $this->assertSame(2048, BufferRecordingStream::$bufferSize);
                BufferRecordingStream::$allowReadBuffer = false;
                $this->assertNotSame(0, stream_set_read_buffer($stream, 512));
                $this->assertSame(512, BufferRecordingStream::$bufferSize);
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();
            stream_wrapper_unregister('pipeline-read-buffer-test');
        }
    }

    public function testClosingWrapperAfterUnderlyingStreamIsClosed(): void
    {
        $path = $this->createTemporaryFile('pipeline-close-external-');
        $underlying = fopen('php://temp', 'w+');
        $this->assertNotFalse($underlying);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => StreamResponse::fromResource($underlying), pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            $this->assertTrue(fclose($underlying));
            $this->assertTrue(fclose($stream));
        } finally {
            Pipe::reset();
        }
    }

    public function testOpenedPathRespectsIncludePathFlagAndFileUri(): void
    {
        $cwd = getcwd();
        $this->assertNotFalse($cwd);
        $local = $this->createTemporaryFile('pipeline-opened-', $cwd);
        $name = basename($local);
        $included = $this->trackTemporaryFile(sys_get_temp_dir() . '/' . $name);
        $this->assertSame(7, file_put_contents($local, 'current'));
        $this->assertSame(7, file_put_contents($included, 'include'));
        $previous = get_include_path();
        set_include_path(sys_get_temp_dir());
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix($name));
        try {
            $wrapper = new FileStreamWrapper();
            $opened = null;
            $this->assertTrue($wrapper->stream_open($name, 'r', 0, $opened));
            $this->assertSame(realpath($local), $opened);
            $wrapper->stream_close();

            $wrapper = new FileStreamWrapper();
            $opened = null;
            $this->assertTrue($wrapper->stream_open($name, 'r', STREAM_USE_PATH, $opened));
            $this->assertSame(realpath($included), $opened);
            $wrapper->stream_close();

            $wrapper = new FileStreamWrapper();
            $opened = null;
            $this->assertTrue($wrapper->stream_open('file://' . $local, 'r', 0, $opened));
            $this->assertSame(realpath($local), $opened);
            $wrapper->stream_close();
        } finally {
            Pipe::reset();
            set_include_path($previous);
        }
    }
}
