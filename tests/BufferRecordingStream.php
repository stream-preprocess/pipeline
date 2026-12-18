<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use const STREAM_OPTION_READ_BUFFER;
use const STREAM_OPTION_WRITE_BUFFER;

final class BufferRecordingStream
{
    public mixed $context;

    public static ?int $bufferSize = null;

    public static bool $allowReadBuffer = true;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        if ($option !== STREAM_OPTION_WRITE_BUFFER && $option !== STREAM_OPTION_READ_BUFFER) {
            return false;
        }
        self::$bufferSize = $arg2;

        return $option !== STREAM_OPTION_READ_BUFFER || self::$allowReadBuffer;
    }
}
