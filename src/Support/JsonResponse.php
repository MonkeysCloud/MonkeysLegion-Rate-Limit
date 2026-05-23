<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Minimal PSR-7 response implementation for 429 responses.
 *
 * This avoids a hard dependency on monkeyslegion-http while
 * remaining PSR-7 compliant. When the HTTP package is available,
 * the middleware's custom responseFactory can use its Response class.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 *
 * @internal Used only by RateLimitMiddleware when no custom factory is set.
 */
final class JsonResponse implements ResponseInterface
{
    private readonly string $body;
    private readonly int $statusCode;

    /** @var array<string, list<string>> */
    private array $headers = [];

    private string $reasonPhrase = 'Too Many Requests';
    private string $protocolVersion = '1.1';

    /**
     * @param string               $body    JSON response body.
     * @param int                  $status  HTTP status code.
     * @param array<string, string> $headers Response headers.
     */
    public function __construct(string $body, int $status = 429, array $headers = [])
    {
        $this->body       = $body;
        $this->statusCode = $status;

        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = [$value];
        }
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): ResponseInterface
    {
        $clone = clone $this;
        $clone->reasonPhrase = $reasonPhrase !== '' ? $reasonPhrase : $this->reasonPhrase;
        return $clone;
    }

    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    public function withProtocolVersion(string $version): ResponseInterface
    {
        $clone = clone $this;
        $clone->protocolVersion = $version;
        return $clone;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    public function getHeader(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function getHeaderLine(string $name): string
    {
        $values = $this->getHeader($name);
        return implode(', ', $values);
    }

    public function withHeader(string $name, $value): ResponseInterface
    {
        $clone = clone $this;
        $clone->headers[strtolower($name)] = is_array($value) ? $value : [$value];
        return $clone;
    }

    public function withAddedHeader(string $name, $value): ResponseInterface
    {
        $clone = clone $this;
        $lower = strtolower($name);
        $existing = $clone->headers[$lower] ?? [];
        $clone->headers[$lower] = [...$existing, ...(is_array($value) ? $value : [$value])];
        return $clone;
    }

    public function withoutHeader(string $name): ResponseInterface
    {
        $clone = clone $this;
        unset($clone->headers[strtolower($name)]);
        return $clone;
    }

    public function getBody(): StreamInterface
    {
        return new StringStream($this->body);
    }

    public function withBody(StreamInterface $body): ResponseInterface
    {
        $clone = clone $this;
        return $clone;
    }
}
