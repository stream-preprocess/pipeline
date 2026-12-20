<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use StreamPreprocess\Pipeline\Internal\AtomicFileWriter;
use StreamPreprocess\Pipeline\Internal\FileLoader;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\StreamRequest;
use function array_pop;
use function array_reverse;
use function basename;
use function dirname;
use function explode;
use function fclose;
use function getcwd;
use function implode;
use function is_dir;
use function is_file;
use function is_readable;
use function is_resource;
use function preg_match;
use function realpath;
use function rtrim;
use function sort;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function trim;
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
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new InvalidArgumentException('Source path is not a readable file: ' . $sourcePath);
        }
        if (trim($targetPath) === '') {
            throw new InvalidArgumentException('Target path must not be empty.');
        }
        if (is_dir($targetPath)) {
            throw new InvalidArgumentException('Target path must not be a directory: ' . $targetPath);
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
            AtomicFileWriter::copy($sourcePath, $targetPath);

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
            AtomicFileWriter::write($targetPath, $contents);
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
        if (trim($targetDir) === '') {
            throw new InvalidArgumentException('Target directory must not be empty.');
        }
        if (is_file($targetDir)) {
            throw new InvalidArgumentException('Target directory path is an existing file: ' . $targetDir);
        }
        $realSource = realpath($sourceDir);
        if ($realSource === false) {
            throw new InvalidArgumentException('Unable to resolve source directory: ' . $sourceDir);
        }
        $resolvedTarget = $this->resolvePathWithExistingAncestor($targetDir);
        if ($this->isSameOrNestedPath($realSource, $resolvedTarget)) {
            throw new InvalidArgumentException('Target directory must not be the same as or inside source directory: ' . $targetDir);
        }

        AtomicFileWriter::ensureDirectory($resolvedTarget);

        $relativePaths = $this->collectRelativeFiles($realSource);
        $transformed = [];
        $copied = [];
        $skipped = [];

        foreach ($relativePaths as $relativePath) {
            $sourceFile = $realSource . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $targetFile = rtrim($resolvedTarget, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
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

    private function resolvePathWithExistingAncestor(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        $normalized = $this->normalizeLexicalPath($path);
        $realNormalized = realpath($normalized);
        if ($realNormalized !== false) {
            return $realNormalized;
        }

        $missingSegments = [];
        $current = rtrim($normalized, '/\\');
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

    private function normalizeLexicalPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        if (str_starts_with($path, '/')) {
            $prefix = '/';
            $rest = substr($path, 1);
        } elseif (preg_match('/^[A-Za-z]:\//', $path) === 1) {
            $prefix = substr($path, 0, 3);
            $rest = substr($path, 3);
        } else {
            $cwd = getcwd();
            if ($cwd !== false) {
                return $this->normalizeLexicalPath($cwd . '/' . $path);
            }
            $rest = $path;
        }

        $segments = [];
        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return $prefix . implode('/', $segments);
    }

    private function isSameOrNestedPath(string $basePath, string $candidatePath): bool
    {
        $normalizedBase = rtrim(str_replace('\\', '/', $basePath), '/');
        $normalizedCandidate = rtrim(str_replace('\\', '/', $candidatePath), '/');

        return $normalizedCandidate === $normalizedBase
            || str_starts_with($normalizedCandidate, $normalizedBase . '/');
    }
}
