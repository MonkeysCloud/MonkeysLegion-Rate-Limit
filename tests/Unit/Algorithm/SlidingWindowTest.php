<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Algorithm;

use MonkeysLegion\RateLimit\Algorithm\SlidingWindow;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SlidingWindow::class)]
final class SlidingWindowTest extends TestCase
{
    private InMemoryStorage $storage;
    private SlidingWindow $window;

    protected function setUp(): void
    {
        $this->storage = new InMemoryStorage();
        $this->window  = new SlidingWindow($this->storage);
    }

    #[Test]
    public function attempt_within_limit_allows_request(): void
    {
        $result = $this->window->attempt('test_key', 10, 60);

        $this->assertTrue($result->allowed);
        $this->assertSame(10, $result->limit);
        $this->assertSame(9, $result->remaining);
    }

    #[Test]
    public function attempt_at_limit_denies_request(): void
    {
        $key = 'exhaust_key';

        // Use all 5 slots
        for ($i = 0; $i < 5; $i++) {
            $result = $this->window->attempt($key, 5, 60);
            $this->assertTrue($result->allowed, "Request {$i} should be allowed");
        }

        // 6th request should be denied
        $result = $this->window->attempt($key, 5, 60);
        $this->assertFalse($result->allowed);
        $this->assertSame(0, $result->remaining);
    }

    #[Test]
    public function denied_request_has_retry_after(): void
    {
        $key = 'retry_key';

        for ($i = 0; $i < 3; $i++) {
            $this->window->attempt($key, 3, 60);
        }

        $result = $this->window->attempt($key, 3, 60);
        $this->assertFalse($result->allowed);
        $this->assertGreaterThanOrEqual(0, $result->retryAfter);
    }

    #[Test]
    public function remaining_decreases_with_each_attempt(): void
    {
        $key = 'decrement_key';

        $result1 = $this->window->attempt($key, 5, 60);
        $result2 = $this->window->attempt($key, 5, 60);
        $result3 = $this->window->attempt($key, 5, 60);

        $this->assertSame(4, $result1->remaining);
        $this->assertSame(3, $result2->remaining);
        $this->assertSame(2, $result3->remaining);
    }

    #[Test]
    public function check_does_not_record_hit(): void
    {
        $key = 'check_key';

        // Record 2 hits
        $this->window->attempt($key, 10, 60);
        $this->window->attempt($key, 10, 60);

        // Check should not add another hit
        $check1 = $this->window->check($key, 10, 60);
        $check2 = $this->window->check($key, 10, 60);

        $this->assertSame($check1->remaining, $check2->remaining);
    }

    #[Test]
    public function different_keys_are_independent(): void
    {
        // Exhaust key_a
        for ($i = 0; $i < 3; $i++) {
            $this->window->attempt('key_a', 3, 60);
        }

        $resultA = $this->window->attempt('key_a', 3, 60);
        $resultB = $this->window->attempt('key_b', 3, 60);

        $this->assertFalse($resultA->allowed);
        $this->assertTrue($resultB->allowed);
    }

    #[Test]
    public function result_provides_correct_limit(): void
    {
        $result = $this->window->attempt('limit_key', 42, 120);

        $this->assertSame(42, $result->limit);
    }

    #[Test]
    public function result_has_valid_reset_at(): void
    {
        $result = $this->window->attempt('reset_key', 10, 60);

        $this->assertGreaterThan(time(), $result->resetAt);
        $this->assertLessThanOrEqual(time() + 61, $result->resetAt);
    }
}
