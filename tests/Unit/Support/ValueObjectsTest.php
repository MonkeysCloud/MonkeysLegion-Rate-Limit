<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Support;

use MonkeysLegion\RateLimit\Support\BucketState;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BucketState::class)]
#[CoversClass(RateLimitResult::class)]
final class ValueObjectsTest extends TestCase
{
    // ── BucketState ───────────────────────────────────────────

    #[Test]
    public function bucket_state_construction(): void
    {
        $state = new BucketState(
            allowed: true,
            remaining: 8,
            limit: 10,
            retryAfter: 0,
            resetAt: 1716350400.5,
        );

        $this->assertTrue($state->allowed);
        $this->assertSame(8, $state->remaining);
        $this->assertSame(10, $state->limit);
        $this->assertSame(0, $state->retryAfter);
        $this->assertSame(1716350400.5, $state->resetAt);
    }

    #[Test]
    public function bucket_state_denied(): void
    {
        $state = new BucketState(
            allowed: false,
            remaining: 0,
            limit: 5,
            retryAfter: 30,
            resetAt: microtime(true) + 30,
        );

        $this->assertFalse($state->allowed);
        $this->assertSame(0, $state->remaining);
        $this->assertSame(30, $state->retryAfter);
    }

    #[Test]
    public function bucket_state_default_values(): void
    {
        $state = new BucketState(true, 5, 10);

        $this->assertSame(0, $state->retryAfter);
        $this->assertSame(0.0, $state->resetAt);
    }

    // ── RateLimitResult ───────────────────────────────────────

    #[Test]
    public function result_allowed_constructor(): void
    {
        $result = new RateLimitResult(
            allowed: true,
            limit: 100,
            remaining: 42,
            resetAt: 1716350400,
        );

        $this->assertTrue($result->allowed);
        $this->assertSame(100, $result->limit);
        $this->assertSame(42, $result->remaining);
        $this->assertSame(1716350400, $result->resetAt);
        $this->assertSame(0, $result->retryAfter);
    }

    #[Test]
    public function result_denied_constructor(): void
    {
        $result = new RateLimitResult(
            allowed: false,
            limit: 100,
            remaining: 0,
            resetAt: 1716350400,
            retryAfter: 30,
        );

        $this->assertFalse($result->allowed);
        $this->assertSame(0, $result->remaining);
        $this->assertSame(30, $result->retryAfter);
    }

    #[Test]
    public function result_exceeded_property_hook_when_allowed(): void
    {
        $result = new RateLimitResult(true, 100, 50, time() + 60);
        $this->assertFalse($result->exceeded);
    }

    #[Test]
    public function result_exceeded_property_hook_when_denied(): void
    {
        $result = new RateLimitResult(false, 100, 0, time() + 60, 30);
        $this->assertTrue($result->exceeded);
    }

    #[Test]
    public function result_retry_after_header_hook(): void
    {
        $result = new RateLimitResult(false, 100, 0, time() + 60, 45);
        $this->assertSame('45', $result->retryAfterHeader);
    }

    #[Test]
    public function result_retry_after_header_zero(): void
    {
        $result = new RateLimitResult(true, 100, 50, time() + 60, 0);
        $this->assertSame('0', $result->retryAfterHeader);
    }

    #[Test]
    public function result_allow_factory(): void
    {
        $resetAt = time() + 60;
        $result = RateLimitResult::allow(100, 42, $resetAt);

        $this->assertTrue($result->allowed);
        $this->assertSame(100, $result->limit);
        $this->assertSame(42, $result->remaining);
        $this->assertSame($resetAt, $result->resetAt);
        $this->assertSame(0, $result->retryAfter);
    }

    #[Test]
    public function result_allow_factory_clamps_negative_remaining(): void
    {
        $result = RateLimitResult::allow(10, -5, time() + 60);
        $this->assertSame(0, $result->remaining);
    }

    #[Test]
    public function result_deny_factory(): void
    {
        $resetAt = time() + 60;
        $result = RateLimitResult::deny(100, $resetAt, 30);

        $this->assertFalse($result->allowed);
        $this->assertSame(100, $result->limit);
        $this->assertSame(0, $result->remaining);
        $this->assertSame($resetAt, $result->resetAt);
        $this->assertSame(30, $result->retryAfter);
    }

    #[Test]
    public function result_deny_factory_clamps_zero_retry_after(): void
    {
        $result = RateLimitResult::deny(100, time() + 60, 0);
        $this->assertSame(1, $result->retryAfter); // min 1
    }

    #[Test]
    public function result_to_headers_when_allowed(): void
    {
        $resetAt = time() + 60;
        $result = RateLimitResult::allow(100, 42, $resetAt);
        $headers = $result->toHeaders();

        $this->assertSame('100', $headers['X-RateLimit-Limit']);
        $this->assertSame('42', $headers['X-RateLimit-Remaining']);
        $this->assertSame((string) $resetAt, $headers['X-RateLimit-Reset']);
        $this->assertArrayHasKey('X-RateLimit-Policy', $headers);
        $this->assertStringStartsWith('100;w=', $headers['X-RateLimit-Policy']);
        $this->assertArrayNotHasKey('Retry-After', $headers);
    }

    #[Test]
    public function result_to_headers_when_denied(): void
    {
        $resetAt = time() + 60;
        $result = RateLimitResult::deny(100, $resetAt, 30);
        $headers = $result->toHeaders();

        $this->assertSame('100', $headers['X-RateLimit-Limit']);
        $this->assertSame('0', $headers['X-RateLimit-Remaining']);
        $this->assertSame((string) $resetAt, $headers['X-RateLimit-Reset']);
        $this->assertArrayHasKey('X-RateLimit-Policy', $headers);
        $this->assertStringStartsWith('100;w=', $headers['X-RateLimit-Policy']);
        $this->assertSame('30', $headers['Retry-After']);
    }

    #[Test]
    public function result_properties_are_readonly(): void
    {
        $result = new RateLimitResult(true, 100, 50, time() + 60);

        $ref = new \ReflectionClass($result);
        $this->assertTrue($ref->getProperty('allowed')->isReadOnly());
        $this->assertTrue($ref->getProperty('limit')->isReadOnly());
        $this->assertTrue($ref->getProperty('remaining')->isReadOnly());
        $this->assertTrue($ref->getProperty('resetAt')->isReadOnly());
        $this->assertTrue($ref->getProperty('retryAfter')->isReadOnly());
    }
}
