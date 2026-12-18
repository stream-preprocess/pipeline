<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

final readonly class StreamRequest
{
    /**
     * @param array<string, mixed> $attributes
     * @param ?resource $context
     */
    public function __construct(
        public string $path,
        public string $mode = 'r',
        public int $options = 0,
        private array $attributes = [],
        public mixed $context = null,
    ) {
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $attributes = $this->attributes;
        $attributes[$name] = $value;

        return new self($this->path, $this->mode, $this->options, $attributes, $this->context);
    }
}
