<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

interface MiddlewareInterface
{
    public function process(StreamRequest $request, HandlerInterface $handler): StreamResponse;
}
