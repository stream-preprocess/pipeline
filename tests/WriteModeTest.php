<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fwrite;
use function stream_get_contents;
use function stream_supports_lock;
use function unlink;
use const FILE_APPEND;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

#[CoversClass(FileStreamWrapper::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class WriteModeTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    #[DataProvider('writeModes')]
    public function testWritableModesBypassPipeline(string $mode, ?string $initial, string $expected): void
    {
        $path = $this->createTemporaryFile('pipeline-write-');
        if ($initial === null) {
            $this->assertTrue(unlink($path));
        } else {
            $this->assertNotFalse(file_put_contents($path, $initial));
        }
        $this->registerFailingHandlers($path);

        try {
            $stream = fopen($path, $mode);
            $this->assertNotFalse($stream);
            try {
                $this->assertSame(3, fwrite($stream, 'new'));
            } finally {
                fclose($stream);
            }
            Pipe::reset();
            $this->assertSame($expected, file_get_contents($path));
        } finally {
            Pipe::reset();

        }
    }

    /**
     * @return iterable<string, list{string, ?string, string}>
     */
    public static function writeModes(): iterable
    {
        yield 'write' => ['w', 'original', 'new'];
        yield 'binary write' => ['wb', 'original', 'new'];
        yield 'write and read' => ['w+', 'original', 'new'];
        yield 'append' => ['a', 'original', 'originalnew'];
        yield 'append and read' => ['a+', 'original', 'originalnew'];
        yield 'read and write' => ['r+', 'original', 'newginal'];
        yield 'binary read and write' => ['rb+', 'original', 'newginal'];
        yield 'read and write binary' => ['r+b', 'original', 'newginal'];
        yield 'create without truncation' => ['c', 'original', 'newginal'];
        yield 'create without truncation and read' => ['c+', 'original', 'newginal'];
        yield 'exclusive create' => ['x', null, 'new'];
        yield 'exclusive create and read' => ['x+', null, 'new'];
    }

    public function testFilePutContentsBypassesPipelineForWriteAndAppend(): void
    {
        $path = $this->createTemporaryFile('pipeline-put-');
        $this->registerFailingHandlers($path);
        try {
            $this->assertSame(3, file_put_contents($path, 'new', LOCK_EX));
            $this->assertSame(4, file_put_contents($path, 'more', FILE_APPEND | LOCK_EX));
            Pipe::reset();
            $this->assertSame('newmore', file_get_contents($path));
        } finally {
            Pipe::reset();

        }
    }

    public function testExclusiveLockPreventsAnotherHandleFromLocking(): void
    {
        $path = $this->createTemporaryFile('pipeline-lock-');
        $this->registerFailingHandlers($path);
        try {
            $first = fopen($path, 'c+');
            $this->assertNotFalse($first);
            try {
                $second = fopen($path, 'c+');
                $this->assertNotFalse($second);
                try {
                    $this->assertTrue(stream_supports_lock($first));
                    $this->assertTrue(flock($first, LOCK_EX | LOCK_NB));
                    $this->assertFalse(flock($second, LOCK_EX | LOCK_NB));
                    $this->assertTrue(flock($first, LOCK_UN));
                    $this->assertTrue(flock($second, LOCK_EX | LOCK_NB));
                    $this->assertTrue(flock($second, LOCK_UN));
                } finally {
                    fclose($second);
                }
            } finally {
                fclose($first);
            }
        } finally {
            Pipe::reset();

        }
    }

    public function testLockSupportMatchesTransformedStream(): void
    {
        $path = $this->createTemporaryFile('pipeline-unlockable-');
        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $stream = fopen('php://temp', 'w+');
            $this->assertNotFalse($stream);

            return StreamResponse::fromResource($stream);
        }, pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, 'r');
            $this->assertNotFalse($stream);
            try {
                $this->assertFalse(stream_supports_lock($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();

        }
    }

    public function testExclusiveCreateStillFailsForExistingFile(): void
    {
        $path = $this->createTemporaryFile('pipeline-exclusive-');
        $this->assertNotFalse(file_put_contents($path, 'original'));
        $this->registerFailingHandlers($path);
        try {
            $this->assertFalse(@fopen($path, 'x'));
            Pipe::reset();
            $this->assertSame('original', file_get_contents($path));
        } finally {
            Pipe::reset();

        }
    }

    #[DataProvider('readModes')]
    public function testReadOnlyModesContinueThroughPipeline(string $mode): void
    {
        $path = $this->createTemporaryFile('pipeline-read-');
        $this->assertNotFalse(file_put_contents($path, 'original'));
        $calls = new class() {
            public int $count = 0;
        };
        Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        }, pattern: Pattern::suffix($path));
        try {
            $stream = fopen($path, $mode);
            $this->assertNotFalse($stream);
            try {
                $this->assertSame('original', stream_get_contents($stream));
                $this->assertSame(1, $calls->count);
            } finally {
                fclose($stream);
            }
        } finally {
            Pipe::reset();

        }
    }

    /**
     * @return iterable<string, list{string}>
     */
    public static function readModes(): iterable
    {
        yield 'read' => ['r'];
        yield 'binary read' => ['rb'];
    }

    private function registerFailingHandlers(string $path): void
    {
        $pattern = Pattern::suffix($path);
        Pipe::before(static function (StreamRequest $request): StreamRequest {
            self::fail('Before handler must not run for writable streams.');
        }, pattern: $pattern);
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $next): StreamResponse {
            self::fail('Middleware must not run for writable streams.');
        }, pattern: $pattern);
        Pipe::transform(static function (StreamResponse $response): StreamResponse {
            self::fail('Transformer must not run for writable streams.');
        }, pattern: $pattern);
    }
}
