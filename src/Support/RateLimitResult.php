<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Support;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Public-facing value object representing the outcome of a rate limit check.
 *
 * Returned by the RateLimiterInterface and RateLimitMiddleware.
 * Contains all data needed for HTTP response headers.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RateLimitResult
{
    /**
     * @param bool $allowed    Whether the request is permitted.
     * @param int  $limit      Maximum attempts in the window.
     * @param int  $remaining  Remaining attempts in the current window.
     * @param int  $resetAt    Unix timestamp when the window resets.
     * @param int  $retryAfter Seconds until the client may retry (0 if allowed).
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly int  $limit,
        public readonly int  $remaining,
        public readonly int  $resetAt,
        public readonly int  $retryAfter = 0,
    ) {}

    // ── Computed Properties ────────────────────────────────────

    /**
     * HTTP Retry-After header value (string for header compatibility).
     */
    public string $retryAfterHeader {
        get => (string) $this->retryAfter;
    }

    /**
     * Whether the rate limit was exceeded.
     */
    public bool $exceeded {
        get => !$this->allowed;
    }

    // ── Factory Methods ───────────────────────────────────────

    /**
     * Create an "allowed" result from bucket state.
     */
    public static function allow(int $limit, int $remaining, int $resetAt): self
    {
        return new self(
            allowed: true,
            limit: $limit,
            remaining: max(0, $remaining),
            resetAt: $resetAt,
            retryAfter: 0,
        );
    }

    /**
     * Create a "denied" result from bucket state.
     */
    public static function deny(int $limit, int $resetAt, int $retryAfter): self
    {
        return new self(
            allowed: false,
            limit: $limit,
            remaining: 0,
            resetAt: $resetAt,
            retryAfter: max(1, $retryAfter),
        );
    }

    /**
     * Build the standard rate limit response headers.
     *
     * Follows RFC 6585 + draft-ietf-httpapi-ratelimit-headers:
     *   X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset,
     *   X-RateLimit-Policy, Retry-After (on 429 only).
     *
     * @return array<string, string>
     */
    public function toHeaders(): array
    {
        $headers = [
            'X-RateLimit-Limit'     => (string) $this->limit,
            'X-RateLimit-Remaining' => (string) $this->remaining,
            'X-RateLimit-Reset'     => (string) $this->resetAt,
        ];

        // Policy header per draft-ietf-httpapi-ratelimit-headers
        $windowSeconds = max(1, $this->resetAt - time());
        $headers['X-RateLimit-Policy'] = "{$this->limit};w={$windowSeconds}";

        if (!$this->allowed) {
            $headers['Retry-After'] = $this->retryAfterHeader;
        }

        return $headers;
    }
}
