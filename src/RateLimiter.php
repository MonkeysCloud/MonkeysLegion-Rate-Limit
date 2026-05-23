<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit;

use MonkeysLegion\RateLimit\Support\RateLimitResult;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Static facade for programmatic rate limiting.
 *
 * Follows the same pattern as Telemetry::counter() / Telemetry::trace().
 * Must be initialized with a RateLimiterManager before use.
 *
 * Usage:
 *   RateLimiter::init($manager);
 *
 *   $result = RateLimiter::attempt('api:login:192.168.1.1', 5, 300);
 *   if ($result->exceeded) {
 *       throw new RateLimitExceededException($result);
 *   }
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RateLimiter
{
    private static ?RateLimiterManager $manager = null;

    /**
     * Initialize the facade with a manager instance.
     */
    public static function init(RateLimiterManager $manager): void
    {
        self::$manager = $manager;
    }

    /**
     * Get the underlying manager instance.
     *
     * @throws \RuntimeException If not initialized.
     */
    public static function manager(): RateLimiterManager
    {
        if (self::$manager === null) {
            throw new \RuntimeException(
                'RateLimiter has not been initialized. Call RateLimiter::init() first.',
            );
        }

        return self::$manager;
    }

    /**
     * Attempt a request against the rate limiter.
     */
    public static function attempt(
        string $key,
        int $maxAttempts,
        int $windowSeconds,
        Algorithm $algorithm = Algorithm::TokenBucket,
        int $cost = 1,
    ): RateLimitResult {
        return self::manager()->attempt($key, $maxAttempts, $windowSeconds, $algorithm, $cost);
    }

    /**
     * Check if the rate limit has been exceeded.
     */
    public static function tooManyAttempts(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        return self::manager()->tooManyAttempts($key, $maxAttempts, $windowSeconds);
    }

    /**
     * Get the remaining number of attempts.
     */
    public static function remaining(string $key, int $maxAttempts, int $windowSeconds): int
    {
        return self::manager()->remaining($key, $maxAttempts, $windowSeconds);
    }

    /**
     * Clear all rate limit state for a key.
     */
    public static function clear(string $key): void
    {
        self::manager()->clear($key);
    }

    /**
     * Define a named limiter on the underlying manager.
     */
    public static function define(string $name, \Closure $callback): void
    {
        self::manager()->define($name, $callback);
    }

    /**
     * Check if the facade has been initialized.
     */
    public static function isInitialized(): bool
    {
        return self::$manager !== null;
    }

    /**
     * Reset the facade (useful for testing).
     */
    public static function reset(): void
    {
        self::$manager = null;
    }
}
