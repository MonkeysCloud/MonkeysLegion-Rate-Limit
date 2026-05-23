<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Contracts;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Core rate limiter contract.
 *
 * Provides the main API for checking and enforcing rate limits
 * regardless of the underlying algorithm or storage backend.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
interface RateLimiterInterface
{
    /**
     * Attempt a request against the rate limiter.
     *
     * @param string    $key           Unique bucket key.
     * @param int       $maxAttempts   Maximum attempts allowed in the window.
     * @param int       $windowSeconds Time window in seconds.
     * @param Algorithm $algorithm     Rate limiting algorithm.
     * @param int       $cost          Token cost per request (token bucket only).
     *
     * @return RateLimitResult Outcome including remaining allowance and reset time.
     */
    public function attempt(
        string $key,
        int $maxAttempts,
        int $windowSeconds,
        Algorithm $algorithm = Algorithm::TokenBucket,
        int $cost = 1,
    ): RateLimitResult;

    /**
     * Check whether the key has exceeded its rate limit without consuming tokens.
     */
    public function tooManyAttempts(string $key, int $maxAttempts, int $windowSeconds): bool;

    /**
     * Get the remaining number of attempts for the key.
     */
    public function remaining(string $key, int $maxAttempts, int $windowSeconds): int;

    /**
     * Get the number of seconds until the bucket resets.
     */
    public function resetIn(string $key, int $windowSeconds): int;

    /**
     * Clear all rate limit state for the given key.
     */
    public function clear(string $key): void;
}
