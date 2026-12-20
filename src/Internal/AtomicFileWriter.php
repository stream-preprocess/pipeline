<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use RuntimeException;
use Throwable;
use function copy;
use function dirname;
use function file_exists;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function rename;
use function strlen;
use function tempnam;
use function unlink;

/**
 * @internal
 */
final class AtomicFileWriter
{
    public static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create directory: ' . $directory);
        }
    }

    public static function write(string $targetPath, string $contents): void
    {
        $directory = dirname($targetPath);
        self::ensureDirectory($directory);
        $tempPath = self::createTemporaryFile($directory);
        try {
            $written = file_put_contents($tempPath, $contents);
            if ($written === false || $written !== strlen($contents)) {
                throw new RuntimeException('Unable to write file: ' . $targetPath);
            }
            if (!rename($tempPath, $targetPath)) {
                throw new RuntimeException('Unable to move file into place: ' . $targetPath);
            }
        } catch (Throwable $error) {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
            throw $error;
        }
    }

    public static function copy(string $sourcePath, string $targetPath): void
    {
        $directory = dirname($targetPath);
        self::ensureDirectory($directory);
        $tempPath = self::createTemporaryFile($directory);
        try {
            if (!copy($sourcePath, $tempPath)) {
                throw new RuntimeException('Unable to copy file to temporary location: ' . $sourcePath);
            }
            if (!rename($tempPath, $targetPath)) {
                throw new RuntimeException('Unable to move file into place: ' . $targetPath);
            }
        } catch (Throwable $error) {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
            throw $error;
        }
    }

    private static function createTemporaryFile(string $directory): string
    {
        $tempPath = tempnam($directory, '.sp-tmp-');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to create temporary file in: ' . $directory);
        }

        return $tempPath;
    }
}
