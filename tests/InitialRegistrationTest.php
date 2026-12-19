<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use function class_exists;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function stream_get_meta_data;

#[CoversClass(Pipe::class)]
#[UsesClass(FileStreamWrapper::class)]
#[UsesClass(Internal\Pipeline::class)]
#[UsesClass(ExtRegistry::class)]
#[UsesClass(StreamRequest::class)]
#[UsesClass(StreamResponse::class)]
final class InitialRegistrationTest extends TestCase
{
    use CreatesTemporaryFiles;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFirstReadAfterRegistrationWorksWhenRegistryWasNotLoaded(): void
    {
        $path = $this->createTemporaryFile('pipeline-first-read-');
        $this->assertSame(4, file_put_contents($path, 'data'));
        $this->assertFalse(class_exists(ExtRegistry::class, false));
        $calls = new class() {
            public int $count = 0;
        };
        Pipe::before(static function (StreamRequest $request) use ($calls): StreamRequest {
            ++$calls->count;

            return $request;
        });
        try {
            $this->assertSame('data', file_get_contents($path));
            $this->assertSame(1, $calls->count);
        } finally {
            Pipe::reset();
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testImmediateResetWorksWhenRegistryWasNotPreviouslyLoaded(): void
    {
        $this->assertFalse(class_exists(ExtRegistry::class, false));
        Pipe::before(static fn (StreamRequest $request): StreamRequest => $request);
        Pipe::reset();

        $native = fopen(__FILE__, 'r');
        $this->assertNotFalse($native);
        $this->assertSame('plainfile', stream_get_meta_data($native)['wrapper_type']);
        fclose($native);
    }
}
