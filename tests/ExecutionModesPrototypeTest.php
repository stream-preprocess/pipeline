<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\Pipeline;
use function array_diff;
use function class_exists;
use function copy;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_dir;
use function is_resource;
use function mkdir;
use function realpath;
use function rename;
use function rewind;
use function rmdir;
use function scandir;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

#[CoversClass(Pipeline::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class ExecutionModesPrototypeTest extends TestCase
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

    public function testBuildModeTransformsMatchedFilesCopiesUnmatchedAndClosesAllStreams(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-src-');
        $outputDir = $this->createTemporaryDirectory('build-out-');

        $this->assertNotFalse(file_put_contents($sourceDir . '/Service.php', '<?php final class Service {}'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/view.blade.php', '<div>{{ $name }}</div>'));
        $this->assertNotFalse(file_put_contents($sourceDir . '/config.json', '{"ok":true}'));

        $pipeline = new Pipeline();
        $pipeline->transform(function (StreamResponse $response): StreamResponse {
            $source = stream_get_contents($response->getStream());
            $this->assertNotFalse($source);
            $transformed = str_replace('final class ', 'class ', $source);

            return $response->withResource($this->memoryStream($transformed));
        }, pattern: Pattern::ext('php'));

        $exclusions = [
            'php' => ['.blade.php'],
        ];
        $openedHandles = [];
        $loader = new class($openedHandles) implements HandlerInterface {
            /**
             * @param list<resource> $openedHandles
             */
            public function __construct(
                private array &$openedHandles,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(function () use ($request) {
                    $stream = fopen($request->path, 'rb');
                    if ($stream === false) {
                        throw new RuntimeException('Failed to open source file: ' . $request->path);
                    }
                    $this->openedHandles[] = $stream;

                    return $stream;
                });
            }
        };

        $transformedFiles = [];
        $copiedFiles = [];
        foreach (['Service.php', 'view.blade.php', 'config.json'] as $relativePath) {
            $sourcePath = $sourceDir . '/' . $relativePath;
            $targetPath = $outputDir . '/' . $relativePath;

            $resolved = $pipeline->resolve($sourcePath, $loader, $exclusions);
            if ($resolved === null) {
                $this->assertTrue(copy($sourcePath, $targetPath));
                $copiedFiles[] = $relativePath;
                continue;
            }

            $response = $resolved(new StreamRequest($sourcePath, 'rb'));
            $finalStream = $response->getStream();
            try {
                $contents = stream_get_contents($finalStream);
                $this->assertNotFalse($contents);
                $this->writeAtomically($targetPath, $contents);
                $transformedFiles[] = $relativePath;
            } finally {
                if (is_resource($finalStream)) {
                    fclose($finalStream);
                }
                foreach ($openedHandles as $handle) {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                }
            }
        }

        $this->assertFalse(FileWrapperState::$registered);
        $this->assertSame(['Service.php'], $transformedFiles);
        $this->assertSame(['view.blade.php', 'config.json'], $copiedFiles);
        $this->assertSame('<?php class Service {}', file_get_contents($outputDir . '/Service.php'));
        $this->assertSame('<div>{{ $name }}</div>', file_get_contents($outputDir . '/view.blade.php'));
        $this->assertSame('{"ok":true}', file_get_contents($outputDir . '/config.json'));
        $this->assertCount(1, $openedHandles);
        foreach ($openedHandles as $handle) {
            $this->assertFalse(is_resource($handle));
        }
    }

    public function testBuildModeLeavesOutputUntouchedWhenTransformFails(): void
    {
        $sourceDir = $this->createTemporaryDirectory('build-fail-src-');
        $outputDir = $this->createTemporaryDirectory('build-fail-out-');
        $sourcePath = $sourceDir . '/Broken.php';
        $targetPath = $outputDir . '/Broken.php';
        $this->assertNotFalse(file_put_contents($sourcePath, '<?php final class Broken {}'));

        $pipeline = new Pipeline();
        $pipeline->transform(static function (StreamResponse $response): never {
            throw new RuntimeException('transform failed');
        }, pattern: Pattern::ext('php'));

        $loader = new class() implements HandlerInterface {
            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(static function () use ($request) {
                    $stream = fopen($request->path, 'rb');
                    if ($stream === false) {
                        throw new RuntimeException('Failed to open source file.');
                    }

                    return $stream;
                });
            }
        };

        $resolved = $pipeline->resolve($sourcePath, $loader, []);
        $this->assertNotNull($resolved);

        try {
            $response = $resolved(new StreamRequest($sourcePath, 'rb'));
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);
            $this->writeAtomically($targetPath, $contents);
            self::fail('Transform failure must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame('transform failed', $caught->getMessage());
        }

        $this->assertFalse(file_exists($targetPath));
    }

    public function testAutoloaderModeTransformsMatchedClassAndDirectlyRequiresUnmatchedClass(): void
    {
        $sourceDir = $this->createTemporaryDirectory('autoload-src-');
        $cacheDir = $this->createTemporaryDirectory('autoload-cache-');

        $matchedClass = 'StreamPreprocess\\Pipeline\\PrototypeTransformedClass';
        $unmatchedClass = 'StreamPreprocess\\Pipeline\\PrototypeUnmatchedClass';
        $matchedFile = $sourceDir . '/PrototypeTransformedClass.php';
        $unmatchedFile = $sourceDir . '/PrototypeUnmatchedClass.inc';

        $this->assertNotFalse(file_put_contents(
            $matchedFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class PrototypeTransformedClass { public const FILE = __FILE__; }\n",
        ));
        $this->assertNotFalse(file_put_contents(
            $unmatchedFile,
            "<?php\nnamespace StreamPreprocess\\Pipeline;\nfinal class PrototypeUnmatchedClass { public const FILE = __FILE__; }\n",
        ));

        $classMap = [
            $matchedClass => $matchedFile,
            $unmatchedClass => $unmatchedFile,
        ];

        $pipeline = new Pipeline();
        $pipeline->transform(function (StreamResponse $response): StreamResponse {
            $source = stream_get_contents($response->getStream());
            $this->assertNotFalse($source);

            return $response->withResource($this->memoryStream(str_replace('final class ', 'class ', $source)));
        }, pattern: Pattern::ext('php'));

        $loader = new class() implements HandlerInterface {
            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(static function () use ($request) {
                    $stream = fopen($request->path, 'rb');
                    if ($stream === false) {
                        throw new RuntimeException('Unable to open class file.');
                    }

                    return $stream;
                });
            }
        };

        $cachedPath = $cacheDir . '/PrototypeTransformedClass.php';
        $autoloader = function (string $class) use ($classMap, $pipeline, $loader, $cachedPath): void {
            if (!isset($classMap[$class])) {
                return;
            }
            $file = $classMap[$class];
            $resolved = $pipeline->resolve($file, $loader, []);
            if ($resolved === null) {
                require $file;

                return;
            }
            $stream = $resolved(new StreamRequest($file, 'rb'))->getStream();
            try {
                $contents = stream_get_contents($stream);
                $this->assertNotFalse($contents);
            } finally {
                fclose($stream);
            }
            $this->writeAtomically($cachedPath, $contents);
            require $cachedPath;
        };

        spl_autoload_register($autoloader);
        try {
            $this->assertTrue(class_exists($matchedClass));
            $this->assertTrue(class_exists($unmatchedClass));
            $this->assertFalse(class_exists('StreamPreprocess\\Pipeline\\NonExistentPrototypeClass'));
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertFalse(FileWrapperState::$registered);
        $matchedReflection = $this->reflectLoadedClass($matchedClass);
        $this->assertFalse($matchedReflection->isFinal());
        // Writing transformed code to a cache file changes __FILE__ unless rewritten or loaded differently.
        $this->assertSame(realpath($cachedPath), $matchedReflection->getConstant('FILE'));

        $unmatchedReflection = $this->reflectLoadedClass($unmatchedClass);
        $this->assertTrue($unmatchedReflection->isFinal());
        $this->assertSame(realpath($unmatchedFile), $unmatchedReflection->getConstant('FILE'));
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

    private function writeAtomically(string $targetPath, string $contents): void
    {
        $tempPath = tempnam($this->temporaryDirectories[1], 'atomic-');
        $this->assertNotFalse($tempPath);
        $this->assertSame(strlen($contents), file_put_contents($tempPath, $contents));
        $this->assertTrue(rename($tempPath, $targetPath));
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
