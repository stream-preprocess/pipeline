<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

interface PathPatternInterface
{
    public function matches(string $path): bool;
}
