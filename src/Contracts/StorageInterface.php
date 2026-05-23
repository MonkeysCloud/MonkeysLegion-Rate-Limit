<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Contracts;

use MonkeysLegion\RateLimit\Support\BucketState;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Backend-agnostic storage contract for rate limit state.
 *
 * Implementations MUST guarantee atomicity for each operation.
 * For Redis backends this means single-round-trip Lua scripts.
 * For in-memory backends, simple mutex/locking is sufficient.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
interface StorageInterface
{
    // ── Token Bucket ──────────────────────────────────────────

    /**
     * Attempt to consume tokens from a bucket.
     *
     * If enough tokens are available, they are consumed atomically.
     * Otherwise the bucket state is returned without modification.
     *
     * @param string $key          Bucket identifier.
     * @param int    $capacity     Maximum token capacity.
     * @param float  $refillRate   Tokens added per second.
     * @param int    $cost         Number of tokens to consume.
     *
     * @return BucketState Current bucket state after the operation.
     */
    public function consumeToken(
        string $key,
        int $capacity,
        float $refillRate,
        int $cost = 1,
    ): BucketState;

    // ── Sliding Window ────────────────────────────────────────

    /**
     * Record a hit in the sliding window and check the limit.
     *
     * @param string $key           Window identifier.
     * @param int    $windowSeconds Window size in seconds.
     * @param int    $maxRequests   Maximum requests allowed in the window.
     *
     * @return BucketState Current window state after the operation.
     */
    public function recordHit(
        string $key,
        int $windowSeconds,
        int $maxRequests,
    ): BucketState;

    // ── Common ────────────────────────────────────────────────

    /**
     * Clear all rate limit state for the given key.
     */
    public function clear(string $key): void;

    /**
     * Get the current hit count without recording a new hit.
     *
     * @param string $key           Bucket/window identifier.
     * @param int    $windowSeconds Window size (used only for sliding window cleanup).
     */
    public function getCurrentCount(string $key, int $windowSeconds = 0): int;
}
