<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimiterManager::class)]
final class RateLimiterManagerTest extends TestCase
{
    private RateLimiterManager $manager;

    protected function setUp(): void
    {
        $this->manager = new RateLimiterManager(new InMemoryStorage());
    }

    #[Test]
    public function attempt_returns_rate_limit_result(): void
    {
        $result = $this->manager->attempt('test', 10, 60);

        $this->assertInstanceOf(RateLimitResult::class, $result);
        $this->assertTrue($result->allowed);
    }

    #[Test]
    public function attempt_with_token_bucket(): void
    {
        $result = $this->manager->attempt('tb', 5, 60, Algorithm::TokenBucket);

        $this->assertTrue($result->allowed);
        $this->assertSame(5, $result->limit);
    }

    #[Test]
    public function attempt_with_sliding_window(): void
    {
        $result = $this->manager->attempt('sw', 5, 60, Algorithm::SlidingWindow);

        $this->assertTrue($result->allowed);
        $this->assertSame(5, $result->limit);
        $this->assertSame(4, $result->remaining);
    }

    #[Test]
    public function too_many_attempts_returns_false_when_under_limit(): void
    {
        $this->assertFalse($this->manager->tooManyAttempts('key', 10, 60));
    }

    #[Test]
    public function remaining_returns_max_attempts_for_fresh_key(): void
    {
        $remaining = $this->manager->remaining('fresh', 10, 60);
        $this->assertSame(10, $remaining);
    }

    #[Test]
    public function clear_resets_key_state(): void
    {
        // Consume some tokens
        $this->manager->attempt('clear_key', 5, 60, Algorithm::SlidingWindow);
        $this->manager->attempt('clear_key', 5, 60, Algorithm::SlidingWindow);

        $this->manager->clear('clear_key');

        $remaining = $this->manager->remaining('clear_key', 5, 60);
        $this->assertSame(5, $remaining);
    }

    #[Test]
    public function define_named_limiter(): void
    {
        $this->manager->define('api', fn() => [
            'maxAttempts'   => 100,
            'windowSeconds' => 60,
            'by'            => 'ip',
        ]);

        $this->assertTrue($this->manager->hasLimiter('api'));
    }

    #[Test]
    public function get_named_config(): void
    {
        $this->manager->define('login', fn() => [
            'maxAttempts'   => 5,
            'windowSeconds' => 300,
        ]);

        $config = $this->manager->getNamedConfig('login');

        $this->assertSame(5, $config['maxAttempts']);
        $this->assertSame(300, $config['windowSeconds']);
    }

    #[Test]
    public function get_named_config_caches_result(): void
    {
        $callCount = 0;
        $this->manager->define('cached', function () use (&$callCount) {
            $callCount++;
            return ['maxAttempts' => 10];
        });

        $this->manager->getNamedConfig('cached');
        $this->manager->getNamedConfig('cached');

        $this->assertSame(1, $callCount);
    }

    #[Test]
    public function get_named_config_throws_for_undefined(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'undefined' is not defined");
        $this->manager->getNamedConfig('undefined');
    }

    #[Test]
    public function has_limiter_returns_false_for_undefined(): void
    {
        $this->assertFalse($this->manager->hasLimiter('nope'));
    }

    #[Test]
    public function build_key_resolver_returns_correct_type(): void
    {
        $resolver = $this->manager->buildKeyResolver('ip');
        $this->assertSame('ip', $resolver->type());

        $resolver = $this->manager->buildKeyResolver('ip+route');
        $this->assertSame('ip+route', $resolver->type());
    }

    #[Test]
    public function storage_backend_property(): void
    {
        $this->assertInstanceOf(InMemoryStorage::class, $this->manager->storageBackend);
    }

    #[Test]
    public function reset_in_returns_window_seconds(): void
    {
        $seconds = $this->manager->resetIn('any', 120);
        $this->assertSame(120, $seconds);
    }
}
