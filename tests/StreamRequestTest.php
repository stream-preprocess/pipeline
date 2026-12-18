<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use function stream_context_create;

#[CoversClass(StreamRequest::class)]
final class StreamRequestTest extends TestCase
{
    public function testDefaults(): void
    {
        $request = new StreamRequest('/example.php');

        $this->assertSame('r', $request->mode);
        $this->assertSame(0, $request->options);
        $this->assertNull($request->context);
    }

    public function testWithAttributeKeepsOriginalAndRequestMetadata(): void
    {
        $context = stream_context_create();
        $original = new StreamRequest('/example.php', 'rb', 7, context: $context);
        $updated = $original->withAttribute('key', 'value');

        $this->assertNotSame($original, $updated);
        $this->assertSame('fallback', $original->getAttribute('key', 'fallback'));
        $this->assertSame('value', $updated->getAttribute('key', 'fallback'));
        $this->assertSame('/example.php', $updated->path);
        $this->assertSame('rb', $updated->mode);
        $this->assertSame(7, $updated->options);
        $this->assertSame($context, $updated->context);
    }
}
