<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use function class_exists;
use function interface_exists;

trait EnsuresClassesLoaded
{
    /**
     * Load classes before a test replaces the file wrapper.
     *
     * @param non-empty-list<string> $classes
     */
    private function ensureClassesLoaded(array $classes): void
    {
        foreach ($classes as $class) {
            $this->assertTrue(class_exists($class) || interface_exists($class), "Could not load {$class}.");
        }
    }
}
