<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Algorithm;

use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Support\BucketState;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Sliding window algorithm facade.
 *
 * Provides precise request counting over a rolling time window.
 * No burst allowance — exactly `maxAttempts` requests per
 * `windowSeconds` rolling period.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class SlidingWindow
{
    public function __construct(
        private readonly StorageInterface $storage,
    ) {}

    /**
     * Record a request hit and check the limit.
     *
     * @param string $key           Window identifier.
     * @param int    $maxAttempts   Maximum requests in the window.
     * @param int    $windowSeconds Window size in seconds.
     */
    public function attempt(
        string $key,
        int $maxAttempts,
        int $windowSeconds,
    ): RateLimitResult {
        $state = $this->storage->recordHit($key, $windowSeconds, $maxAttempts);

        return $this->stateToResult($state, $maxAttempts, $windowSeconds);
    }

    /**
     * Check the current count without recording a hit.
     */
    public function check(string $key, int $maxAttempts, int $windowSeconds): RateLimitResult
    {
        $count     = $this->storage->getCurrentCount($key, $windowSeconds);
        $remaining = max(0, $maxAttempts - $count);
        $resetAt   = time() + $windowSeconds;

        if ($remaining > 0) {
            return RateLimitResult::allow($maxAttempts, $remaining, $resetAt);
        }

        return RateLimitResult::deny($maxAttempts, $resetAt, $windowSeconds);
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
