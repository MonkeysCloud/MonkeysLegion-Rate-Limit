<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\Algorithm\SlidingWindow;
use MonkeysLegion\RateLimit\Algorithm\TokenBucket;
use MonkeysLegion\RateLimit\Attributes\RateLimit;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * Additional edge-case tests for RateLimiterManager to cover
 * code paths not hit by the main test file.
 */
#[CoversClass(RateLimiterManager::class)]
final class RateLimiterManagerEdgeCasesTest extends TestCase
{
    #[Test]
    public function get_named_config_throws_for_non_array_return(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $manager->define('bad', fn() => 'not_an_array');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("must return an array");

        $manager->getNamedConfig('bad');
    }

    #[Test]
    public function define_clears_resolved_cache(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $manager->define('evolving', fn() => ['v' => 1]);

        $config1 = $manager->getNamedConfig('evolving');
        $this->assertSame(1, $config1['v']);

        // Redefine should clear cache
        $manager->define('evolving', fn() => ['v' => 2]);
        $config2 = $manager->getNamedConfig('evolving');
        $this->assertSame(2, $config2['v']);
    }

    #[Test]
    public function token_bucket_algorithm_property(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $this->assertInstanceOf(TokenBucket::class, $manager->tokenBucketAlgorithm);
    }

    #[Test]
    public function sliding_window_algorithm_property(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $this->assertInstanceOf(SlidingWindow::class, $manager->slidingWindowAlgorithm);
    }

    #[Test]
    public function set_trusted_proxies_and_hash_ips(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $manager->setTrustedProxies(['10.0.0.1', '10.0.0.2']);
        $manager->setHashIps(true);

        // Build resolver to verify it uses the configured proxies/hash
        $resolver = $manager->buildKeyResolver('ip');
        $this->assertSame('ip', $resolver->type());
    }

    #[Test]
    public function attempt_with_cost(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());

        // Cost 3 from capacity 5
        $result = $manager->attempt('cost_key', 5, 60, Algorithm::TokenBucket, 3);
        $this->assertTrue($result->allowed);

        // Cost 3 again should exceed
        $result2 = $manager->attempt('cost_key', 5, 60, Algorithm::TokenBucket, 3);
        $this->assertFalse($result2->allowed);
    }

    #[Test]
    public function too_many_attempts_after_exhaustion(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());

        // Exhaust the limit with sliding window
        for ($i = 0; $i < 3; $i++) {
            $manager->attempt('exhausted', 3, 60, Algorithm::SlidingWindow);
        }

        $this->assertTrue($manager->tooManyAttempts('exhausted', 3, 60));
    }

    #[Test]
    public function remaining_decreases_with_usage(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());

        $manager->attempt('decrement', 5, 60, Algorithm::SlidingWindow);
        $manager->attempt('decrement', 5, 60, Algorithm::SlidingWindow);

        $remaining = $manager->remaining('decrement', 5, 60);
        $this->assertSame(3, $remaining);
    }

    #[Test]
    public function remaining_clamps_to_zero(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());

        for ($i = 0; $i < 10; $i++) {
            $manager->attempt('over', 3, 60, Algorithm::SlidingWindow);
        }

        $this->assertSame(0, $manager->remaining('over', 3, 60));
    }

    #[Test]
    public function default_storage_is_in_memory(): void
    {
        $manager = new RateLimiterManager();
        $this->assertInstanceOf(InMemoryStorage::class, $manager->storageBackend);
    }

    // ── fromAttribute() Tests ─────────────────────────────────

    #[Test]
    public function from_attribute_with_inline_config(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $attr    = new RateLimit(maxAttempts: 5, windowSeconds: 60, by: 'ip');
        $request = $this->createMockRequest();

        $result = $manager->fromAttribute($attr, $request);

        $this->assertTrue($result->allowed);
        $this->assertSame(5, $result->limit);
    }

    #[Test]
    public function from_attribute_with_named_limiter(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $manager->define('api', fn() => [
            'maxAttempts'   => 100,
            'windowSeconds' => 60,
            'by'            => 'ip',
            'algorithm'     => 'token_bucket',
        ]);

        $attr    = new RateLimit(limiter: 'api');
        $request = $this->createMockRequest();

        $result = $manager->fromAttribute($attr, $request);

        $this->assertTrue($result->allowed);
        $this->assertSame(100, $result->limit);
    }

    #[Test]
    public function from_attribute_with_sliding_window(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $attr    = new RateLimit(
            maxAttempts: 3,
            windowSeconds: 60,
            algorithm: Algorithm::SlidingWindow,
            by: 'ip',
        );
        $request = $this->createMockRequest();

        $result = $manager->fromAttribute($attr, $request);
        $this->assertTrue($result->allowed);
        $this->assertSame(2, $result->remaining);
    }

    #[Test]
    public function from_attribute_with_custom_cost(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $attr    = new RateLimit(maxAttempts: 5, windowSeconds: 60, cost: 3);
        $request = $this->createMockRequest();

        $result = $manager->fromAttribute($attr, $request);
        $this->assertTrue($result->allowed);

        // Second attempt with cost 3 should exceed (5 - 3 = 2 remaining, 3 > 2)
        $result2 = $manager->fromAttribute($attr, $request);
        $this->assertFalse($result2->allowed);
    }

    #[Test]
    public function from_attribute_with_unknown_named_limiter_uses_defaults(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        $attr    = new RateLimit(maxAttempts: 10, limiter: 'nonexistent');
        $request = $this->createMockRequest();

        // Should not throw — falls back to attribute's inline config
        $result = $manager->fromAttribute($attr, $request);
        $this->assertTrue($result->allowed);
        $this->assertSame(10, $result->limit);
    }

    // ── Helpers ───────────────────────────────────────────────

    private function createMockRequest(string $ip = '192.168.1.1'): ServerRequestInterface
    {
        $uri = $this->createMock(UriInterface::class);
        $uri->method('getPath')->willReturn('/api/test');

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => $ip]);
        $request->method('getUri')->willReturn($uri);
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getAttribute')->willReturn(null);

        return $request;
    }
}
