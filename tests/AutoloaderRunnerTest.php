<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\AtomicFileWriter;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;
use function array_diff;
use function class_exists;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_dir;
use function mkdir;
use function realpath;
use function rewind;
use function rmdir;
use function scandir;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

#[CoversClass(AutoloaderRunner::class)]
#[UsesClass(AtomicFileWriter::class)]
#[UsesClass(FileLoader::class)]
#[UsesClass(Pipeline::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class AutoloaderRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
        $this->temporaryDirectories = [];
    }

    public function testRegisterPrependTransformsMatchedClassBypassesUnmatchedAndDelegatesUnknown(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-runner-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-runner-cache-');

        $matchedClass = 'StreamPreprocess\\Pipeline\\AutoloadMatchedSample';
        $unmatchedClass = 'StreamPreprocess\\Pipeline\\AutoloadUnmatchedSample';
        $fallbackClass = 'StreamPreprocess\\Pipeline\\AutoloadFallbackSample';

        $matchedFile = $sourceDir . '/AutoloadMatchedSample.php';
        $unmatchedFile = $sourceDir . '/AutoloadUnmatchedSample.inc';
        $fallbackFile = $sourceDir . '/AutoloadFallbackSample.php';

        $this->assertNotFalse(file_put_contents(
            $matchedFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadMatchedSample { public const FILE = __FILE__; }\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $unmatchedFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadUnmatchedSample { public const FILE = __FILE__; }\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $fallbackFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class AutoloadFallbackSample {}\n",
        ));

        $fallbackCalls = 0;
        $fallbackLoader = static function (string $class) use ($fallbackClass, $fallbackFile, $matchedClass, $matchedFile, &$fallbackCalls): void {
            ++$fallbackCalls;
            if ($class === $fallbackClass) {
                require_once $fallbackFile;
            } elseif ($class === $matchedClass) {
                require_once $matchedFile;
            }
        };

        $classMap = [
            $matchedClass => $matchedFile,
            $unmatchedClass => $unmatchedFile,
        ];
        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $source = stream_get_contents($response->getStream());
                $this->assertNotFalse($source);

                return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $source)));
            }, pattern: Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): string|false => $classMap[$class] ?? false,
            $cacheDir,
        );

        spl_autoload_register($fallbackLoader);
        $this->assertFalse($runner->isRegistered());
        $runner->register();
        // Calling register() twice is idempotent.
        $runner->register();
        $this->assertTrue($runner->isRegistered());
        try {
            $this->assertTrue(class_exists($matchedClass));
            $this->assertTrue(class_exists($unmatchedClass));
            $this->assertTrue(class_exists($fallbackClass));
            $this->assertFalse(class_exists('StreamPreprocess\\Pipeline\\CompletelyMissingSample'));
        } finally {
            $runner->unregister();
            // Calling unregister() twice is safe.
            $runner->unregister();
            spl_autoload_unregister($fallbackLoader);
        }

        $this->assertFalse($runner->isRegistered());
        $this->assertFalse(FileWrapperState::$registered);
        // Matched class was intercepted before fallbackLoader could run.
        $matchedReflection = $this->reflectLoadedClass($matchedClass);
        $this->assertFalse($matchedReflection->isFinal());
        $matchedConstFile = $matchedReflection->getConstant('FILE');
        $this->assertIsString($matchedConstFile);
        $this->assertNotSame(realpath($matchedFile), $matchedConstFile);

        // Unmatched class was required directly from its original path.
        $unmatchedReflection = $this->reflectLoadedClass($unmatchedClass);
        $this->assertTrue($unmatchedReflection->isFinal());
        $this->assertSame(realpath($unmatchedFile), $unmatchedReflection->getConstant('FILE'));

        // Fallback class was delegated to the existing autoloader.
        $this->assertTrue($this->reflectLoadedClass($fallbackClass)->isFinal());
        $this->assertGreaterThanOrEqual(1, $fallbackCalls);
    }

    public function testLoadClassSkipsAlreadyDeclaredClassAndMissingFiles(): void
    {
        $cacheDir = $this->createTemporaryDirectory('autoload-declared-cache-');
        $counter = new class() {
            public int $calls = 0;
        };

        $runner = new AutoloaderRunner(
            new Pipeline(),
            static function (string $class) use ($counter): string {
                ++$counter->calls;

                return '/path/that/does/not/exist.php';
            },
            $cacheDir,
        );

        // Already declared class must not invoke resolver.
        $this->assertFalse($runner->loadClass(self::class));
        $this->assertSame(0, $counter->calls);

        // Missing file returned by resolver delegates safely by returning false.
        $this->assertFalse($runner->loadClass('StreamPreprocess\\Pipeline\\NeverExistsClass'));
        $this->assertSame(1, $counter->calls);
    }

    public function testTransformFailurePropagatesWithoutWritingCacheFile(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-fail-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-fail-cache-');
        $brokenClass = 'StreamPreprocess\\Pipeline\\AutoloadBrokenSample';
        $brokenFile = $sourceDir . '/AutoloadBrokenSample.php';
        $this->assertNotFalse(file_put_contents($brokenFile, "<?php\nnamespace StreamPreprocess\\Pipeline;\nclass AutoloadBrokenSample {}\n"));

        $pipeline = (new Pipeline())
            ->transform(static function (StreamResponse $response): never {
                $response->getStream();
                throw new RuntimeException('autoload transform failed');
            }, pattern: Pattern::ext('php'));

        $runner = new AutoloaderRunner(
            $pipeline,
            static fn (string $class): ?string => $class === $brokenClass ? $brokenFile : null,
            $cacheDir,
        );

        try {
            $runner->loadClass($brokenClass);
            self::fail('Transform failure must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame('autoload transform failed', $caught->getMessage());
        }

        $entries = scandir($cacheDir);
        $this->assertNotFalse($entries);
        $this->assertSame([], array_diff($entries, ['.', '..']));
    }

    public function testConstructorRejectsEmptyCacheDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AutoloaderRunner(new Pipeline(), static fn (string $class): ?string => null, '');
    }

    /**
     * @return ReflectionClass<object>
     */
    private function reflectLoadedClass(string $class): ReflectionClass
    {
        if (!class_exists($class, false)) {
            self::fail('Class must be loaded: ' . $class);
        }

        return new ReflectionClass($class);
    }

    private function createTemporaryDirectory(string $prefix): string
    {
        $directory = sys_get_temp_dir() . '/' . $prefix . uniqid('', true);
        $this->assertTrue(mkdir($directory, 0777, true));
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $entries = scandir($directory);
        if ($entries !== false) {
            foreach (array_diff($entries, ['.', '..']) as $entry) {
                $path = $directory . '/' . $entry;
                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } else {
                    unlink($path);
                }
            }
        }
        rmdir($directory);
    }

    /**
     * @return resource
     */
    private function memoryStream(string $contents): mixed
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $this->assertSame(strlen($contents), fwrite($stream, $contents));
        $this->assertTrue(rewind($stream));

        return $stream;
    }
}
