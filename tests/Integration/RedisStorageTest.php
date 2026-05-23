<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Integration;

use MonkeysLegion\RateLimit\Storage\RedisStorage;
use MonkeysLegion\RateLimit\Support\BucketState;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for RedisStorage.
 *
 * Requires a running Redis server on localhost:6379.
 * Skipped automatically if ext-redis is not available.
 */
#[CoversClass(RedisStorage::class)]
#[RequiresPhpExtension('redis')]
final class RedisStorageTest extends TestCase
{
    private ?\Redis $redis = null;
    private ?RedisStorage $storage = null;

    protected function setUp(): void
    {
        try {
            $this->redis = new \Redis();
            $this->redis->connect('127.0.0.1', 6379, 2.0);
            $this->redis->select(15); // Use DB 15 for tests
        } catch (\RedisException) {
            $this->markTestSkipped('Redis server not available on 127.0.0.1:6379');
        }

        $this->storage = new RedisStorage($this->redis, prefix: 'test_rl:');
    }

    protected function tearDown(): void
    {
        if ($this->redis !== null) {
            // Clean up test keys
            $keys = $this->redis->keys('test_rl:*');
            if ($keys !== false && $keys !== []) {
                $this->redis->del(...$keys);
            }
        }
    }

    // ── Token Bucket ──────────────────────────────────────────

    #[Test]
    public function token_bucket_allows_request(): void
    {
        $state = $this->storage->consumeToken('tb_allow', 10, 1.0);

        $this->assertInstanceOf(BucketState::class, $state);
        $this->assertTrue($state->allowed);
        $this->assertSame(10, $state->limit);
        $this->assertGreaterThanOrEqual(8, $state->remaining);
    }

    #[Test]
    public function token_bucket_denies_when_exhausted(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->storage->consumeToken('tb_exhaust', 5, 0.001);
        }

        $state = $this->storage->consumeToken('tb_exhaust', 5, 0.001);
        $this->assertFalse($state->allowed);
        $this->assertSame(0, $state->remaining);
    }

    #[Test]
    public function token_bucket_atomic_under_rapid_calls(): void
    {
        $key      = 'tb_atomic';
        $capacity = 10;
        $allowed  = 0;

        for ($i = 0; $i < 15; $i++) {
            $state = $this->storage->consumeToken($key, $capacity, 0.001);
            if ($state->allowed) {
                $allowed++;
            }
        }

        // Exactly `capacity` requests should be allowed
        $this->assertSame($capacity, $allowed);
    }

    #[Test]
    public function token_bucket_with_custom_cost(): void
    {
        $state = $this->storage->consumeToken('tb_cost', 10, 0.001, cost: 5);
        $this->assertTrue($state->allowed);

        $state = $this->storage->consumeToken('tb_cost', 10, 0.001, cost: 6);
        $this->assertFalse($state->allowed);
    }

    // ── Sliding Window ────────────────────────────────────────

    #[Test]
    public function sliding_window_allows_request(): void
    {
        $state = $this->storage->recordHit('sw_allow', 60, 10);

        $this->assertInstanceOf(BucketState::class, $state);
        $this->assertTrue($state->allowed);
        $this->assertSame(10, $state->limit);
        $this->assertSame(9, $state->remaining);
    }

    #[Test]
    public function sliding_window_denies_at_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->storage->recordHit('sw_exhaust', 60, 5);
        }

        $state = $this->storage->recordHit('sw_exhaust', 60, 5);
        $this->assertFalse($state->allowed);
        $this->assertSame(0, $state->remaining);
    }

    #[Test]
    public function sliding_window_remaining_decreases(): void
    {
        $s1 = $this->storage->recordHit('sw_decr', 60, 5);
        $s2 = $this->storage->recordHit('sw_decr', 60, 5);
        $s3 = $this->storage->recordHit('sw_decr', 60, 5);

        $this->assertSame(4, $s1->remaining);
        $this->assertSame(3, $s2->remaining);
        $this->assertSame(2, $s3->remaining);
    }

    #[Test]
    public function sliding_window_retry_after_on_deny(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->storage->recordHit('sw_retry', 60, 3);
        }

        $state = $this->storage->recordHit('sw_retry', 60, 3);
        $this->assertFalse($state->allowed);
        $this->assertGreaterThanOrEqual(0, $state->retryAfter);
    }

    // ── Common ────────────────────────────────────────────────

    #[Test]
    public function clear_removes_key(): void
    {
        $this->storage->consumeToken('clear_test', 5, 0.001);
        $this->storage->clear('clear_test');

        $state = $this->storage->consumeToken('clear_test', 5, 0.001);
        $this->assertTrue($state->allowed);
        $this->assertGreaterThanOrEqual(4, $state->remaining);
    }

    #[Test]
    public function get_current_count_sliding_window(): void
    {
        $this->storage->recordHit('count_sw', 60, 10);
        $this->storage->recordHit('count_sw', 60, 10);

        $count = $this->storage->getCurrentCount('count_sw', 60);
        $this->assertSame(2, $count);
    }

    #[Test]
    public function key_prefix_isolation(): void
    {
        $storageA = new RedisStorage($this->redis, prefix: 'test_a:');
        $storageB = new RedisStorage($this->redis, prefix: 'test_b:');

        // Exhaust in storage A
        for ($i = 0; $i < 3; $i++) {
            $storageA->consumeToken('shared', 3, 0.001);
        }

        // Storage B should be independent
        $state = $storageB->consumeToken('shared', 3, 0.001);
        $this->assertTrue($state->allowed);

        // Cleanup
        $keys = $this->redis->keys('test_a:*');
        if ($keys !== false && $keys !== []) {
            $this->redis->del(...$keys);
        }
        $keys = $this->redis->keys('test_b:*');
        if ($keys !== false && $keys !== []) {
            $this->redis->del(...$keys);
        }
    }

    #[Test]
    public function key_prefix_property_hook(): void
    {
        $this->assertSame('test_rl:', $this->storage->keyPrefix);
    }

    #[Test]
    public function get_redis_returns_connection(): void
    {
        $this->assertSame($this->redis, $this->storage->getRedis());
    }
}
