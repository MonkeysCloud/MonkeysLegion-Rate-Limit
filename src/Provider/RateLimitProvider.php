<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Provider;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Middleware\RateLimitMiddleware;
use MonkeysLegion\RateLimit\RateLimiter;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;
use MonkeysLegion\RateLimit\Storage\RedisStorage;
use MonkeysLegion\RateLimit\Storage\ResilientStorage;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Service provider that bootstraps the rate limiter from MLC configuration.
 *
 * Reads the `rate_limit` section from Config and creates:
 *  - StorageInterface (Redis, Memory, or ResilientStorage wrapper)
 *  - RateLimiterManager (with named limiters from config)
 *  - RateLimitMiddleware (ready for router registration)
 *  - RateLimiter facade (initialized and ready)
 *
 * Usage in a DI container or bootstrap:
 *
 *   $config   = $loader->loadOne('rate-limit');
 *   $services = RateLimitProvider::register(
 *       config: $config->get('rate_limit', []),
 *       logger: $container->get(LoggerInterface::class),
 *   );
 *
 *   // $services['manager']    → RateLimiterManager
 *   // $services['middleware']  → RateLimitMiddleware
 *   // $services['storage']    → StorageInterface
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RateLimitProvider
{
    /**
     * Bootstrap rate limiting services from MLC config.
     *
     * @param array<string, mixed>   $config  The `rate_limit` section from MLC.
     * @param LoggerInterface|null   $logger  PSR-3 logger for resilience logging.
     * @param \Redis|null            $redis   Optional pre-existing Redis connection.
     * @param callable|null          $metricsCallback Optional telemetry callback.
     *
     * @return array{
     *     manager: RateLimiterManager,
     *     middleware: RateLimitMiddleware,
     *     storage: StorageInterface,
     * }
     */
    public static function register(
        array $config = [],
        ?LoggerInterface $logger = null,
        ?\Redis $redis = null,
        ?callable $metricsCallback = null,
    ): array {
        $logger ??= new NullLogger();

        // ── 1. Build Storage ──────────────────────────────────────

        $storage = self::buildStorage($config, $logger, $redis);

        // ── 2. Build Manager ──────────────────────────────────────

        $manager = new RateLimiterManager($storage);

        // Configure IP resolution
        /** @var array<string, mixed> $ipConfig */
        $ipConfig = is_array($config['ip'] ?? null) ? $config['ip'] : [];

        $trustedProxies = self::parseTrustedProxies($ipConfig['trusted_proxies'] ?? null);
        if ($trustedProxies !== []) {
            $manager->setTrustedProxies($trustedProxies);
        }

        $hashIps = filter_var($ipConfig['hash_ips'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $manager->setHashIps($hashIps);

        // ── 3. Register Named Limiters ────────────────────────────

        /** @var array<string, mixed> $limiters */
        $limiters = is_array($config['limiters'] ?? null) ? $config['limiters'] : [];

        foreach ($limiters as $name => $limiterConfig) {
            if (!is_array($limiterConfig)) {
                continue;
            }

            $manager->define((string) $name, static fn(): array => [
                'maxAttempts'   => (int) ($limiterConfig['max_attempts'] ?? $config['max_attempts'] ?? 60),
                'windowSeconds' => (int) ($limiterConfig['window_seconds'] ?? $config['window_seconds'] ?? 60),
                'algorithm'     => (string) ($limiterConfig['algorithm'] ?? $config['algorithm'] ?? 'token_bucket'),
                'by'            => (string) ($limiterConfig['by'] ?? $config['by'] ?? 'ip'),
                'cost'          => (int) ($limiterConfig['cost'] ?? $config['cost'] ?? 1),
            ]);
        }

        // ── 4. Build Telemetry Callback ───────────────────────────

        /** @var array<string, mixed> $telemetryConfig */
        $telemetryConfig = is_array($config['telemetry'] ?? null) ? $config['telemetry'] : [];
        $telemetryEnabled = filter_var($telemetryConfig['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);

        if ($telemetryEnabled && $metricsCallback === null) {
            // Default: try to use MonkeysLegion Telemetry if available
            $metricsCallback = self::buildDefaultTelemetryCallback();
        }

        if (!$telemetryEnabled) {
            $metricsCallback = null;
        }

        // ── 5. Build Middleware ────────────────────────────────────

        $middleware = new RateLimitMiddleware(
            manager: $manager,
            metricsCallback: $metricsCallback,
        );

        // ── 6. Initialize Facade ──────────────────────────────────

        RateLimiter::init($manager);

        return [
            'manager'    => $manager,
            'middleware' => $middleware,
            'storage'    => $storage,
        ];
    }

    // ── Storage Factory ───────────────────────────────────────

    /**
     * Build the storage backend from config.
     *
     * @param array<string, mixed> $config
     */
    private static function buildStorage(
        array $config,
        LoggerInterface $logger,
        ?\Redis $redis,
    ): StorageInterface {
        /** @var array<string, mixed> $storageConfig */
        $storageConfig = is_array($config['storage'] ?? null) ? $config['storage'] : [];
        $driver = (string) ($storageConfig['driver'] ?? 'memory');

        // Build primary storage
        $primary = match ($driver) {
            'redis' => self::buildRedisStorage($storageConfig, $redis),
            'memory', 'array' => new InMemoryStorage(),
            default => new InMemoryStorage(),
        };

        // Wrap with resilience if enabled and driver is redis
        /** @var array<string, mixed> $resilienceConfig */
        $resilienceConfig = is_array($config['resilience'] ?? null) ? $config['resilience'] : [];
        $resilienceEnabled = filter_var($resilienceConfig['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);

        if ($resilienceEnabled && $driver === 'redis') {
            $failOpen = filter_var($resilienceConfig['fail_open'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $fallbackDriver = (string) ($resilienceConfig['fallback_driver'] ?? 'memory');
            $circuitThreshold = (int) ($resilienceConfig['circuit_threshold'] ?? 3);
            $circuitRecovery = (int) ($resilienceConfig['circuit_recovery_seconds'] ?? 30);

            $fallback = $fallbackDriver === 'memory' ? new InMemoryStorage() : null;

            return new ResilientStorage(
                primary: $primary,
                failOpen: $failOpen,
                fallback: $fallback,
                logger: $logger,
                circuitThreshold: $circuitThreshold,
                circuitRecoverySeconds: $circuitRecovery,
            );
        }

        return $primary;
    }

    /**
     * Build a RedisStorage instance from config.
     *
     * @param array<string, mixed> $storageConfig
     */
    private static function buildRedisStorage(
        array $storageConfig,
        ?\Redis $redis,
    ): RedisStorage {
        /** @var array<string, mixed> $redisConfig */
        $redisConfig = is_array($storageConfig['redis'] ?? null) ? $storageConfig['redis'] : [];

        // Use provided connection or create a new one
        if ($redis === null) {
            $redis = new \Redis();
            $redis->connect(
                host: (string) ($redisConfig['host'] ?? '127.0.0.1'),
                port: (int) ($redisConfig['port'] ?? 6379),
                timeout: (float) ($redisConfig['timeout'] ?? 2.0),
            );

            $username = $redisConfig['username'] ?? null;
            $password = $redisConfig['password'] ?? null;

            if (is_string($password) && $password !== '' && $password !== 'null') {
                if (is_string($username) && $username !== '' && $username !== 'null') {
                    $redis->auth([$username, $password]);
                } else {
                    $redis->auth($password);
                }
            }

            $database = (int) ($redisConfig['database'] ?? 1);
            if ($database > 0) {
                $redis->select($database);
            }
        }

        $prefix = (string) ($redisConfig['prefix'] ?? 'ml_rl:');

        return new RedisStorage($redis, $prefix);
    }

    // ── Helpers ───────────────────────────────────────────────

    /**
     * Parse trusted proxies from config (string, comma-separated, or array).
     *
     * @return list<string>
     */
    private static function parseTrustedProxies(mixed $value): array
    {
        if ($value === null || $value === 'null' || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return array_values(array_filter(array_map('trim', $value)));
        }

        if (is_string($value)) {
            return array_values(array_filter(array_map('trim', explode(',', $value))));
        }

        return [];
    }

    /**
     * Build a default telemetry callback using MonkeysLegion Telemetry if available.
     *
     * @return callable|null
     */
    private static function buildDefaultTelemetryCallback(): ?callable
    {
        // Check if MonkeysLegion Telemetry is available
        if (!class_exists('MonkeysLegion\\Telemetry\\Telemetry')) {
            return null;
        }

        return static function (string $metricName, array $labels): void {
            /** @phpstan-ignore-next-line */
            \MonkeysLegion\Telemetry\Telemetry::counter($metricName, $labels);
        };
    }
}
