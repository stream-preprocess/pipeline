<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use RuntimeException;
use StreamPreprocess\Pipeline\FileStreamWrapper;
use Throwable;
use function bin2hex;
use function chmod;
use function dirname;
use function fclose;
use function file_exists;
use function fileperms;
use function fopen;
use function fwrite;
use function is_dir;
use function is_int;
use function is_resource;
use function mkdir;
use function random_bytes;
use function rename;
use function stream_copy_to_stream;
use function strlen;
use function substr;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final class AtomicFileWriter
{
    public static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create directory: ' . $directory);
        }
    }

    public static function write(string $targetPath, string $contents): void
    {
        $directory = dirname($targetPath);
        self::ensureDirectory($directory);
        [$tempPath, $stream] = self::createTemporaryStream($directory);
        try {
            self::writeAll($stream, $contents, $targetPath);
            fclose($stream);
            $stream = null;
            if (!@rename($tempPath, $targetPath)) {
                throw new RuntimeException('Unable to move file into place: ' . $targetPath);
            }
        } catch (Throwable $error) {
            if (is_resource($stream)) {
                fclose($stream);
            }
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
        $sourceStream = @FileStreamWrapper::nativeOpen($sourcePath, 'rb');
        if ($sourceStream === false) {
            throw new RuntimeException('Unable to open source file for copying: ' . $sourcePath);
        }
        [$tempPath, $tempStream] = self::createTemporaryStream($directory);
        try {
            if (stream_copy_to_stream($sourceStream, $tempStream) === false) {
                throw new RuntimeException('Unable to copy file to temporary location: ' . $sourcePath);
            }
            fclose($tempStream);
            $tempStream = null;
            fclose($sourceStream);
            $sourceStream = null;

            $perms = @fileperms($sourcePath);
            if (is_int($perms)) {
                @chmod($tempPath, $perms & 0777);
            }
            if (!@rename($tempPath, $targetPath)) {
                throw new RuntimeException('Unable to move file into place: ' . $targetPath);
            }
        } catch (Throwable $error) {
            if (is_resource($tempStream)) {
                fclose($tempStream);
            }
            if (is_resource($sourceStream)) {
                fclose($sourceStream);
            }
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
            throw $error;
        }
    }

    /**
     * @return list{string, resource}
     */
    private static function createTemporaryStream(string $directory): array
    {
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            $tempPath = $directory . DIRECTORY_SEPARATOR . '.sp-tmp-' . bin2hex(random_bytes(8));
            $stream = @fopen($tempPath, 'xb');
            if ($stream !== false) {
                return [$tempPath, $stream];
            }
        }

        throw new RuntimeException('Unable to create temporary file in: ' . $directory);
    }

    /**
     * @param resource $stream
     */
    private static function writeAll(mixed $stream, string $contents, string $targetPath): void
    {
        $length = strlen($contents);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, $offset === 0 ? $contents : substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write file: ' . $targetPath);
            }
            $offset += $written;
        }
    }
}
