<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function fclose;
use function file_put_contents;
use function function_exists;
use function json_decode;
use function proc_close;
use function proc_open;
use function realpath;
use function stream_get_contents;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

#[CoversNothing]
final class OpCacheTest extends TestCase
{
    use CreatesTemporaryFiles;

    #[DataProvider('cacheModes')]
    public function testIncludeAndRequireOnceWithOpcache(bool $warm): void
    {
        if (!function_exists('opcache_get_status')) {
            self::markTestSkipped('The OPcache extension is unavailable.');
        }
        $includePath = $this->createTemporaryFile('pipeline-opcache-include-');
        $requirePath = $this->createTemporaryFile('pipeline-opcache-require-');
        $includeSource = '<?php $GLOBALS["opcache_fixture_events"][] = "original-include"; return ["original-include", __FILE__];';
        $requireSource = '<?php $GLOBALS["opcache_fixture_events"][] = "original-require"; return ["original-require", __FILE__];';
        $this->assertNotFalse(file_put_contents($includePath, $includeSource));
        $this->assertNotFalse(file_put_contents($requirePath, $requireSource));
        $canonicalInclude = realpath($includePath);
        $canonicalRequire = realpath($requirePath);
        $this->assertNotFalse($canonicalInclude);
        $this->assertNotFalse($canonicalRequire);

        $process = proc_open([
            PHP_BINARY,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.validate_timestamps=1',
            __DIR__ . '/fixtures/opcache-scenario.php',
            $canonicalInclude,
            $canonicalRequire,
            $warm ? 'warm' : 'cold',
        ], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $this->assertSame(0, $exitCode, $stderr === false ? '' : $stderr);
        $this->assertNotFalse($stdout);

        $prefix = $warm ? 'original' : 'transformed';
        $this->assertSame([
            'enabled' => true,
            'cached_before' => [$warm, $warm],
            'includes' => [[$prefix . '-include', $canonicalInclude], [$prefix . '-include', $canonicalInclude]],
            'requires' => [[$prefix . '-require', $canonicalRequire], true],
            'events' => [$prefix . '-include', $prefix . '-include', $prefix . '-require'],
            'transforms' => $warm ? 0 : 3,
        ], json_decode($stdout, true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function cacheModes(): iterable
    {
        yield 'not cached before registration' => [false];
        yield 'cached before registration' => [true];
    }
}
