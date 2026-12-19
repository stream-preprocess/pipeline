<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

final class ContextRecordingStream
{
    public mixed $context;

    public static mixed $receivedContext;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$receivedContext = $this->context ?? null;

        return true;
    }
}
