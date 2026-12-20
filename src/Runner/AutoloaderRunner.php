<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\AtomicFileWriter;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\StreamRequest;
use function basename;
use function class_exists;
use function enum_exists;
use function fclose;
use function hash;
use function interface_exists;
use function is_file;
use function is_resource;
use function realpath;
use function rtrim;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function stream_get_contents;
use function trait_exists;
use const DIRECTORY_SEPARATOR;

/**
 * Autoloader runner that intercepts class loading through a standalone {@see Pipeline}
 * without registering a global file:// stream wrapper.
 *
 * Matched class files are transformed, written atomically into the cache directory,
 * and required from the cached path (so __FILE__ and __DIR__ reflect the cached file).
 * Unmatched class files are required directly from their original path.
 * Raw include/require calls and non-class files are not intercepted.
 */
final class AutoloaderRunner
{
    /** @var (Closure(string): void)|null */
    private ?Closure $registeredCallback = null;

    /**
     * @param Closure(string): (string|false|null) $fileResolver Resolves a class name to a file path (e.g. Composer's ClassLoader::findFile(...)).
     */
    public function __construct(
        private readonly Pipeline $pipeline,
        private readonly Closure $fileResolver,
        private readonly string $cacheDir,
    ) {
        if ($this->cacheDir === '') {
            throw new InvalidArgumentException('Cache directory must not be empty.');
        }
    }

    public function register(bool $prepend = true): void
    {
        if ($this->registeredCallback !== null) {
            return;
        }
        $callback = function (string $class): void {
            $this->loadClass($class);
        };
        spl_autoload_register($callback, true, $prepend);
        $this->registeredCallback = $callback;
    }

    public function unregister(): void
    {
        if ($this->registeredCallback === null) {
            return;
        }
        spl_autoload_unregister($this->registeredCallback);
        $this->registeredCallback = null;
    }

    public function isRegistered(): bool
    {
        return $this->registeredCallback !== null;
    }

    public function loadClass(string $class): bool
    {
        if (self::isDeclared($class)) {
            return false;
        }

        $file = ($this->fileResolver)($class);
        if ($file === false || $file === null || $file === '' || !is_file($file)) {
            return false;
        }

        $loader = new FileLoader();
        $resolved = $this->pipeline->resolve($file, $loader);
        if ($resolved === null) {
            self::includeFile($file);

            return true;
        }

        $stream = null;
        try {
            $response = $resolved->handle(new StreamRequest($file, 'rb'));
            $stream = $response->getStream();
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new RuntimeException('Unable to read transformed stream for: ' . $file);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $loader->closeAll();
        }

        $cachedPath = $this->cachedFilePath($file);
        AtomicFileWriter::write($cachedPath, $contents);
        self::includeFile($cachedPath);

        return true;
    }

    private function cachedFilePath(string $sourceFile): string
    {
        $canonical = realpath($sourceFile);
        $key = hash('sha256', $canonical !== false ? $canonical : $sourceFile);

        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . $key . '-' . basename($sourceFile);
    }

    private static function isDeclared(string $class): bool
    {
        return class_exists($class, false)
            || interface_exists($class, false)
            || trait_exists($class, false)
            || enum_exists($class, false);
    }

    private static function includeFile(string $file): void
    {
        require_once $file;
    }
}
