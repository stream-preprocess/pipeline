<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;
use function fclose;
use function fopen;

#[CoversClass(StreamResponse::class)]
final class StreamResponseTest extends TestCase
{
    public function testWithAttributeDoesNotModifyOriginalResponse(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $original = StreamResponse::fromResource($stream)->withAttribute('key', 'original');
        $updated = $original->withAttribute('key', 'updated');
        $this->assertNotSame($original, $updated);
        $this->assertSame('original', $original->getAttribute('key'));
        $this->assertSame('updated', $updated->getAttribute('key', 'fallback'));
        $this->assertSame('fallback', $updated->getAttribute('missing', 'fallback'));
        fclose($stream);
    }

    public function testResourceFactoryIsEvaluatedLazilyAndOnlyOnce(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $calls = new class() {
            public int $count = 0;
        };
        $response = StreamResponse::fromLazy(static function () use ($stream, $calls) {
            ++$calls->count;

            return $stream;
        });
        $this->assertSame(0, $calls->count);
        $this->assertSame($stream, $response->getStream());
        $this->assertSame($stream, $response->getStream());
        $this->assertSame(1, $calls->count);
        fclose($stream);
    }

    public function testFactoryIsReleasedAfterSuccessfulEvaluation(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $captured = new stdClass();
        $reference = WeakReference::create($captured);
        $response = StreamResponse::fromLazy(static function () use ($stream, $captured) {
            $captured->evaluated = true;

            return $stream;
        });
        unset($captured);

        $this->assertNotNull($reference->get());
        $this->assertSame($stream, $response->getStream());
        $this->assertNull($reference->get());
        $this->assertSame($stream, $response->getStream());
        fclose($stream);
    }

    public function testReplacingStreamPreservesAttributesAndDoesNotEvaluateOldResourceFactory(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $calls = 0;
        $original = StreamResponse::fromLazy(static function () use ($stream, &$calls) {
            ++$calls;

            return $stream;
        })->withAttribute('key', 'value');
        $replacement = $original->withResource($stream);
        $this->assertSame('value', $replacement->getAttribute('key'));
        $this->assertSame($stream, $replacement->getStream());
        $this->assertSame(0, $calls);
        fclose($stream);
    }

    public function testReplacingResourceWithResourceFactoryIsLazyAndPreservesAttributes(): void
    {
        $originalStream = fopen('php://temp', 'w+');
        $replacementStream = fopen('php://temp', 'w+');
        $this->assertNotFalse($originalStream);
        $this->assertNotFalse($replacementStream);
        $calls = new class() {
            public int $count = 0;
        };
        $original = StreamResponse::fromResource($originalStream)->withAttribute('key', 'value');
        $replacement = $original->withLazy(static function () use ($replacementStream, $calls) {
            ++$calls->count;

            return $replacementStream;
        });
        $this->assertSame('value', $replacement->getAttribute('key'));
        $this->assertSame(0, $calls->count);
        $this->assertSame($originalStream, $original->getStream());
        $this->assertSame($replacementStream, $replacement->getStream());
        $this->assertSame($replacementStream, $replacement->getStream());
        $this->assertSame(1, $calls->count);
        fclose($originalStream);
        fclose($replacementStream);
    }

    public function testResourceFactoryExceptionPropagatesAndCanBeRetried(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $exception = new RuntimeException('factory failure');
        $calls = new class() {
            public int $count = 0;
        };
        $factory = static function () use ($stream, $exception, $calls) {
            if (++$calls->count === 1) {
                throw $exception;
            }

            return $stream;
        };
        $reference = WeakReference::create($factory);
        $response = StreamResponse::fromLazy($factory);
        unset($factory);
        try {
            $response->getStream();
            self::fail('The factory exception must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertNotNull($reference->get());
        $this->assertSame($stream, $response->getStream());
        $this->assertSame(2, $calls->count);
        $this->assertNull($reference->get());
        fclose($stream);
    }

    public function testResourceFactoryReturningClosedResourceCanBeRetried(): void
    {
        $stream = fopen('php://temp', 'w+');
        $replacement = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $this->assertNotFalse($replacement);
        $calls = new class() {
            public int $count = 0;
        };
        $factory = static function () use ($stream, $replacement, $calls) {
            ++$calls->count;
            if ($calls->count === 1) {
                fclose($stream);

                return $stream;
            }

            return $replacement;
        };
        $reference = WeakReference::create($factory);
        $response = StreamResponse::fromLazy($factory);
        unset($factory);

        try {
            $response->getStream();
            self::fail('A closed resource must be rejected.');
        } catch (RuntimeException $caught) {
            $this->assertSame('Resource is invalid or closed.', $caught->getMessage());
        }
        $this->assertNotNull($reference->get());
        $this->assertSame($replacement, $response->getStream());
        $this->assertSame(2, $calls->count);
        $this->assertNull($reference->get());
        fclose($replacement);
    }

    public function testClosedResourceFromResourceIsRejected(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $response = StreamResponse::fromResource($stream);
        fclose($stream);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Resource is invalid or closed.');
        $response->getStream();
    }

    public function testFromResourceRejectsClosedResource(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        fclose($stream);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Resource is invalid or closed.');
        StreamResponse::fromResource($stream);
    }

    public function testResourceFactoryReturningNullFails(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stream);
        $value = $stream;
        $calls = new class() {
            public int $count = 0;
        };
        $factory = static function () use (&$value, $calls) {
            ++$calls->count;

            return $value;
        };
        $reference = WeakReference::create($factory);
        $response = StreamResponse::fromLazy($factory);
        unset($factory);
        $value = null;

        try {
            $response->getStream();
            self::fail('A null result must be rejected.');
        } catch (RuntimeException $caught) {
            $this->assertSame('Resource is invalid or closed.', $caught->getMessage());
        }
        $this->assertNotNull($reference->get());
        $value = $stream;
        $this->assertSame($stream, $response->getStream());
        $this->assertSame(2, $calls->count);
        $this->assertNull($reference->get());
        fclose($stream);
    }
}
