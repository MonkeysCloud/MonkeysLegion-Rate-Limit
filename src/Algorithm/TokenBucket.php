<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Algorithm;

use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Support\BucketState;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Token bucket algorithm facade.
 *
 * Converts high-level rate limit parameters (maxAttempts, windowSeconds)
 * into token bucket parameters (capacity, refillRate) and delegates
 * to the storage backend for atomic execution.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class TokenBucket
{
    public function __construct(
        private readonly StorageInterface $storage,
    ) {}

    /**
     * Attempt to consume tokens from the bucket.
     *
     * @param string $key           Bucket identifier.
     * @param int    $maxAttempts   Maximum burst capacity.
     * @param int    $windowSeconds Refill window (capacity refills completely in this time).
     * @param int    $cost          Tokens to consume per request.
     */
    public function attempt(
        string $key,
        int $maxAttempts,
        int $windowSeconds,
        int $cost = 1,
    ): RateLimitResult {
        // Calculate refill rate: tokens per second to refill capacity within window
        $refillRate = $windowSeconds > 0
            ? (float) $maxAttempts / $windowSeconds
            : (float) $maxAttempts;

        $state = $this->storage->consumeToken($key, $maxAttempts, $refillRate, $cost);

        return $this->stateToResult($state, $maxAttempts, $windowSeconds);
    }

    /**
     * Check the current state without consuming tokens.
     */
    public function check(string $key, int $maxAttempts, int $windowSeconds): RateLimitResult
    {
        $count = $this->storage->getCurrentCount($key);
        $remaining = max(0, $count);
        $resetAt = time() + $windowSeconds;

        return RateLimitResult::allow($maxAttempts, $remaining, $resetAt);
    }

    private function stateToResult(BucketState $state, int $maxAttempts, int $windowSeconds): RateLimitResult
    {
        $resetAt = (int) ceil($state->resetAt);

        // Ensure resetAt is in the future
        if ($resetAt <= time()) {
            $resetAt = time() + $windowSeconds;
        }

        if ($state->allowed) {
            return RateLimitResult::allow(
                limit: $maxAttempts,
                remaining: $state->remaining,
                resetAt: $resetAt,
            );
        }

        return RateLimitResult::deny(
            limit: $maxAttempts,
            resetAt: $resetAt,
            retryAfter: max(1, $state->retryAfter),
        );
    }
}
