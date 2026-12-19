<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use RuntimeException;

final class NativeOpenGuard
{
    public mixed $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        throw new RuntimeException('Native open must bypass the registered wrapper.');
    }
}
