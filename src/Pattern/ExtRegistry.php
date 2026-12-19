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
        return self::matchesExclusions($path, $this->exclusions);
    }

    /**
     * @internal
     * @param list<string> $exclusions Lowercase suffixes as stored by the registry.
     */
    public static function matchesExclusions(string $path, array $exclusions): bool
    {
        $path = strtolower($path);
        foreach ($exclusions as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @internal
     * @return array<string, list<string>>
     */
    public static function snapshot(): array
    {
        $snapshot = [];
        foreach (self::$registries as $extension => $registry) {
            $snapshot[$extension] = $registry->exclusions;
        }

        return $snapshot;
    }

    public static function reset(): void
    {
        self::$registries = [];
    }
}
