<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Exceptions;

use MonkeysLegion\RateLimit\Support\RateLimitResult;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Thrown when a rate limit is exceeded in non-middleware contexts.
 *
 * Contains the full RateLimitResult for programmatic access to
 * remaining tokens, reset time, and retry-after values.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RateLimitExceededException extends \RuntimeException
{
    public function __construct(
        public readonly RateLimitResult $result,
        string $message = 'Rate limit exceeded',
        int $code = 429,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Seconds until the client may retry.
     */
    public int $retryAfter {
        get => $this->result->retryAfter;
    }

    /**
     * Maximum attempts configured for this limiter.
     */
    public int $limit {
        get => $this->result->limit;
    }

    /**
     * Unix timestamp when the window resets.
     */
    public int $resetAt {
        get => $this->result->resetAt;
    }
}
