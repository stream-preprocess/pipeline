<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Pattern;

use StreamPreprocess\Pipeline\PathPatternInterface;

final readonly class Not implements PathPatternInterface
{
    public function __construct(
        public PathPatternInterface $pattern,
    ) {
    }

    public function matches(string $path): bool
    {
        return !$this->pattern->matches($path);
    }
}
