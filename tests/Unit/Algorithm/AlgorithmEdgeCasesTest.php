<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Algorithm;

use MonkeysLegion\RateLimit\Algorithm\SlidingWindow;
use MonkeysLegion\RateLimit\Algorithm\TokenBucket;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Additional edge-case tests for algorithm classes to cover
 * check-denied branches, zero-window edge cases, and stateToResult
 * resetAt-in-the-past fixup.
 */
#[CoversClass(SlidingWindow::class)]
#[CoversClass(TokenBucket::class)]
final class AlgorithmEdgeCasesTest extends TestCase
{
    // ── SlidingWindow check() deny branch ─────────────────────

    #[Test]
    public function sliding_window_check_denies_when_exhausted(): void
    {
        $storage = new InMemoryStorage();
        $sw      = new SlidingWindow($storage);

        // Exhaust all 3 slots
        $sw->attempt('key', 3, 60);
        $sw->attempt('key', 3, 60);
        $sw->attempt('key', 3, 60);

        // check() should report denied
        $result = $sw->check('key', 3, 60);
        $this->assertFalse($result->allowed);
        $this->assertSame(0, $result->remaining);
        $this->assertGreaterThan(0, $result->retryAfter);
    }

    #[Test]
    public function sliding_window_check_allows_when_under_limit(): void
    {
        $storage = new InMemoryStorage();
        $sw      = new SlidingWindow($storage);

        $sw->attempt('key', 5, 60);

        $result = $sw->check('key', 5, 60);
        $this->assertTrue($result->allowed);
        $this->assertSame(4, $result->remaining);
    }

    // ── TokenBucket zero window ───────────────────────────────

    #[Test]
    public function token_bucket_with_zero_window_uses_max_as_rate(): void
    {
        $storage = new InMemoryStorage();
        $tb      = new TokenBucket($storage);

        $result = $tb->attempt('key', 10, 0);
        $this->assertTrue($result->allowed);
        $this->assertSame(10, $result->limit);
    }

    // ── TokenBucket denied result ─────────────────────────────

    #[Test]
    public function token_bucket_denied_has_retry_after_at_least_one(): void
    {
        $storage = new InMemoryStorage();
        $tb      = new TokenBucket($storage);

        // Exhaust with very fast rate so retryAfter could be <1
        for ($i = 0; $i < 3; $i++) {
            $tb->attempt('key', 3, 1); // 1 second window = very fast refill
        }

        $result = $tb->attempt('key', 3, 1);
        $this->assertFalse($result->allowed);
        $this->assertGreaterThanOrEqual(1, $result->retryAfter);
    }

    // ── SlidingWindow denied result ───────────────────────────

    #[Test]
    public function sliding_window_denied_has_retry_after_at_least_one(): void
    {
        $storage = new InMemoryStorage();
        $sw      = new SlidingWindow($storage);

        for ($i = 0; $i < 3; $i++) {
            $sw->attempt('key', 3, 60);
        }

        $result = $sw->attempt('key', 3, 60);
        $this->assertFalse($result->allowed);
        $this->assertGreaterThanOrEqual(1, $result->retryAfter);
    }

    // ── TokenBucket check ─────────────────────────────────────

    #[Test]
    public function token_bucket_check_returns_remaining_tokens(): void
    {
        $storage = new InMemoryStorage();
        $tb      = new TokenBucket($storage);

        $tb->attempt('key', 10, 60);
        $result = $tb->check('key', 10, 60);

        $this->assertTrue($result->allowed);
        // InMemory consumeToken returns tokens as remaining, check uses getCurrentCount
        $this->assertGreaterThanOrEqual(0, $result->remaining);
    }

    // ── Reset at always in future ─────────────────────────────

    #[Test]
    public function token_bucket_reset_at_is_in_future(): void
    {
        $storage = new InMemoryStorage();
        $tb      = new TokenBucket($storage);

        $result = $tb->attempt('key', 5, 60);
        $this->assertGreaterThanOrEqual(time(), $result->resetAt);
    }

    #[Test]
    public function sliding_window_reset_at_is_in_future(): void
    {
        $storage = new InMemoryStorage();
        $sw      = new SlidingWindow($storage);

        $result = $sw->attempt('key', 5, 60);
        $this->assertGreaterThanOrEqual(time(), $result->resetAt);
    }
}
