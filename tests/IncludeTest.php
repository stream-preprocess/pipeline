<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use function basename;
use function class_exists;
use function dirname;
use function fclose;
use function file_put_contents;
use function fopen;
use function fwrite;
use function get_include_path;
use function realpath;
use function rewind;
use function set_include_path;
use function str_replace;
use function stream_get_contents;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;
use function symlink;
use function unlink;
use const PATH_SEPARATOR;

#[CoversClass(FileStreamWrapper::class)]
#[CoversClass(Pipe::class)]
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

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testNativeOpenBypassesRegisteredPipeline(): void
    {
        $path = $this->createTemporaryFile('pipeline-native-bypass-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $this->assertTrue(class_exists(FileStreamWrapper::class));
        $this->assertTrue(class_exists(NativeOpenGuard::class));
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
            stream_wrapper_restore('file');
        }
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
