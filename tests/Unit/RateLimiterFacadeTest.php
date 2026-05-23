<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\RateLimiter;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimiter::class)]
final class RateLimiterFacadeTest extends TestCase
{
    protected function setUp(): void
    {
        RateLimiter::reset();
    }

    protected function tearDown(): void
    {
        RateLimiter::reset();
    }

    #[Test]
    public function is_initialized_returns_false_before_init(): void
    {
        $this->assertFalse(RateLimiter::isInitialized());
    }

    #[Test]
    public function init_sets_manager(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $this->assertTrue(RateLimiter::isInitialized());
    }

    #[Test]
    public function manager_returns_the_initialized_manager(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $this->assertSame($manager, RateLimiter::manager());
    }

    #[Test]
    public function manager_throws_when_not_initialized(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RateLimiter has not been initialized');

        RateLimiter::manager();
    }

    #[Test]
    public function reset_clears_manager(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);
        $this->assertTrue(RateLimiter::isInitialized());

        RateLimiter::reset();
        $this->assertFalse(RateLimiter::isInitialized());
    }

    #[Test]
    public function attempt_delegates_to_manager(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $result = RateLimiter::attempt('test', 10, 60);

        $this->assertInstanceOf(RateLimitResult::class, $result);
        $this->assertTrue($result->allowed);
    }

    #[Test]
    public function attempt_with_sliding_window(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $result = RateLimiter::attempt('sw', 5, 60, Algorithm::SlidingWindow);

        $this->assertTrue($result->allowed);
        $this->assertSame(4, $result->remaining);
    }

    #[Test]
    public function attempt_with_custom_cost(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $result = RateLimiter::attempt('cost', 5, 60, Algorithm::TokenBucket, cost: 3);
        $this->assertTrue($result->allowed);
    }

    #[Test]
    public function too_many_attempts_returns_false_when_under(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $this->assertFalse(RateLimiter::tooManyAttempts('key', 10, 60));
    }

    #[Test]
    public function remaining_returns_max_for_fresh_key(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        $this->assertSame(10, RateLimiter::remaining('fresh', 10, 60));
    }

    #[Test]
    public function clear_resets_key(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        RateLimiter::attempt('clear_key', 5, 60, Algorithm::SlidingWindow);
        RateLimiter::attempt('clear_key', 5, 60, Algorithm::SlidingWindow);
        RateLimiter::clear('clear_key');

        $this->assertSame(5, RateLimiter::remaining('clear_key', 5, 60));
    }

    #[Test]
    public function define_registers_named_limiter(): void
    {
        $manager = new RateLimiterManager(new InMemoryStorage());
        RateLimiter::init($manager);

        RateLimiter::define('api', fn() => ['maxAttempts' => 100]);

        $this->assertTrue($manager->hasLimiter('api'));
    }

    #[Test]
    public function attempt_throws_when_not_initialized(): void
    {
        $this->expectException(\RuntimeException::class);
        RateLimiter::attempt('key', 10, 60);
    }

    #[Test]
    public function too_many_attempts_throws_when_not_initialized(): void
    {
        $this->expectException(\RuntimeException::class);
        RateLimiter::tooManyAttempts('key', 10, 60);
    }

    #[Test]
    public function remaining_throws_when_not_initialized(): void
    {
        $this->expectException(\RuntimeException::class);
        RateLimiter::remaining('key', 10, 60);
    }

    #[Test]
    public function clear_throws_when_not_initialized(): void
    {
        $this->expectException(\RuntimeException::class);
        RateLimiter::clear('key');
    }

    #[Test]
    public function define_throws_when_not_initialized(): void
    {
        $this->expectException(\RuntimeException::class);
        RateLimiter::define('api', fn() => []);
    }
}
