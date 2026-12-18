<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Pattern;

use function ltrim;
use function str_ends_with;
use function strtolower;

final class ExtRegistry
{
    /** @var array<string, self> */
    private static array $registries = [];

    /** @var list<string> */
    private array $exclusions = [];

    private function __construct()
    {
    }

    public static function get(string $extension): self
    {
        $key = strtolower(ltrim($extension, '.'));

        return self::$registries[$key] ??= new self();
    }

    public function exclude(string $suffix): self
    {
        $this->exclusions[] = strtolower($suffix);

        return $this;
    }

    public function excludes(string $path): bool
    {
        foreach ($this->exclusions as $suffix) {
            if (str_ends_with(strtolower($path), $suffix)) {
                return true;
            }
        }

        return false;
    }

    public static function reset(): void
    {
        self::$registries = [];
    }
}
