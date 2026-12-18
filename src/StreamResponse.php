<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use function is_resource;

final class StreamResponse
{
    /** @var resource */
    private mixed $resource;

    /** @var Closure(): resource */
    private Closure $thunk;

    /** @var array<string, mixed> */
    private array $attributes = [];

    private function __construct()
    {
    }

    /**
     * @param resource $resource
     */
    public static function fromResource(mixed $resource): self
    {
        if (!is_resource($resource)) {
            throw new InvalidArgumentException('Resource is invalid or closed.');
        }
        $response = new self();
        $response->resource = $resource;

        return $response;
    }

    /**
     * Creates a response whose factory runs on the first call to getStream().
     * A successful result is cached; if the factory throws, the next call retries it.
     *
     * @param Closure(): resource $resourceFactory
     */
    public static function fromLazy(Closure $resourceFactory): self
    {
        $response = new self();
        $response->thunk = $resourceFactory;

        return $response;
    }

    /**
     * @return resource
     */
    public function getStream(): mixed
    {
        $this->resource ??= ($this->thunk)();
        if (!is_resource($this->resource)) {
            if (isset($this->thunk)) {
                unset($this->resource);
            }
            throw new RuntimeException('Resource is invalid or closed.');
        }
        unset($this->thunk);

        return $this->resource;
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $copy = clone $this;
        $copy->attributes[$name] = $value;

        return $copy;
    }

    /**
     * @param resource $resource
     */
    public function withResource(mixed $resource): self
    {
        $copy = self::fromResource($resource);
        $copy->attributes = $this->attributes;

        return $copy;
    }

    /**
     * Returns a response with a factory evaluated lazily by getStream().
     * A successful result is cached; if the factory throws, the next call retries it.
     *
     * @param Closure(): resource $resourceFactory
     */
    public function withLazy(Closure $resourceFactory): self
    {
        $copy = self::fromLazy($resourceFactory);
        $copy->attributes = $this->attributes;

        return $copy;
    }
}
