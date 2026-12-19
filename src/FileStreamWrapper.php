<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use Fiber;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\NativeStreamOpenException;
use WeakMap;
use function chgrp;
use function chmod;
use function chown;
use function closedir;
use function fclose;
use function feof;
use function fflush;
use function flock;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function ftruncate;
use function fwrite;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function lstat;
use function mkdir;
use function opendir;
use function readdir;
use function realpath;
use function rename;
use function rewinddir;
use function rmdir;
use function stat;
use function str_contains;
use function str_starts_with;
use function stream_resolve_include_path;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_set_timeout;
use function stream_set_write_buffer;
use function stream_supports_lock;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;
use function touch;
use function unlink;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const LOCK_UN;
use const SEEK_SET;
use const STREAM_META_ACCESS;
use const STREAM_META_GROUP;
use const STREAM_META_GROUP_NAME;
use const STREAM_META_OWNER;
use const STREAM_META_OWNER_NAME;
use const STREAM_META_TOUCH;
use const STREAM_MKDIR_RECURSIVE;
use const STREAM_OPTION_BLOCKING;
use const STREAM_OPTION_READ_BUFFER;
use const STREAM_OPTION_READ_TIMEOUT;
use const STREAM_OPTION_WRITE_BUFFER;
use const STREAM_URL_STAT_LINK;
use const STREAM_URL_STAT_QUIET;
use const STREAM_USE_PATH;

/**
 * @internal
 *
 * @phpstan-type stats = array{
 *     0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int,
 *     7: int, 8: int, 9: int, 10: int, 11: int, 12: int,
 *     dev: int, ino: int, mode: int, nlink: int, uid: int, gid: int,
 *     rdev: int, size: int, atime: int, mtime: int, ctime: int,
 *     blksize: int, blocks: int
 * }
 */
final class FileStreamWrapper
{
    private static int $mainOpenDepth = 0;

    /** @var WeakMap<Fiber<mixed, mixed, mixed, mixed>, int>|null */
    private static ?WeakMap $fiberOpenDepths = null;

    /** @var resource */
    public mixed $context;

    /** @var resource */
    private mixed $directory;

    /** @var resource */
    private mixed $stream;

    /**
     * @param ?resource $context
     * @return resource|false
     */
    public static function nativeOpen(string $path, string $mode, int $options = 0, mixed $context = null): mixed
    {
        return self::native(static fn () => $context === null ? fopen($path, $mode, (bool)($options & 1)) : fopen($path, $mode, (bool)($options & 1), $context));
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private static function native(Closure $operation): mixed
    {
        $wasRegistered = FileWrapperState::$registered;
        if (!$wasRegistered) {
            // The pipeline has not been registered, or it was reset during a read.
            return $operation();
        }
        if (FileWrapperState::$active) {
            stream_wrapper_restore('file');
            FileWrapperState::$active = false;
        }

        try {
            return $operation();
        } finally {
            // A reset during the operation must not reinstall the pipeline wrapper.
            if (FileWrapperState::$registered) {
                stream_wrapper_unregister('file');
                stream_wrapper_register('file', self::class);
                FileWrapperState::$active = FileWrapperState::$registered;
            }
        }
    }

    /**
     * @param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    private static function openDepth(?Fiber $fiber): int
    {
        return $fiber === null ? self::$mainOpenDepth : (self::$fiberOpenDepths[$fiber] ?? 0);
    }

    /**
     * @param Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    private static function setOpenDepth(?Fiber $fiber, int $depth): void
    {
        if ($fiber === null) {
            self::$mainOpenDepth = $depth;

            return;
        }
        if ($depth === 0) {
            unset(self::$fiberOpenDepths[$fiber]);
        } else {
            self::$fiberOpenDepths ??= new WeakMap();
            self::$fiberOpenDepths[$fiber] = $depth;
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $fiber = Fiber::getCurrent();
        $depth = self::openDepth($fiber);
        self::setOpenDepth($fiber, $depth + 1);
        try {
            if ($depth > 0 || !str_starts_with($mode, 'r') || str_contains($mode, '+')) {
                $stream = self::nativeOpen($path, $mode, $options, $this->context ?? null);
            } else {
                $pipeline = Pipe::resolve($path);
                $stream = $pipeline === null
                    ? self::nativeOpen($path, $mode, $options, $this->context ?? null)
                    : $pipeline(new StreamRequest($path, $mode, $options, context: $this->context ?? null))->getStream();
            }

            if (!is_resource($stream)) {
                return false;
            }

            $this->stream = $stream;
            $opened_path = self::native(static function () use ($path, $options): string {
                $resolved = ($options & STREAM_USE_PATH) !== 0 || str_starts_with($path, 'file://')
                    ? stream_resolve_include_path($path)
                    : $path;
                if ($resolved === false) {
                    return $path;
                }

                $canonical = realpath($resolved);

                return $canonical === false ? $resolved : $canonical;
            });

            return true;
        } catch (NativeStreamOpenException) {
            return false;
        } finally {
            self::setOpenDepth($fiber, $depth);
        }
    }

    /**
     * @return resource
     */
    public function stream_cast(int $cast_as): mixed
    {
        return $this->stream;
    }

    /**
     * @param positive-int $count
     */
    public function stream_read(int $count): string|false
    {
        return fread($this->stream, $count);
    }

    public function stream_write(string $data): int|false
    {
        return fwrite($this->stream, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->stream);
    }

    public function stream_tell(): int|false
    {
        return ftell($this->stream);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return fseek($this->stream, $offset, $whence) === 0;
    }

    public function stream_flush(): bool
    {
        return fflush($this->stream);
    }

    public function stream_close(): void
    {
        if (isset($this->stream) && is_resource($this->stream)) {
            fclose($this->stream);
        }
        unset($this->stream);
    }

    /**
     * @phpstan-return stats|false
     */
    public function stream_stat(): array|false
    {
        return fstat($this->stream);
    }

    /**
     * @param int-mask<LOCK_SH, LOCK_EX, LOCK_UN, LOCK_NB> $operation
     */
    public function stream_lock(int $operation): bool
    {
        if ($operation === 0) {
            return stream_supports_lock($this->stream);
        }

        return flock($this->stream, $operation);
    }

    /**
     * @param int<0, max> $size
     */
    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->stream, $size);
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return match ($option) {
            STREAM_OPTION_BLOCKING => stream_set_blocking($this->stream, (bool)$arg1),
            STREAM_OPTION_READ_TIMEOUT => $arg2 !== null && stream_set_timeout($this->stream, $arg1, $arg2),
            STREAM_OPTION_READ_BUFFER => $arg2 !== null && stream_set_read_buffer($this->stream, $arg2) === 0,
            STREAM_OPTION_WRITE_BUFFER => $arg2 !== null && stream_set_write_buffer($this->stream, $arg2) === 0,
            default => false,
        };
    }

    /**
     * @phpstan-return stats|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        return self::native(static fn () => match ($flags & (STREAM_URL_STAT_LINK | STREAM_URL_STAT_QUIET)) {
            STREAM_URL_STAT_LINK | STREAM_URL_STAT_QUIET => @lstat($path),
            STREAM_URL_STAT_LINK => lstat($path),
            STREAM_URL_STAT_QUIET => @stat($path),
            default => stat($path),
        });
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return self::native(static fn (): bool => match ($option) {
            STREAM_META_TOUCH => self::touchFile($path, $value),
            STREAM_META_ACCESS => is_int($value) && chmod($path, $value),
            STREAM_META_OWNER, STREAM_META_OWNER_NAME => (is_int($value) || is_string($value)) && chown($path, $value),
            STREAM_META_GROUP, STREAM_META_GROUP_NAME => (is_int($value) || is_string($value)) && chgrp($path, $value),
            default => false,
        });
    }

    private static function touchFile(string $path, mixed $value): bool
    {
        if ($value === []) {
            return touch($path);
        }
        if (!is_array($value) || !is_int($value[0] ?? null) || !is_int($value[1] ?? null)) {
            return false;
        }

        return touch($path, $value[0], $value[1]);
    }

    public function unlink(string $path): bool
    {
        return self::native(static fn () => unlink($path));
    }

    public function rename(string $from, string $to): bool
    {
        return self::native(static fn () => rename($from, $to));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return self::native(static fn () => mkdir($path, $mode, (bool)($options & STREAM_MKDIR_RECURSIVE)));
    }

    public function rmdir(string $path, int $options): bool
    {
        return self::native(static fn () => rmdir($path));
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $directory = self::native(static fn () => opendir($path));
        if ($directory === false) {
            return false;
        }

        $this->directory = $directory;

        return true;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->directory);
    }

    public function dir_rewinddir(): bool
    {
        rewinddir($this->directory);

        return true;
    }

    public function dir_closedir(): bool
    {
        closedir($this->directory);
        unset($this->directory);

        return true;
    }
}
