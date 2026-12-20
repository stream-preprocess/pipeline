<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_string;
use function rename;
use function rewind;
use function stream_get_contents;
use function strlen;

#[CoversClass(Pipeline::class)]
#[CoversClass(Pipe::class)]
#[CoversClass(Internal\Pipeline::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(Pattern::class)]
#[UsesClass(Pattern\AllOf::class)]
#[UsesClass(Pattern\Ext::class)]
#[UsesClass(Pattern\ExtRegistry::class)]
#[UsesClass(Pattern\Not::class)]
#[UsesClass(Pattern\Suffix::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
#[RunTestsInSeparateProcesses]
final class StandalonePipelineTest extends TestCase
{
    use CreatesTemporaryFiles;

    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testFluentRegistrationOrderingAndExecutionWithoutWrapper(): void
    {
        $events = new class() {
            /** @var list<string> */
            public array $items = [];
        };

        $pipeline = (new Pipeline())
            ->before(static function (StreamRequest $request) use ($events): StreamRequest {
                $events->items[] = 'before';

                return $request->withAttribute('flag', 'yes');
            }, pattern: Pattern::ext('php'))
            ->middleware(static function (StreamRequest $request, HandlerInterface $next) use ($events): StreamResponse {
                $events->items[] = 'mw:before:' . (is_string($request->getAttribute('flag')) ? $request->getAttribute('flag') : '');
                $response = $next->handle($request);
                $events->items[] = 'mw:after';

                return $response;
            }, pattern: Pattern::ext('php'))
            ->transform(function (StreamResponse $response) use ($events): StreamResponse {
                $events->items[] = 'transform:final';
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':final'));
            }, Priority::Final, Pattern::ext('php'))
            ->transform(function (StreamResponse $response) use ($events): StreamResponse {
                $events->items[] = 'transform:macro';
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':macro'));
            }, Priority::Macro, Pattern::ext('php'));

        $this->assertFalse(FileWrapperState::$registered);

        $response = $pipeline->process(new StreamRequest('/app/Service.php'), $this->memoryLoader('src'));
        $this->assertSame('src:macro:final', $this->readResponse($response));
        $this->assertSame([
            'before',
            'mw:before:yes',
            'transform:macro',
            'transform:final',
            'mw:after',
        ], $events->items);
        $this->assertFalse(FileWrapperState::$registered);
    }

    public function testMatchesAndExcludeNormalizeCaseAndIgnoreGlobalExtRegistry(): void
    {
        ExtRegistry::get('php')->exclude('.php');

        $pipeline = (new Pipeline())
            ->exclude('.PHP', '.BLADE.PHP');

        $this->assertTrue($pipeline->matches(null, '/any/file.txt'));
        $this->assertTrue($pipeline->matches(Pattern::ext('php'), '/app/Service.php'));
        $this->assertFalse($pipeline->matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertTrue($pipeline->matches(Pattern::allOf(Pattern::not(Pattern::ext('php'))), '/app/view.blade.php'));
    }

    public function testResetClearsHandlersAndLocalExclusions(): void
    {
        $pipeline = (new Pipeline())
            ->exclude('php', '.blade.php')
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':edited'));
            }, pattern: Pattern::ext('php'));

        $this->assertFalse($pipeline->matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertSame('src:edited', $this->readResponse($pipeline->process(new StreamRequest('/app/Model.php'), $this->memoryLoader('src'))));

        $pipeline->reset();

        $this->assertTrue($pipeline->matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertNull($pipeline->resolve('/app/Model.php', $this->memoryLoader('src')));
        $this->assertSame('src', $this->readResponse($pipeline->process(new StreamRequest('/app/Model.php'), $this->memoryLoader('src'))));
    }

    public function testExclusionAndResetDuringPatternEvaluationUseSnapshots(): void
    {
        $pipeline = new Pipeline();
        $mutatingPattern = new class($pipeline) implements PathPatternInterface {
            public function __construct(
                private Pipeline $pipeline,
            ) {
            }

            public function matches(string $path): bool
            {
                $this->pipeline->exclude('php', '.php');
                $this->pipeline->reset();

                return false;
            }
        };

        $pipeline
            ->before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $mutatingPattern)
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':done'));
            }, pattern: Pattern::ext('php'));

        $first = $this->readResponse($pipeline->process(new StreamRequest('/app/File.php'), $this->memoryLoader('body')));
        $second = $this->readResponse($pipeline->process(new StreamRequest('/app/File.php'), $this->memoryLoader('body')));

        $this->assertSame('body:done', $first);
        $this->assertSame('body', $second);
    }

    public function testResolveReturnsReusableHandlerInterfaceOrNull(): void
    {
        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . '!'));
            }, pattern: Pattern::ext('php'));

        $loader = $this->memoryLoader('hello');

        $this->assertNull($pipeline->resolve('/app/data.json', $loader));

        $handler = $pipeline->resolve('/app/Index.php', $loader);
        $this->assertInstanceOf(HandlerInterface::class, $handler);
        $this->assertSame('hello!', $this->readResponse($handler->handle(new StreamRequest('/app/Index.php'))));
        $this->assertSame('hello!', $this->readResponse($handler->handle(new StreamRequest('/app/Index.php'))));
    }

    public function testPipeAttachActivatesWrapperPreservesPipelineOnResetAndDelegatesMatchesAndProcess(): void
    {
        $temporaryPath = $this->createTemporaryFile('attach-');
        $path = $this->trackTemporaryFile($temporaryPath . '.php');
        $this->assertTrue(rename($temporaryPath, $path));
        $this->assertSame(4, file_put_contents($path, 'base'));

        ExtRegistry::get('php')->exclude('.php');

        $pipeline = (new Pipeline())
            ->exclude('php', '.blade.php')
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':attached'));
            }, pattern: Pattern::allOf(Pattern::ext('php'), Pattern::suffix($path)));

        Pipe::attach($pipeline);
        $this->assertTrue(FileWrapperState::$registered);
        $this->assertTrue(Pipe::matches(Pattern::ext('php'), $path));
        $this->assertFalse(Pipe::matches(Pattern::ext('php'), '/app/view.blade.php'));
        $this->assertSame('base:attached', file_get_contents($path));
        $this->assertSame('mem:attached', $this->readResponse(Pipe::process(new StreamRequest($path), $this->memoryLoader('mem'))));

        Pipe::reset();
        $this->assertFalse(FileWrapperState::$registered);
        $this->assertSame('base', file_get_contents($path));

        // Resetting Pipe detaches without clearing the standalone Pipeline.
        $this->assertSame('mem:attached', $this->readResponse($pipeline->process(new StreamRequest($path), $this->memoryLoader('mem'))));
        Pipe::attach($pipeline);
        $this->assertSame('base:attached', file_get_contents($path));
    }

    public function testPipeAttachClearsPriorStaticRegistrations(): void
    {
        $path = $this->createTemporaryFile('attach-replace-');
        $this->assertSame(4, file_put_contents($path, 'base'));
        $pattern = Pattern::suffix($path);

        Pipe::transform(function (StreamResponse $response): StreamResponse {
            $contents = stream_get_contents($response->getStream());
            $this->assertNotFalse($contents);

            return $response->withResource($this->memoryStream($contents . ':static'));
        }, pattern: $pattern);

        $pipeline = (new Pipeline())
            ->transform(function (StreamResponse $response): StreamResponse {
                $contents = stream_get_contents($response->getStream());
                $this->assertNotFalse($contents);

                return $response->withResource($this->memoryStream($contents . ':attached'));
            }, pattern: $pattern);

        Pipe::attach($pipeline);
        $this->assertSame('base:attached', file_get_contents($path));

        Pipe::reset();
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request, pattern: $pattern);
        $this->assertSame('base', file_get_contents($path));
    }

    /**
     * @param 'before'|'middleware'|'transform' $method
     */
    #[DataProvider('staticRegistrationMethods')]
    public function testStaticRegistrationThrowsWhilePipelineIsAttached(string $method): void
    {
        Pipe::attach(new Pipeline());

        $this->expectException(LogicException::class);
        match ($method) {
            'before' => Pipe::before(static fn (StreamRequest $request): StreamRequest => $request),
            'middleware' => Pipe::middleware(static fn (StreamRequest $request, HandlerInterface $next): StreamResponse => $next->handle($request)),
            'transform' => Pipe::transform(static fn (StreamResponse $response): StreamResponse => $response),
        };
    }

    /**
     * @return iterable<string, list{'before'|'middleware'|'transform'}>
     */
    public static function staticRegistrationMethods(): iterable
    {
        yield 'before' => ['before'];
        yield 'middleware' => ['middleware'];
        yield 'transform' => ['transform'];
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
                private StandalonePipelineTest $test,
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
