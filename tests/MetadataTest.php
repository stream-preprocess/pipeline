<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use function chgrp;
use function chmod;
use function chown;
use function clearstatcache;
use function error_reporting;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileatime;
use function filemtime;
use function fileperms;
use function function_exists;
use function posix_getgrgid;
use function posix_getpwuid;
use function restore_error_handler;
use function set_error_handler;
use function stat;
use function time;
use function touch;
use function unlink;
use const E_ALL;
use const STREAM_URL_STAT_QUIET;

#[CoversClass(FileStreamWrapper::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(Pipe::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class MetadataTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testUnsupportedMetadataOperationReturnsFalse(): void
    {
        $path = $this->createTemporaryFile('pipeline-metadata-unsupported-');
        $this->assertSame(8, file_put_contents($path, 'original'));
        $this->registerHandler($path, true);
        try {
            $wrapper = new FileStreamWrapper();
            $this->assertFalse($wrapper->stream_metadata($path, -1, null));
        } finally {
            Pipe::reset();
        }
    }

    #[DataProvider('matchingCases')]
    public function testChmodAndTouchPreserveFileContents(bool $matches): void
    {
        $path = $this->createTemporaryFile('pipeline-metadata-');
        $this->assertSame(8, file_put_contents($path, 'original'));
        $this->registerHandler($path, $matches);
        try {
            $this->assertTrue(chmod($path, 0640));
            clearstatcache(true, $path);
            $permissions = fileperms($path);
            $this->assertNotFalse($permissions);
            $this->assertSame(0640, $permissions & 0777);

            $this->assertTrue(touch($path, 946684800, 946684900));
            clearstatcache(true, $path);
            $this->assertSame(946684800, filemtime($path));
            $this->assertSame(946684900, fileatime($path));

            $before = time();
            $this->assertTrue(touch($path));
            clearstatcache(true, $path);
            $mtime = filemtime($path);
            $this->assertNotFalse($mtime);
            $this->assertGreaterThanOrEqual($before, $mtime);
            $this->assertLessThanOrEqual(time(), $mtime);

            Pipe::reset();
            $this->assertSame('original', file_get_contents($path));
        } finally {
            Pipe::reset();
        }
    }

    #[DataProvider('matchingCases')]
    public function testTouchCreatesMissingFileAndChmodMissingFileFails(bool $matches): void
    {
        $path = $this->createTemporaryFile('pipeline-touch-');
        $this->assertTrue(unlink($path));
        $this->registerHandler($path, $matches);
        try {
            $this->assertFalse(@chmod($path, 0600));
            $this->assertTrue(touch($path, 946684800));
            clearstatcache(true, $path);
            $this->assertTrue(file_exists($path));
            $this->assertSame(946684800, filemtime($path));
        } finally {
            Pipe::reset();
        }
    }

    public function testOwnerAndGroupOperationsMatchNativeBehavior(): void
    {
        $path = $this->createTemporaryFile('pipeline-owner-');
        $details = stat($path);
        $this->assertNotFalse($details);
        $ownerResult = @chown($path, $details['uid']);
        $groupResult = @chgrp($path, $details['gid']);
        $this->registerHandler($path, true);
        try {
            $this->assertSame($ownerResult, @chown($path, $details['uid']));
            $this->assertSame($groupResult, @chgrp($path, $details['gid']));
        } finally {
            Pipe::reset();
        }
    }

    public function testFileExistsDoesNotEmitWarningForMissingPath(): void
    {
        $path = $this->createTemporaryFile('pipeline-stat-missing-');
        $this->assertTrue(unlink($path));
        $this->registerHandler($path, true);
        $warnings = new class() {
            public int $count = 0;
        };
        set_error_handler(static function (int $level) use ($warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                ++$warnings->count;
            }

            return true;
        });
        try {
            clearstatcache(true, $path);
            $this->assertFalse(file_exists($path));
            $this->assertSame(0, $warnings->count);
        } finally {
            restore_error_handler();
            Pipe::reset();
        }
    }

    public function testUrlStatQuietFlagSuppressesMissingFileWarning(): void
    {
        $path = $this->createTemporaryFile('pipeline-stat-quiet-');
        $this->assertTrue(unlink($path));
        $this->registerHandler($path, true);
        $warnings = new class() {
            public int $count = 0;
        };
        $previousReporting = error_reporting(E_ALL);
        set_error_handler(static function (int $level) use ($warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                ++$warnings->count;
            }

            return true;
        });
        try {
            $wrapper = new FileStreamWrapper();
            $this->assertFalse($wrapper->url_stat($path, STREAM_URL_STAT_QUIET));
            $this->assertSame(0, $warnings->count);
            $this->assertFalse($wrapper->url_stat($path, 0));
            $this->assertSame(1, $warnings->count);
        } finally {
            restore_error_handler();
            error_reporting($previousReporting);
            Pipe::reset();
        }
    }

    public function testOwnerAndGroupNamesMatchNativeBehavior(): void
    {
        if (!function_exists('posix_getpwuid') || !function_exists('posix_getgrgid')) {
            self::markTestSkipped('The POSIX extension is unavailable.');
        }
        $path = $this->createTemporaryFile('pipeline-owner-name-');
        $details = stat($path);
        $this->assertNotFalse($details);
        $owner = posix_getpwuid($details['uid']);
        $group = posix_getgrgid($details['gid']);
        if ($owner === false || $group === false) {

            self::markTestSkipped('Owner or group name is unavailable.');
        }
        try {
            $ownerResult = @chown($path, $owner['name']);
            $groupResult = @chgrp($path, $group['name']);
            $this->registerHandler($path, true);
            $this->assertSame($ownerResult, @chown($path, $owner['name']));
            $this->assertSame($groupResult, @chgrp($path, $group['name']));
        } finally {
            Pipe::reset();
        }
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function matchingCases(): iterable
    {
        yield 'matching path' => [true];
        yield 'non-matching path' => [false];
    }

    private function registerHandler(string $path, bool $matches): void
    {
        Pipe::before(static function (StreamRequest $request): StreamRequest {
            self::fail('Metadata operations must not invoke pipeline handlers.');
        }, pattern: Pattern::suffix($matches ? $path : $path . '.unmatched'));
    }
}
