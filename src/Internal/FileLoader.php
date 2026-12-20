<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use RuntimeException;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function fclose;
use function fopen;
use function is_resource;

/**
 * @internal
 */
final class FileLoader implements HandlerInterface
{
    /** @var list<resource> */
    private array $opened = [];

    public function handle(StreamRequest $request): StreamResponse
    {
        return StreamResponse::fromLazy(function () use ($request) {
            $stream = $request->context === null
                ? fopen($request->path, $request->mode)
                : fopen($request->path, $request->mode, false, $request->context);
            if ($stream === false) {
                throw new RuntimeException('Unable to open source file: ' . $request->path);
            }
            $this->opened[] = $stream;

            return $stream;
        });
    }

    public function closeAll(): void
    {
        foreach ($this->opened as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->opened = [];
    }
}
