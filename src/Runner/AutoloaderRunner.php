<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

use Closure;
use Fiber;
use InvalidArgumentException;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\AtomicFileWriter;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\StreamRequest;
use WeakMap;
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
use function strlen;
use function substr;
use function trait_exists;
use function trim;
use const DIRECTORY_SEPARATOR;

/**
 * Autoloader runner that intercepts class loading through a standalone {@see Pipeline}
 * without registering a global file:// stream wrapper.
 *
 * Matched class files are transformed, written atomically to a content-addressed
 * file in the cache directory, and required from the cached path (so __FILE__ and
 * __DIR__ reflect the cached file). Unmatched class files are required directly from
 * their original path. Raw include/require calls and non-class files are not intercepted.
 */
final class AutoloaderRunner
{
    private const MAX_BASENAME_LENGTH = 100;

    /** @var (Closure(string): void)|null */
    private ?Closure $registeredCallback = null;

    private int $mainTransformDepth = 0;

    /** @var WeakMap<Fiber<mixed, mixed, mixed, mixed>, int>|null */
    private ?WeakMap $fiberTransformDepths = null;

    /**
     * @param Closure(string): (string|false|null) $fileResolver Resolves a class name to a file path (e.g. Composer's ClassLoader::findFile(...)).
     */
    public function __construct(
        private readonly Pipeline $pipeline,
        private readonly Closure $fileResolver,
        private readonly string $cacheDir,
    ) {
        if (trim($this->cacheDir) === '') {
            throw new InvalidArgumentException('Cache directory must not be empty.');
        }
        if (is_file($this->cacheDir)) {
            throw new InvalidArgumentException('Cache directory path is an existing file: ' . $this->cacheDir);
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

        $fiber = Fiber::getCurrent();
        $depth = $this->transformDepth($fiber);
        if ($depth > 0) {
            return false;
        }

        $this->setTransformDepth($fiber, $depth + 1);
        $contents = null;
        try {
            $resolvedFile = ($this->fileResolver)($class);
            if ($resolvedFile === false || $resolvedFile === null || $resolvedFile === '' || !is_file($resolvedFile)) {
                return false;
            }
            $file = $resolvedFile;

            $loader = new FileLoader();
            $resolved = $this->pipeline->resolve($file, $loader);
            if ($resolved !== null) {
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
            }
        } finally {
            $this->setTransformDepth($fiber, $depth);
        }

        if ($contents === null) {
            self::includeFile($file);

            return self::isDeclared($class);
        }

        $cachedPath = $this->cachedFilePath($file, $contents);
        if (!is_file($cachedPath)) {
            AtomicFileWriter::write($cachedPath, $contents);
        }
        self::includeFile($cachedPath);

        return self::isDeclared($class);
    }

    private function cachedFilePath(string $sourceFile, string $contents): string
    {
        $canonical = realpath($sourceFile);
        $pathHash = substr(hash('sha256', $canonical !== false ? $canonical : $sourceFile), 0, 16);
        $contentHash = substr(hash('sha256', $contents), 0, 16);
        $base = basename($sourceFile);
        if (strlen($base) > self::MAX_BASENAME_LENGTH) {
            $base = substr($base, -self::MAX_BASENAME_LENGTH);
        }

        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . $pathHash . '-' . $contentHash . '-' . $base;
    }

    /**
     * @param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    private function transformDepth(?Fiber $fiber): int
    {
        return $fiber === null ? $this->mainTransformDepth : ($this->fiberTransformDepths[$fiber] ?? 0);
    }

    /**
     * @param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    private function setTransformDepth(?Fiber $fiber, int $depth): void
    {
        if ($fiber === null) {
            $this->mainTransformDepth = $depth;

            return;
        }
        if ($depth === 0) {
            unset($this->fiberTransformDepths[$fiber]);
        } else {
            $this->fiberTransformDepths ??= new WeakMap();
            $this->fiberTransformDepths[$fiber] = $depth;
        }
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
