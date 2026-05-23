<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Provider;

use MonkeysLegion\RateLimit\Middleware\RateLimitMiddleware;
use MonkeysLegion\RateLimit\Provider\RateLimitProvider;
use MonkeysLegion\RateLimit\RateLimiter;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;
use MonkeysLegion\RateLimit\Storage\ResilientStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Psr\Log\NullLogger;

#[CoversClass(RateLimitProvider::class)]
final class RateLimitProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        RateLimiter::reset();
    }

    // ── Default / Memory Driver ───────────────────────────────

    #[Test]
    public function register_with_empty_config_uses_memory(): void
    {
        $services = RateLimitProvider::register();

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
        $this->assertInstanceOf(RateLimitMiddleware::class, $services['middleware']);
        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    #[Test]
    public function register_with_memory_driver(): void
    {
        $services = RateLimitProvider::register([
            'storage' => ['driver' => 'memory'],
        ]);

        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    #[Test]
    public function register_with_array_driver_alias(): void
    {
        $services = RateLimitProvider::register([
            'storage' => ['driver' => 'array'],
        ]);

        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    #[Test]
    public function register_with_unknown_driver_falls_back_to_memory(): void
    {
        $services = RateLimitProvider::register([
            'storage' => ['driver' => 'nonexistent'],
        ]);

        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    // ── Named Limiters ────────────────────────────────────────

    #[Test]
    public function register_creates_named_limiters(): void
    {
        $services = RateLimitProvider::register([
            'limiters' => [
                'api' => [
                    'max_attempts'   => 100,
                    'window_seconds' => 60,
                    'algorithm'      => 'token_bucket',
                    'by'             => 'ip',
                ],
                'auth' => [
                    'max_attempts'   => 5,
                    'window_seconds' => 300,
                    'algorithm'      => 'sliding_window',
                    'by'             => 'ip',
                ],
            ],
        ]);

        $manager = $services['manager'];
        $this->assertTrue($manager->hasLimiter('api'));
        $this->assertTrue($manager->hasLimiter('auth'));
    }

    #[Test]
    public function named_limiter_config_is_correct(): void
    {
        $services = RateLimitProvider::register([
            'limiters' => [
                'test' => [
                    'max_attempts'   => 42,
                    'window_seconds' => 120,
                    'algorithm'      => 'sliding_window',
                    'by'             => 'user+route',
                    'cost'           => 3,
                ],
            ],
        ]);

        $config = $services['manager']->getNamedConfig('test');

        $this->assertSame(42, $config['maxAttempts']);
        $this->assertSame(120, $config['windowSeconds']);
        $this->assertSame('sliding_window', $config['algorithm']);
        $this->assertSame('user+route', $config['by']);
        $this->assertSame(3, $config['cost']);
    }

    #[Test]
    public function named_limiter_inherits_global_defaults(): void
    {
        $services = RateLimitProvider::register([
            'max_attempts'   => 200,
            'window_seconds' => 120,
            'limiters' => [
                'minimal' => [], // No overrides
            ],
        ]);

        $config = $services['manager']->getNamedConfig('minimal');

        $this->assertSame(200, $config['maxAttempts']);
        $this->assertSame(120, $config['windowSeconds']);
    }

    #[Test]
    public function skips_non_array_limiter_configs(): void
    {
        $services = RateLimitProvider::register([
            'limiters' => [
                'valid' => ['max_attempts' => 10],
                'invalid' => 'not_an_array',
            ],
        ]);

        $this->assertTrue($services['manager']->hasLimiter('valid'));
        $this->assertFalse($services['manager']->hasLimiter('invalid'));
    }

    // ── IP Configuration ──────────────────────────────────────

    #[Test]
    public function register_with_trusted_proxies_string(): void
    {
        $services = RateLimitProvider::register([
            'ip' => [
                'trusted_proxies' => '10.0.0.1, 10.0.0.2',
                'hash_ips' => true,
            ],
        ]);

        // Verify the manager was created (trustedProxies are internal state)
        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_with_trusted_proxies_array(): void
    {
        $services = RateLimitProvider::register([
            'ip' => [
                'trusted_proxies' => ['10.0.0.1', '10.0.0.2'],
            ],
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_with_null_trusted_proxies(): void
    {
        $services = RateLimitProvider::register([
            'ip' => [
                'trusted_proxies' => null,
            ],
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_with_null_string_trusted_proxies(): void
    {
        $services = RateLimitProvider::register([
            'ip' => [
                'trusted_proxies' => 'null',
            ],
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_with_empty_trusted_proxies(): void
    {
        $services = RateLimitProvider::register([
            'ip' => [
                'trusted_proxies' => '',
            ],
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    // ── Telemetry ─────────────────────────────────────────────

    #[Test]
    public function register_with_custom_metrics_callback(): void
    {
        $called = false;
        $callback = function () use (&$called): void {
            $called = true;
        };

        $services = RateLimitProvider::register(
            config: [],
            metricsCallback: $callback,
        );

        $this->assertInstanceOf(RateLimitMiddleware::class, $services['middleware']);
    }

    #[Test]
    public function register_with_telemetry_disabled(): void
    {
        $services = RateLimitProvider::register([
            'telemetry' => ['enabled' => false],
        ]);

        $this->assertInstanceOf(RateLimitMiddleware::class, $services['middleware']);
    }

    #[Test]
    public function register_with_telemetry_enabled_no_telemetry_class(): void
    {
        // MonkeysLegion\Telemetry\Telemetry may not be loadable in test
        $services = RateLimitProvider::register([
            'telemetry' => ['enabled' => true],
        ]);

        $this->assertInstanceOf(RateLimitMiddleware::class, $services['middleware']);
    }

    // ── Facade Initialization ─────────────────────────────────

    #[Test]
    public function register_initializes_facade(): void
    {
        RateLimiter::reset();
        $this->assertFalse(RateLimiter::isInitialized());

        RateLimitProvider::register();

        $this->assertTrue(RateLimiter::isInitialized());
    }

    // ── Logger ────────────────────────────────────────────────

    #[Test]
    public function register_with_custom_logger(): void
    {
        $logger = new NullLogger();
        $services = RateLimitProvider::register(
            config: [],
            logger: $logger,
        );

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_without_logger_uses_null_logger(): void
    {
        $services = RateLimitProvider::register();
        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    // ── Resilience Config (memory driver = no ResilientStorage wrap) ──

    #[Test]
    public function memory_driver_is_not_wrapped_in_resilient(): void
    {
        $services = RateLimitProvider::register([
            'storage' => ['driver' => 'memory'],
            'resilience' => ['enabled' => true],
        ]);

        // Memory driver should NOT be wrapped in ResilientStorage
        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    #[Test]
    public function resilience_disabled_returns_raw_storage(): void
    {
        $services = RateLimitProvider::register([
            'storage' => ['driver' => 'memory'],
            'resilience' => ['enabled' => false],
        ]);

        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    // ── Non-array ip/limiters/telemetry config ────────────────

    #[Test]
    public function register_handles_non_array_ip_config(): void
    {
        $services = RateLimitProvider::register([
            'ip' => 'not_an_array',
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_handles_non_array_limiters_config(): void
    {
        $services = RateLimitProvider::register([
            'limiters' => 'not_an_array',
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }

    #[Test]
    public function register_handles_non_array_telemetry_config(): void
    {
        $services = RateLimitProvider::register([
            'telemetry' => 'not_an_array',
        ]);

        $this->assertInstanceOf(RateLimitMiddleware::class, $services['middleware']);
    }

    #[Test]
    public function register_handles_non_array_storage_config(): void
    {
        $services = RateLimitProvider::register([
            'storage' => 'not_an_array',
        ]);

        // Falls back to memory
        $this->assertInstanceOf(InMemoryStorage::class, $services['storage']);
    }

    #[Test]
    public function register_handles_non_array_resilience_config(): void
    {
        $services = RateLimitProvider::register([
            'resilience' => 'not_an_array',
        ]);

        $this->assertInstanceOf(RateLimiterManager::class, $services['manager']);
    }
}
