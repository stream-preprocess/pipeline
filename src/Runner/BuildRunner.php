<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\StreamRequest;
use Throwable;
use function array_reverse;
use function basename;
use function copy;
use function dirname;
use function fclose;
use function file_exists;
use function file_put_contents;
use function implode;
use function is_dir;
use function is_file;
use function is_resource;
use function mkdir;
use function realpath;
use function rename;
use function rtrim;
use function sort;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function tempnam;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * Ahead-of-time (AOT) build runner that executes a standalone {@see Pipeline}
 * against files or directories and writes outputs atomically.
 *
 * Output files are intended to be executed from the target directory, so PHP
 * magic constants such as __FILE__ and __DIR__ reflect the built output paths.
 */
final readonly class BuildRunner
{
    public function __construct(
        private Pipeline $pipeline,
        private UnmatchedFilePolicy $unmatched = UnmatchedFilePolicy::Copy,
    ) {
    }

    public function buildFile(string $sourcePath, string $targetPath): BuildFileOutcome
    {
        if (!is_file($sourcePath)) {
            throw new InvalidArgumentException('Source path is not a readable file: ' . $sourcePath);
        }
        $realSource = realpath($sourcePath);
        $realTarget = realpath($targetPath);
        if ($realSource !== false && $realTarget !== false && $realSource === $realTarget) {
            throw new InvalidArgumentException('Target path must not be the same as source path: ' . $targetPath);
        }

        $loader = new FileLoader();
        $resolved = $this->pipeline->resolve($sourcePath, $loader);
        if ($resolved === null) {
            if ($this->unmatched === UnmatchedFilePolicy::Skip) {
                return BuildFileOutcome::Skipped;
            }
            $this->copyAtomically($sourcePath, $targetPath);

            return BuildFileOutcome::Copied;
        }

        $stream = null;
        try {
            $response = $resolved->handle(new StreamRequest($sourcePath, 'rb'));
            $stream = $response->getStream();
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new RuntimeException('Unable to read transformed stream for: ' . $sourcePath);
            }
            $this->writeAtomically($targetPath, $contents);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $loader->closeAll();
        }

        return BuildFileOutcome::Transformed;
    }

    public function buildDirectory(string $sourceDir, string $targetDir): BuildResult
    {
        if (!is_dir($sourceDir)) {
            throw new InvalidArgumentException('Source directory does not exist: ' . $sourceDir);
        }
        $realSource = realpath($sourceDir);
        if ($realSource === false) {
            throw new InvalidArgumentException('Unable to resolve source directory: ' . $sourceDir);
        }
        $resolvedTarget = $this->resolvePathWithExistingAncestor($targetDir);
        if ($this->isSameOrNestedPath($realSource, $resolvedTarget)) {
            throw new InvalidArgumentException('Target directory must not be the same as or inside source directory: ' . $targetDir);
        }

        $this->ensureDirectory($targetDir);

        $relativePaths = $this->collectRelativeFiles($realSource);
        $transformed = [];
        $copied = [];
        $skipped = [];

        foreach ($relativePaths as $relativePath) {
            $sourceFile = $realSource . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $targetFile = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $outcome = $this->buildFile($sourceFile, $targetFile);
            match ($outcome) {
                BuildFileOutcome::Transformed => $transformed[] = $relativePath,
                BuildFileOutcome::Copied => $copied[] = $relativePath,
                BuildFileOutcome::Skipped => $skipped[] = $relativePath,
            };
        }

        return new BuildResult($transformed, $copied, $skipped);
    }

    /**
     * @return list<string>
     */
    private function collectRelativeFiles(string $realSource): array
    {
        $prefixLength = strlen(rtrim($realSource, '/\\')) + 1;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realSource, FilesystemIterator::SKIP_DOTS),
        );
        $files = [];
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof SplFileInfo || !$fileInfo->isFile()) {
                continue;
            }
            $relative = substr($fileInfo->getPathname(), $prefixLength);
            $files[] = str_replace('\\', '/', $relative);
        }
        sort($files);

        return $files;
    }

    private function copyAtomically(string $sourcePath, string $targetPath): void
    {
        $directory = dirname($targetPath);
        $this->ensureDirectory($directory);
        $tempPath = $this->createTemporaryFile($directory);
        try {
            if (!copy($sourcePath, $tempPath)) {
                throw new RuntimeException('Unable to copy file to temporary location: ' . $sourcePath);
            }
            if (!rename($tempPath, $targetPath)) {
                throw new RuntimeException('Unable to move built file into place: ' . $targetPath);
            }
        } catch (Throwable $error) {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
            throw $error;
        }
    }

    private function writeAtomically(string $targetPath, string $contents): void
    {
        $directory = dirname($targetPath);
        $this->ensureDirectory($directory);
        $tempPath = $this->createTemporaryFile($directory);
        try {
            $written = file_put_contents($tempPath, $contents);
            if ($written === false || $written !== strlen($contents)) {
                throw new RuntimeException('Unable to write transformed file: ' . $targetPath);
            }
            if (!rename($tempPath, $targetPath)) {
                throw new RuntimeException('Unable to move built file into place: ' . $targetPath);
            }
        } catch (Throwable $error) {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
            throw $error;
        }
    }

    private function createTemporaryFile(string $directory): string
    {
        $tempPath = tempnam($directory, '.sp-build-');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to create temporary file in: ' . $directory);
        }

        return $tempPath;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create directory: ' . $directory);
        }
    }

    private function resolvePathWithExistingAncestor(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        $missingSegments = [];
        $current = rtrim($path, '/\\');
        while ($current !== '' && realpath($current) === false) {
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $missingSegments[] = basename($current);
            $current = $parent;
        }
        $resolvedBase = realpath($current);
        $base = $resolvedBase !== false ? $resolvedBase : $current;
        if ($missingSegments === []) {
            return $base;
        }

        return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_reverse($missingSegments));
    }

    private function isSameOrNestedPath(string $basePath, string $candidatePath): bool
    {
        $normalizedBase = rtrim(str_replace('\\', '/', $basePath), '/');
        $normalizedCandidate = rtrim(str_replace('\\', '/', $candidatePath), '/');

        return $normalizedCandidate === $normalizedBase
            || str_starts_with($normalizedCandidate, $normalizedBase . '/');
    }
}
