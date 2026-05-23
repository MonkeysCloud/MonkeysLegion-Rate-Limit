<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Storage;

use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Support\BucketState;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * In-memory storage backend for development and testing.
 *
 * Single-process only — state is not shared across workers.
 * Suitable for unit tests, local development, and CLI tools.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class InMemoryStorage implements StorageInterface
{
    // ── Token Bucket State ────────────────────────────────────

    /**
     * @var array<string, array{tokens: float, last_refill: float}>
     */
    private array $buckets = [];

    // ── Sliding Window State ──────────────────────────────────

    /**
     * @var array<string, list<float>> Sorted timestamps in microseconds.
     */
    private array $windows = [];

    // ── StorageInterface ──────────────────────────────────────

    public function consumeToken(
        string $key,
        int $capacity,
        float $refillRate,
        int $cost = 1,
    ): BucketState {
        $now = microtime(true);

        if (!isset($this->buckets[$key])) {
            $this->buckets[$key] = [
                'tokens'      => (float) $capacity,
                'last_refill' => $now,
            ];
        }

        $bucket = &$this->buckets[$key];

        // Refill tokens based on elapsed time
        $elapsed = max(0.0, $now - $bucket['last_refill']);
        $bucket['tokens'] = min($capacity, $bucket['tokens'] + $elapsed * $refillRate);
        $bucket['last_refill'] = $now;

        // Try to consume
        $allowed = $bucket['tokens'] >= $cost;

        if ($allowed) {
            $bucket['tokens'] -= $cost;
        }

        $remaining = (int) floor($bucket['tokens']);

        $retryAfter = 0;
        if (!$allowed && $refillRate > 0) {
            $retryAfter = (int) ceil($cost / $refillRate);
        }

        $timeToFull = 0.0;
        if ($bucket['tokens'] < $capacity && $refillRate > 0) {
            $timeToFull = ($capacity - $bucket['tokens']) / $refillRate;
        }

        return new BucketState(
            allowed: $allowed,
            remaining: $remaining,
            limit: $capacity,
            retryAfter: $retryAfter,
            resetAt: $now + $timeToFull,
        );
    }

    public function recordHit(
        string $key,
        int $windowSeconds,
        int $maxRequests,
    ): BucketState {
        $now      = microtime(true);
        $windowUs = $windowSeconds * 1_000_000.0;
        $nowUs    = $now * 1_000_000;
        $cutoff   = $nowUs - $windowUs;

        if (!isset($this->windows[$key])) {
            $this->windows[$key] = [];
        }

        // Remove expired entries
        $this->windows[$key] = array_values(
            array_filter(
                $this->windows[$key],
                static fn(float $ts): bool => $ts > $cutoff,
            ),
        );

        $count = count($this->windows[$key]);

        if ($count < $maxRequests) {
            $this->windows[$key][] = $nowUs;

            return new BucketState(
                allowed: true,
                remaining: $maxRequests - $count - 1,
                limit: $maxRequests,
                retryAfter: 0,
                resetAt: $now + $windowSeconds,
            );
        }

        // Calculate retry-after from the oldest entry
        $retryAfter = 0;
        if ($this->windows[$key] !== []) {
            $oldest     = $this->windows[$key][0];
            $retryAfter = (int) ceil(($oldest + $windowUs - $nowUs) / 1_000_000);
            $retryAfter = max(0, $retryAfter);
        }

        return new BucketState(
            allowed: false,
            remaining: 0,
            limit: $maxRequests,
            retryAfter: $retryAfter,
            resetAt: $now + $windowSeconds,
        );
    }

    public function clear(string $key): void
    {
        unset($this->buckets[$key], $this->windows[$key]);
    }

    public function getCurrentCount(string $key, int $windowSeconds = 0): int
    {
        // Sliding window
        if ($windowSeconds > 0 && isset($this->windows[$key])) {
            $cutoff = microtime(true) * 1_000_000 - ($windowSeconds * 1_000_000);
            return count(
                array_filter(
                    $this->windows[$key],
                    static fn(float $ts): bool => $ts > $cutoff,
                ),
            );
        }

        // Token bucket
        if (isset($this->buckets[$key])) {
            return (int) floor($this->buckets[$key]['tokens']);
        }

        return 0;
    }

    // ── Testing Helpers ───────────────────────────────────────

    /**
     * Reset all stored state. Useful between test cases.
     */
    public function reset(): void
    {
        $this->buckets = [];
        $this->windows = [];
    }

    /**
     * Get the number of tracked keys.
     */
    public int $keyCount {
        get => count($this->buckets) + count($this->windows);
    }
}
