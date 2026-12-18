<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Pattern;

use StreamPreprocess\Pipeline\PathPatternInterface;
use function array_values;

final readonly class AllOf implements PathPatternInterface
{
    /** @var list<PathPatternInterface> */
    public array $patterns;

    public function __construct(PathPatternInterface ...$patterns)
    {
        $this->patterns = array_values($patterns);
    }

    public function matches(string $path): bool
    {
        foreach ($this->patterns as $pattern) {
            if (!$pattern->matches($path)) {
                return false;
            }
        }

        return true;
    }
}
