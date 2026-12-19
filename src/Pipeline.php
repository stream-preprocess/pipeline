<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Closure;
use StreamPreprocess\Pipeline\Internal\Pipeline as InternalPipeline;
use function ltrim;
use function strtolower;

/**
 * A standalone, runner-agnostic preprocessing pipeline definition.
 *
 * Unlike {@see Pipe}, this class does not register a global file:// stream wrapper
 * or depend on the process-global {@see Pattern\ExtRegistry}.
 */
final class Pipeline
{
    private InternalPipeline $pipeline;

    /** @var array<string, list<string>> */
    private array $exclusions = [];

    public function __construct()
    {
        $this->pipeline = new InternalPipeline();
    }

    /**
     * @param Closure(StreamRequest): StreamRequest $before
     */
    public function before(Closure $before, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): self
    {
        $this->pipeline->before($before, $priority, $pattern);

        return $this;
    }

    /**
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $middleware
     */
    public function middleware(MiddlewareInterface|Closure $middleware, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): self
    {
        $this->pipeline->middleware($middleware, $priority, $pattern);

        return $this;
    }

    /**
     * @param TransformerInterface|Closure(StreamResponse): StreamResponse $transformer
     */
    public function transform(TransformerInterface|Closure $transformer, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): self
    {
        $this->pipeline->transform($transformer, $priority, $pattern);

        return $this;
    }

    public function exclude(string $extension, string $suffix): self
    {
        $key = strtolower(ltrim($extension, '.'));
        $this->exclusions[$key][] = strtolower($suffix);

        return $this;
    }

    public function reset(): void
    {
        $this->pipeline->reset();
        $this->exclusions = [];
    }

    /**
     * Tests a path using this pipeline's pattern rules and local extension exclusions.
     * A null pattern matches every path.
     */
    public function matches(?PathPatternInterface $pattern, string $path): bool
    {
        return InternalPipeline::matchesWithExclusions($pattern, $path, $this->exclusions);
    }

    /**
     * Resolves matching handlers for the given path into an executable handler.
     * Returns null when no registered handler matches, allowing runners to bypass processing.
     */
    public function resolve(string $path, HandlerInterface $loader): ?HandlerInterface
    {
        return $this->pipeline->resolve($path, $loader, $this->exclusions);
    }

    /**
     * Processes a single request using matching handlers, or delegates directly to the loader
     * when no handler matches.
     */
    public function process(StreamRequest $request, HandlerInterface $loader): StreamResponse
    {
        return $this->pipeline->process($request, $loader, $this->exclusions);
    }
}
