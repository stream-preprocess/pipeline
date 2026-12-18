<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Pattern;

use StreamPreprocess\Pipeline\PathPatternInterface;
use function str_ends_with;

final readonly class Suffix implements PathPatternInterface
{
    public function __construct(
        public string $suffix,
    ) {
    }

    /**
     * @pure
     */
    public function matches(string $path): bool
    {
        return str_ends_with($path, $this->suffix);
    }
}
