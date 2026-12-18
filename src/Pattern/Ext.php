<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Pattern;

use StreamPreprocess\Pipeline\PathPatternInterface;
use function ltrim;
use function pathinfo;
use function strtolower;
use const PATHINFO_EXTENSION;

final readonly class Ext implements PathPatternInterface
{
    public string $extension;

    public function __construct(string $extension)
    {
        $this->extension = strtolower(ltrim($extension, '.'));
        if ($this->extension === '') {
            throw new \InvalidArgumentException('Extension must not be empty.');
        }
    }

    public function matches(string $path): bool
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === $this->extension;
    }
}
