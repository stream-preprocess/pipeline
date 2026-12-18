<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

interface TransformerInterface
{
    public function transform(StreamResponse $response): StreamResponse;
}
