<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ValueError;
use function fclose;
use function file_put_contents;
use function fopen;
use function fread;
use function fwrite;
use function implode;
use function is_resource;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_select;
use function stream_socket_pair;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

#[CoversClass(FileStreamWrapper::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class StreamCastTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testSelectOnUnmatchedFile(): void
    {
        $path = $this->createTemporaryFile('pipeline-cast-file-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: Pattern::suffix('.unmatched'));
        $stream = fopen($path, 'r');
        $this->assertNotFalse($stream);
        try {
            $read = [
                'file' => $stream,
            ];
            $write = [];
            $except = [];
            $this->assertSame(1, stream_select($read, $write, $except, 0));
            $this->assertSame([
                'file' => $stream,
            ], $read);
            $this->assertSame('data', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testSelectOnTransformedTemporaryStream(): void
    {
        $path = $this->createTemporaryFile('pipeline-cast-temp-');
        $underlying = fopen('php://temp', 'w+');
        $this->assertNotFalse($underlying);
        $this->assertSame(11, fwrite($underlying, 'transformed'));
        $this->assertTrue(rewind($underlying));
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response->withResource($underlying), pattern: Pattern::suffix($path));
        $stream = fopen($path, 'r');
        $this->assertNotFalse($stream);
        try {
            $read = [
                'file' => $stream,
            ];
            $write = [];
            $except = [];
            $this->assertSame(1, stream_select($read, $write, $except, 0));
            $this->assertSame([
                'file' => $stream,
            ], $read);
            $this->assertSame('transformed', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testTransformedMemoryStreamIsNotSelectable(): void
    {
        $path = $this->createTemporaryFile('pipeline-cast-memory-');
        $underlying = fopen('php://memory', 'w+');
        $this->assertNotFalse($underlying);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response->withResource($underlying), pattern: Pattern::suffix($path));
        $stream = fopen($path, 'r');
        $this->assertNotFalse($stream);
        try {
            $read = [$stream];
            $write = [];
            $except = [];
            $this->expectException(ValueError::class);
            @stream_select($read, $write, $except, 0);
        } finally {
            fclose($stream);
        }
    }

    public function testSelectOnTransformedSocket(): void
    {
        $path = $this->createTemporaryFile('pipeline-cast-socket-');
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response->withResource($sockets[0]), pattern: Pattern::suffix($path));
        $stream = fopen($path, 'r');
        $this->assertNotFalse($stream);
        try {
            $read = [$stream];
            $write = [];
            $except = [];
            $this->assertSame(0, stream_select($read, $write, $except, 0));
            $this->assertSame(3, fwrite($sockets[1], 'abc'));
            $read = [$stream];
            $this->assertSame(1, stream_select($read, $write, $except, 0));
            $this->assertSame('a', fread($stream, 1));
            $read = [$stream];
            $this->assertSame(1, stream_select($read, $write, $except, 0));
            $this->assertSame('bc', fread($stream, 2));
            $read = [$stream];
            $this->assertSame(0, stream_select($read, $write, $except, 0));
        } finally {
            fclose($stream);
            fclose($sockets[1]);
        }
    }

    public function testSelectCannotSeeBytesBufferedInUnderlyingSocket(): void
    {
        $path = $this->createTemporaryFile('pipeline-cast-buffered-');
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        $stream = false;
        try {
            $this->assertSame(3, fwrite($sockets[1], 'abc'));
            $this->assertSame('a', fread($sockets[0], 1));
            $this->assertSame(2, stream_get_meta_data($sockets[0])['unread_bytes']);
            $read = [$sockets[0]];
            $write = [];
            $except = [];
            $this->assertSame(1, stream_select($read, $write, $except, 0));

            Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response->withResource($sockets[0]), pattern: Pattern::suffix($path));
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            $warnings = new class() {
                /** @var list<string> */
                public array $messages = [];
            };
            set_error_handler(static function (int $level, string $message) use ($warnings): bool {
                $warnings->messages[] = $message;

                return true;
            });
            try {
                $read = [$stream];
                $this->assertSame(0, stream_select($read, $write, $except, 0));
            } finally {
                restore_error_handler();
            }
            $this->assertStringContainsString('buffered data', implode("\n", $warnings->messages));
            $this->assertSame('bc', fread($stream, 2));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_resource($sockets[0])) {
                fclose($sockets[0]);
            }
            fclose($sockets[1]);
        }
    }
}
