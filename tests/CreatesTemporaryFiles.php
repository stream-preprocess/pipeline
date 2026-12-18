<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\After;
use function clearstatcache;
use function is_file;
use function is_link;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

trait CreatesTemporaryFiles
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    private function createTemporaryFile(string $prefix, ?string $directory = null): string
    {
        $path = tempnam($directory ?? sys_get_temp_dir(), $prefix);
        $this->assertNotFalse($path);

        return $this->trackTemporaryFile($path);
    }

    private function trackTemporaryFile(string $path): string
    {
        $this->temporaryFiles[] = $path;

        return $path;
    }

    #[After]
    protected function removeTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            clearstatcache(true, $path);
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        $this->temporaryFiles = [];
    }
}
