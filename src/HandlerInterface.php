<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

interface HandlerInterface
{
    public function handle(StreamRequest $request): StreamResponse;
}
