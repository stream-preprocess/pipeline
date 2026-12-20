<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

final readonly class BuildResult
{
    /**
     * @param list<string> $transformed
     * @param list<string> $copied
     * @param list<string> $skipped
     */
    public function __construct(
        public array $transformed,
        public array $copied,
        public array $skipped,
    ) {
    }
}
