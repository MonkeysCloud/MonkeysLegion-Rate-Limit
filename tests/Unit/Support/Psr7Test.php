<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Support;

use MonkeysLegion\RateLimit\Support\JsonResponse;
use MonkeysLegion\RateLimit\Support\StringStream;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

#[CoversClass(JsonResponse::class)]
#[CoversClass(StringStream::class)]
final class Psr7Test extends TestCase
{
    // ── JsonResponse ──────────────────────────────────────────

    #[Test]
    public function response_implements_psr7(): void
    {
        $response = new JsonResponse('{}');
        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    #[Test]
    public function response_default_status_is_429(): void
    {
        $response = new JsonResponse('{}');
        $this->assertSame(429, $response->getStatusCode());
    }

    #[Test]
    public function response_custom_status(): void
    {
        $response = new JsonResponse('{}', 503);
        $this->assertSame(503, $response->getStatusCode());
    }

    #[Test]
    public function response_default_reason_phrase(): void
    {
        $response = new JsonResponse('{}');
        $this->assertSame('Too Many Requests', $response->getReasonPhrase());
    }

    #[Test]
    public function response_with_status_returns_clone(): void
    {
        $r1 = new JsonResponse('{}');
        $r2 = $r1->withStatus(503, 'Service Unavailable');

        $this->assertSame(429, $r1->getStatusCode());
        $this->assertSame('Service Unavailable', $r2->getReasonPhrase());
    }

    #[Test]
    public function response_with_status_preserves_reason_if_empty(): void
    {
        $r1 = new JsonResponse('{}');
        $r2 = $r1->withStatus(500);

        $this->assertSame('Too Many Requests', $r2->getReasonPhrase());
    }

    #[Test]
    public function response_protocol_version(): void
    {
        $r1 = new JsonResponse('{}');
        $this->assertSame('1.1', $r1->getProtocolVersion());

        $r2 = $r1->withProtocolVersion('2.0');
        $this->assertSame('1.1', $r1->getProtocolVersion());
        $this->assertSame('2.0', $r2->getProtocolVersion());
    }

    #[Test]
    public function response_headers_from_constructor(): void
    {
        $response = new JsonResponse('{}', 429, [
            'Content-Type' => 'application/json',
            'Retry-After'  => '30',
        ]);

        $this->assertTrue($response->hasHeader('Content-Type'));
        $this->assertTrue($response->hasHeader('content-type')); // case-insensitive
        $this->assertSame(['application/json'], $response->getHeader('Content-Type'));
        $this->assertSame('30', $response->getHeaderLine('Retry-After'));
    }

    #[Test]
    public function response_has_header_returns_false_for_missing(): void
    {
        $response = new JsonResponse('{}');
        $this->assertFalse($response->hasHeader('X-Custom'));
    }

    #[Test]
    public function response_get_header_returns_empty_for_missing(): void
    {
        $response = new JsonResponse('{}');
        $this->assertSame([], $response->getHeader('X-Custom'));
    }

    #[Test]
    public function response_get_header_line_returns_empty_for_missing(): void
    {
        $response = new JsonResponse('{}');
        $this->assertSame('', $response->getHeaderLine('X-Custom'));
    }

    #[Test]
    public function response_get_headers_returns_all(): void
    {
        $response = new JsonResponse('{}', 429, ['X-A' => 'a', 'X-B' => 'b']);
        $headers = $response->getHeaders();

        $this->assertCount(2, $headers);
        $this->assertArrayHasKey('x-a', $headers);
        $this->assertArrayHasKey('x-b', $headers);
    }

    #[Test]
    public function response_with_header_returns_clone(): void
    {
        $r1 = new JsonResponse('{}');
        $r2 = $r1->withHeader('X-Custom', 'value');

        $this->assertFalse($r1->hasHeader('X-Custom'));
        $this->assertTrue($r2->hasHeader('X-Custom'));
        $this->assertSame(['value'], $r2->getHeader('X-Custom'));
    }

    #[Test]
    public function response_with_header_accepts_array(): void
    {
        $r = (new JsonResponse('{}'))->withHeader('X-Multi', ['a', 'b']);
        $this->assertSame(['a', 'b'], $r->getHeader('X-Multi'));
        $this->assertSame('a, b', $r->getHeaderLine('X-Multi'));
    }

    #[Test]
    public function response_with_added_header(): void
    {
        $r1 = (new JsonResponse('{}'))->withHeader('X-List', 'first');
        $r2 = $r1->withAddedHeader('X-List', 'second');

        $this->assertSame(['first'], $r1->getHeader('X-List'));
        $this->assertSame(['first', 'second'], $r2->getHeader('X-List'));
    }

    #[Test]
    public function response_with_added_header_array(): void
    {
        $r = (new JsonResponse('{}'))
            ->withHeader('X-List', 'a')
            ->withAddedHeader('X-List', ['b', 'c']);

        $this->assertSame(['a', 'b', 'c'], $r->getHeader('X-List'));
    }

    #[Test]
    public function response_without_header(): void
    {
        $r1 = (new JsonResponse('{}', 429, ['X-Remove' => 'val']));
        $r2 = $r1->withoutHeader('X-Remove');

        $this->assertTrue($r1->hasHeader('X-Remove'));
        $this->assertFalse($r2->hasHeader('X-Remove'));
    }

    #[Test]
    public function response_body_returns_stream(): void
    {
        $body = '{"error": "test"}';
        $response = new JsonResponse($body);
        $stream = $response->getBody();

        $this->assertInstanceOf(StreamInterface::class, $stream);
        $this->assertSame($body, (string) $stream);
    }

    #[Test]
    public function response_with_body_returns_clone(): void
    {
        $r1 = new JsonResponse('original');
        $r2 = $r1->withBody(new StringStream('replaced'));

        $this->assertNotSame($r1, $r2);
    }

    // ── StringStream ──────────────────────────────────────────

    #[Test]
    public function stream_implements_psr7(): void
    {
        $stream = new StringStream('hello');
        $this->assertInstanceOf(StreamInterface::class, $stream);
    }

    #[Test]
    public function stream_to_string(): void
    {
        $stream = new StringStream('hello world');
        $this->assertSame('hello world', (string) $stream);
    }

    #[Test]
    public function stream_get_size(): void
    {
        $stream = new StringStream('hello');
        $this->assertSame(5, $stream->getSize());
    }

    #[Test]
    public function stream_get_size_empty(): void
    {
        $stream = new StringStream('');
        $this->assertSame(0, $stream->getSize());
    }

    #[Test]
    public function stream_tell_and_read(): void
    {
        $stream = new StringStream('hello');

        $this->assertSame(0, $stream->tell());

        $chunk = $stream->read(3);
        $this->assertSame('hel', $chunk);
        $this->assertSame(3, $stream->tell());

        $rest = $stream->read(2);
        $this->assertSame('lo', $rest);
        $this->assertSame(5, $stream->tell());
    }

    #[Test]
    public function stream_eof(): void
    {
        $stream = new StringStream('hi');

        $this->assertFalse($stream->eof());
        $stream->read(2);
        $this->assertTrue($stream->eof());
    }

    #[Test]
    public function stream_is_seekable(): void
    {
        $stream = new StringStream('test');
        $this->assertTrue($stream->isSeekable());
    }

    #[Test]
    public function stream_seek_set(): void
    {
        $stream = new StringStream('hello');
        $stream->read(5);
        $stream->seek(2, SEEK_SET);

        $this->assertSame(2, $stream->tell());
        $this->assertSame('llo', $stream->read(3));
    }

    #[Test]
    public function stream_seek_cur(): void
    {
        $stream = new StringStream('hello');
        $stream->read(2);
        $stream->seek(1, SEEK_CUR);

        $this->assertSame(3, $stream->tell());
    }

    #[Test]
    public function stream_seek_end(): void
    {
        $stream = new StringStream('hello');
        $stream->seek(-2, SEEK_END);

        $this->assertSame(3, $stream->tell());
        $this->assertSame('lo', $stream->read(2));
    }

    #[Test]
    public function stream_seek_invalid_whence(): void
    {
        $stream = new StringStream('hello');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid whence');
        $stream->seek(0, 999);
    }

    #[Test]
    public function stream_rewind(): void
    {
        $stream = new StringStream('hello');
        $stream->read(5);
        $stream->rewind();

        $this->assertSame(0, $stream->tell());
        $this->assertSame('hello', $stream->read(5));
    }

    #[Test]
    public function stream_is_writable(): void
    {
        $stream = new StringStream('test');
        $this->assertFalse($stream->isWritable());
    }

    #[Test]
    public function stream_write_throws(): void
    {
        $stream = new StringStream('test');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not writable');
        $stream->write('data');
    }

    #[Test]
    public function stream_is_readable(): void
    {
        $stream = new StringStream('test');
        $this->assertTrue($stream->isReadable());
    }

    #[Test]
    public function stream_get_contents(): void
    {
        $stream = new StringStream('hello world');
        $stream->read(6);

        $this->assertSame('world', $stream->getContents());
        $this->assertTrue($stream->eof());
    }

    #[Test]
    public function stream_get_contents_from_start(): void
    {
        $stream = new StringStream('hello');
        $this->assertSame('hello', $stream->getContents());
    }

    #[Test]
    public function stream_close_is_noop(): void
    {
        $stream = new StringStream('hello');
        $stream->close();

        $this->assertSame('hello', (string) $stream); // Still works
    }

    #[Test]
    public function stream_detach_returns_null(): void
    {
        $stream = new StringStream('hello');
        $this->assertNull($stream->detach());
    }

    #[Test]
    public function stream_get_metadata_with_key_returns_null(): void
    {
        $stream = new StringStream('hello');
        $this->assertNull($stream->getMetadata('mode'));
    }

    #[Test]
    public function stream_get_metadata_without_key_returns_array(): void
    {
        $stream = new StringStream('hello');
        $this->assertSame([], $stream->getMetadata());
    }
}
