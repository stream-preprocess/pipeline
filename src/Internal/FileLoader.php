<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use RuntimeException;
use StreamPreprocess\Pipeline\FileStreamWrapper;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function error_clear_last;
use function error_get_last;
use function fclose;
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
            error_clear_last();
            $stream = @FileStreamWrapper::nativeOpen($request->path, $request->mode, $request->options, $request->context);
            if ($stream === false) {
                $detail = error_get_last()['message'] ?? null;
                $message = 'Unable to open source file: ' . $request->path;
                if ($detail !== null && $detail !== '') {
                    $message .= ' (' . $detail . ')';
                }

                throw new RuntimeException($message);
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
