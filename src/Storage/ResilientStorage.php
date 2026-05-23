<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Storage;

use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Exceptions\StorageException;
use MonkeysLegion\RateLimit\Support\BucketState;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Resilient storage wrapper with configurable fail-open / fail-closed
 * behavior and optional fallback to a secondary backend.
 *
 * This is the CRITICAL differentiator vs Laravel/Symfony:
 * - Laravel's ThrottleRequests throws a 500 if Redis is down
 * - Symfony's Rate Limiter throws an exception if storage fails
 * - MonkeysLegion: configurable fail-open (allow all) or fail-closed
 *   (deny all), with optional fallback to InMemoryStorage, and
 *   circuit breaker to avoid repeated connection attempts.
 *
 * Usage:
 *   $resilient = new ResilientStorage(
 *       primary: new RedisStorage($redis),
 *       failOpen: true,                  // allow requests if Redis is down
 *       fallback: new InMemoryStorage(), // optional per-process fallback
 *       logger: $logger,
 *   );
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class ResilientStorage implements StorageInterface
{
    /** @var int Number of consecutive failures. */
    private int $failureCount = 0;

    /** @var float Unix timestamp when the circuit breaker opened. */
    private float $circuitOpenedAt = 0.0;

    public function __construct(
        private readonly StorageInterface  $primary,
        private readonly bool              $failOpen           = true,
        private readonly ?StorageInterface $fallback           = null,
        private readonly LoggerInterface   $logger             = new NullLogger(),
        private readonly int               $circuitThreshold   = 3,
        private readonly int               $circuitRecoverySeconds = 30,
    ) {}

    // ── StorageInterface ──────────────────────────────────────

    public function consumeToken(
        string $key,
        int $capacity,
        float $refillRate,
        int $cost = 1,
    ): BucketState {
        return $this->execute(
            fn(): BucketState => $this->primary->consumeToken($key, $capacity, $refillRate, $cost),
            fn(): BucketState => $this->fallback?->consumeToken($key, $capacity, $refillRate, $cost)
                ?? $this->defaultState($capacity, $this->failOpen),
            operation: 'consumeToken',
            key: $key,
        );
    }

    public function recordHit(
        string $key,
        int $windowSeconds,
        int $maxRequests,
    ): BucketState {
        return $this->execute(
            fn(): BucketState => $this->primary->recordHit($key, $windowSeconds, $maxRequests),
            fn(): BucketState => $this->fallback?->recordHit($key, $windowSeconds, $maxRequests)
                ?? $this->defaultState($maxRequests, $this->failOpen),
            operation: 'recordHit',
            key: $key,
        );
    }

    public function clear(string $key): void
    {
        try {
            if (!$this->isCircuitOpen()) {
                $this->primary->clear($key);
                $this->onSuccess();
            }
        } catch (\Throwable $e) {
            $this->onFailure($e, 'clear', $key);
        }

        $this->fallback?->clear($key);
    }

    public function getCurrentCount(string $key, int $windowSeconds = 0): int
    {
        return $this->execute(
            fn(): int => $this->primary->getCurrentCount($key, $windowSeconds),
            fn(): int => $this->fallback?->getCurrentCount($key, $windowSeconds) ?? 0,
            operation: 'getCurrentCount',
            key: $key,
        );
    }

    // ── Circuit Breaker ───────────────────────────────────────

    /**
     * Whether the circuit breaker is currently open (tripped).
     */
    public bool $isCircuitOpen {
        get => $this->isCircuitOpen();
    }

    /**
     * Number of consecutive failures since last success.
     */
    public int $consecutiveFailures {
        get => $this->failureCount;
    }

    /**
     * Whether the primary storage is currently being used.
     */
    public bool $isUsingPrimary {
        get => !$this->isCircuitOpen();
    }

    private function isCircuitOpen(): bool
    {
        if ($this->failureCount < $this->circuitThreshold) {
            return false;
        }

        // Check if recovery period has elapsed → half-open
        $elapsed = microtime(true) - $this->circuitOpenedAt;
        if ($elapsed >= $this->circuitRecoverySeconds) {
            return false; // Allow a probe attempt
        }

        return true;
    }

    // ── Internals ─────────────────────────────────────────────

    /**
     * Execute a primary operation with fallback on failure.
     *
     * @template T
     * @param \Closure(): T $primaryOp
     * @param \Closure(): T $fallbackOp
     * @return T
     */
    private function execute(
        \Closure $primaryOp,
        \Closure $fallbackOp,
        string $operation,
        string $key,
    ): mixed {
        // Circuit breaker is open → skip primary entirely
        if ($this->isCircuitOpen()) {
            $this->logger->debug('Rate limit circuit breaker open, using fallback', [
                'operation' => $operation,
                'key'       => $key,
            ]);
            return $fallbackOp();
        }

        try {
            $result = $primaryOp();
            $this->onSuccess();
            return $result;
        } catch (\Throwable $e) {
            $this->onFailure($e, $operation, $key);
            return $fallbackOp();
        }
    }

    private function onSuccess(): void
    {
        if ($this->failureCount > 0) {
            $this->logger->info('Rate limit primary storage recovered', [
                'previous_failures' => $this->failureCount,
            ]);
        }

        $this->failureCount    = 0;
        $this->circuitOpenedAt = 0.0;
    }

    private function onFailure(\Throwable $e, string $operation, string $key): void
    {
        $this->failureCount++;

        if ($this->failureCount >= $this->circuitThreshold && $this->circuitOpenedAt === 0.0) {
            $this->circuitOpenedAt = microtime(true);
            $this->logger->error('Rate limit circuit breaker OPENED — primary storage unavailable', [
                'threshold'       => $this->circuitThreshold,
                'recovery_seconds' => $this->circuitRecoverySeconds,
                'error'           => $e->getMessage(),
            ]);
        } else {
            $this->logger->warning('Rate limit primary storage failure', [
                'operation'      => $operation,
                'key'            => $key,
                'failure_count'  => $this->failureCount,
                'fail_open'      => $this->failOpen,
                'has_fallback'   => $this->fallback !== null,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    /**
     * Create a default BucketState for when both primary and fallback are unavailable.
     *
     * @param int  $limit    The configured limit.
     * @param bool $allow    Whether to allow the request (fail-open).
     */
    private function defaultState(int $limit, bool $allow): BucketState
    {
        return new BucketState(
            allowed: $allow,
            remaining: $allow ? $limit : 0,
            limit: $limit,
            retryAfter: $allow ? 0 : 60,
            resetAt: microtime(true) + 60,
        );
    }
}
