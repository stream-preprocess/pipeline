<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

/**
 * @internal
 */
final class FileWrapperState
{
    public static bool $registered = false;

    // Native operations temporarily replace the registered wrapper.
    public static bool $active = false;
}
