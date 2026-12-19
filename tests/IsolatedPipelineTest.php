<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Internal\Pipeline;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function fclose;
use function fopen;
use function fwrite;
use function rewind;
use function stream_get_contents;
use function stream_get_meta_data;
use function strlen;

#[CoversClass(Pipeline::class)]
#[CoversClass(Pipe::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class IsolatedPipelineTest extends TestCase
{
    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testIsolatedPipelineRunsBroadPhpPatternWithoutRegisteringFileWrapper(): void
    {
        $pipeline = new Pipeline();
        $pipeline->transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':transformed'));
        }, pattern: Pattern::ext('php'));

        $this->assertFalse(FileWrapperState::$registered);
        $this->assertFalse(FileWrapperState::$active);

        $native = fopen(__FILE__, 'r');
        $this->assertNotFalse($native);
        try {
            $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
        } finally {
            fclose($native);
        }

        $stream = $pipeline->process(new StreamRequest('/app/Service.php'), $this->memoryLoader('source'))->getStream();
        try {
            $this->assertSame('source:transformed', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }

        $this->assertFalse(FileWrapperState::$registered);
    }

    public function testMultiplePipelineInstancesAreIndependent(): void
    {
        $production = new Pipeline();
        $testing = new Pipeline();

        $production->transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':prod'));
        }, pattern: Pattern::ext('php'));

        $testing->transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':test'));
        }, pattern: Pattern::ext('php'));

        $request = new StreamRequest('/app/Example.php');
        $this->assertSame('code:prod', $this->readResponse($production->process($request, $this->memoryLoader('code'))));
        $this->assertSame('code:test', $this->readResponse($testing->process($request, $this->memoryLoader('code'))));

        $production->reset();
        $this->assertSame('code', $this->readResponse($production->process($request, $this->memoryLoader('code'))));
        $this->assertSame('code:test', $this->readResponse($testing->process($request, $this->memoryLoader('code'))));
    }

    public function testExplicitExclusionsOverrideGlobalExtRegistry(): void
    {
        $pipeline = new Pipeline();
        $pipeline->transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return StreamResponse::fromResource($this->memoryStream($contents . ':processed'));
        }, pattern: Pattern::ext('php'));

        ExtRegistry::get('php')->exclude('.php');

        $phpRequest = new StreamRequest('/app/Model.php');
        $bladeRequest = new StreamRequest('/app/view.blade.php');

        // Default uses global ExtRegistry (excluded).
        $this->assertNull($pipeline->resolve($phpRequest->path, $this->memoryLoader('code')));

        // Explicit empty exclusions ignore global ExtRegistry.
        $this->assertSame('code:processed', $this->readResponse($pipeline->process($phpRequest, $this->memoryLoader('code'), [])));

        // Explicit local exclusions apply only to matching suffixes.
        $localExclusions = [
            'php' => ['.blade.php'],
        ];
        $this->assertSame('code:processed', $this->readResponse($pipeline->process($phpRequest, $this->memoryLoader('code'), $localExclusions)));
        $this->assertNull($pipeline->resolve($bladeRequest->path, $this->memoryLoader('code'), $localExclusions));
    }

    public function testResolveReturnsNullWithoutInvokingLoaderWhenNoHandlerMatches(): void
    {
        $pipeline = new Pipeline();
        $pipeline->transform(static fn (StreamResponse $response): StreamResponse => $response, pattern: Pattern::ext('php'));

        $loader = new class() implements HandlerInterface {
            public function handle(StreamRequest $request): StreamResponse
            {
                TestCase::fail('Loader must not be called when resolve() returns null.');
            }
        };

        $this->assertNull($pipeline->resolve('/app/config.json', $loader));
    }

    public function testPipeProcessWithoutRegistrationsBypassesWithoutRegisteringWrapper(): void
    {
        $this->assertFalse(FileWrapperState::$registered);

        $response = Pipe::process(new StreamRequest('/app/Example.php'), $this->memoryLoader('plain'));
        $this->assertSame('plain', $this->readResponse($response));
        $this->assertFalse(FileWrapperState::$registered);
    }

    private function readResponse(StreamResponse $response): string
    {
        $stream = $response->getStream();
        try {
            $contents = stream_get_contents($stream);
            $this->assertNotFalse($contents);

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    private function memoryLoader(string $contents): HandlerInterface
    {
        return new class($contents, $this) implements HandlerInterface {
            public function __construct(
                private string $contents,
                private IsolatedPipelineTest $test,
            ) {
            }

            public function handle(StreamRequest $request): StreamResponse
            {
                return StreamResponse::fromLazy(fn () => $this->test->createMemoryStream($this->contents));
            }
        };
    }

    /**
     * @return resource
     */
    public function createMemoryStream(string $contents): mixed
    {
        return $this->memoryStream($contents);
    }

    /**
     * @return resource
     */
    private function memoryStream(string $contents): mixed
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $this->assertSame(strlen($contents), fwrite($stream, $contents));
        $this->assertTrue(rewind($stream));

        return $stream;
    }
}
