<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Storage;

use MonkeysLegion\RateLimit\Storage\InMemoryStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(InMemoryStorage::class)]
final class InMemoryStorageTest extends TestCase
{
    private InMemoryStorage $storage;

    protected function setUp(): void
    {
        $this->storage = new InMemoryStorage();
    }

    // ── Token Bucket ──────────────────────────────────────────

    #[Test]
    public function consume_token_allows_when_tokens_available(): void
    {
        $state = $this->storage->consumeToken('bucket', 10, 1.0);

        $this->assertTrue($state->allowed);
        $this->assertSame(10, $state->limit);
        $this->assertGreaterThanOrEqual(8, $state->remaining);
    }

    #[Test]
    public function consume_token_denies_when_exhausted(): void
    {
        // Exhaust all tokens rapidly
        for ($i = 0; $i < 5; $i++) {
            $this->storage->consumeToken('bucket', 5, 0.001); // Very slow refill
        }

        $state = $this->storage->consumeToken('bucket', 5, 0.001);
        $this->assertFalse($state->allowed);
        $this->assertSame(0, $state->remaining);
        $this->assertGreaterThan(0, $state->retryAfter);
    }

    #[Test]
    public function consume_token_with_custom_cost(): void
    {
        $state = $this->storage->consumeToken('bucket', 10, 0.001, cost: 5);
        $this->assertTrue($state->allowed);

        $state = $this->storage->consumeToken('bucket', 10, 0.001, cost: 6);
        $this->assertFalse($state->allowed);
    }

    // ── Sliding Window ────────────────────────────────────────

    #[Test]
    public function record_hit_allows_within_limit(): void
    {
        $state = $this->storage->recordHit('window', 60, 10);

        $this->assertTrue($state->allowed);
        $this->assertSame(10, $state->limit);
        $this->assertSame(9, $state->remaining);
    }

    #[Test]
    public function record_hit_denies_at_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->storage->recordHit('window', 60, 5);
        }

        $state = $this->storage->recordHit('window', 60, 5);
        $this->assertFalse($state->allowed);
        $this->assertSame(0, $state->remaining);
    }

    #[Test]
    public function record_hit_remaining_decreases(): void
    {
        $s1 = $this->storage->recordHit('window', 60, 5);
        $s2 = $this->storage->recordHit('window', 60, 5);
        $s3 = $this->storage->recordHit('window', 60, 5);

        $this->assertSame(4, $s1->remaining);
        $this->assertSame(3, $s2->remaining);
        $this->assertSame(2, $s3->remaining);
    }

    // ── Common ────────────────────────────────────────────────

    #[Test]
    public function clear_removes_bucket_state(): void
    {
        // Create state
        $this->storage->consumeToken('bucket_clear', 5, 0.001);
        $this->storage->recordHit('window_clear', 60, 5);

        // Clear
        $this->storage->clear('bucket_clear');
        $this->storage->clear('window_clear');

        // Should be fresh
        $state = $this->storage->consumeToken('bucket_clear', 5, 0.001);
        $this->assertTrue($state->allowed);
        $this->assertGreaterThanOrEqual(4, $state->remaining);

        $state = $this->storage->recordHit('window_clear', 60, 5);
        $this->assertTrue($state->allowed);
        $this->assertSame(4, $state->remaining);
    }

    #[Test]
    public function get_current_count_for_sliding_window(): void
    {
        $this->storage->recordHit('count_window', 60, 10);
        $this->storage->recordHit('count_window', 60, 10);
        $this->storage->recordHit('count_window', 60, 10);

        $count = $this->storage->getCurrentCount('count_window', 60);
        $this->assertSame(3, $count);
    }

    #[Test]
    public function get_current_count_for_token_bucket(): void
    {
        $this->storage->consumeToken('count_bucket', 10, 0.001);

        $count = $this->storage->getCurrentCount('count_bucket');
        $this->assertGreaterThanOrEqual(8, $count);
    }

    #[Test]
    public function reset_clears_all_state(): void
    {
        $this->storage->consumeToken('a', 5, 1.0);
        $this->storage->recordHit('b', 60, 5);

        $this->storage->reset();

        $this->assertSame(0, $this->storage->keyCount);
    }

    #[Test]
    public function key_count_tracks_active_keys(): void
    {
        $this->assertSame(0, $this->storage->keyCount);

        $this->storage->consumeToken('k1', 5, 1.0);
        $this->storage->recordHit('k2', 60, 5);

        $this->assertSame(2, $this->storage->keyCount);
    }

    #[Test]
    public function different_keys_are_independent(): void
    {
        // Exhaust key A
        for ($i = 0; $i < 3; $i++) {
            $this->storage->consumeToken('key_a', 3, 0.001);
        }

        // Key B should still work
        $state = $this->storage->consumeToken('key_b', 3, 0.001);
        $this->assertTrue($state->allowed);
    }
}
