<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Exceptions;

use MonkeysLegion\RateLimit\Exceptions\RateLimitExceededException;
use MonkeysLegion\RateLimit\Exceptions\StorageException;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimitExceededException::class)]
#[CoversClass(StorageException::class)]
final class ExceptionsTest extends TestCase
{
    // ── RateLimitExceededException ─────────────────────────────

    #[Test]
    public function rate_limit_exceeded_has_default_message(): void
    {
        $result = RateLimitResult::deny(100, time() + 60, 30);
        $e = new RateLimitExceededException($result);

        $this->assertSame('Rate limit exceeded', $e->getMessage());
        $this->assertSame(429, $e->getCode());
    }

    #[Test]
    public function rate_limit_exceeded_custom_message(): void
    {
        $result = RateLimitResult::deny(100, time() + 60, 30);
        $e = new RateLimitExceededException($result, 'Too fast!', 503);

        $this->assertSame('Too fast!', $e->getMessage());
        $this->assertSame(503, $e->getCode());
    }

    #[Test]
    public function rate_limit_exceeded_with_previous(): void
    {
        $prev = new \RuntimeException('inner');
        $result = RateLimitResult::deny(100, time() + 60, 30);
        $e = new RateLimitExceededException($result, previous: $prev);

        $this->assertSame($prev, $e->getPrevious());
    }

    #[Test]
    public function rate_limit_exceeded_exposes_result(): void
    {
        $result = RateLimitResult::deny(100, time() + 60, 30);
        $e = new RateLimitExceededException($result);

        $this->assertSame($result, $e->result);
    }

    #[Test]
    public function rate_limit_exceeded_retry_after_hook(): void
    {
        $result = RateLimitResult::deny(100, time() + 60, 45);
        $e = new RateLimitExceededException($result);

        $this->assertSame(45, $e->retryAfter);
    }

    #[Test]
    public function rate_limit_exceeded_limit_hook(): void
    {
        $result = RateLimitResult::deny(200, time() + 60, 10);
        $e = new RateLimitExceededException($result);

        $this->assertSame(200, $e->limit);
    }

    #[Test]
    public function rate_limit_exceeded_reset_at_hook(): void
    {
        $resetAt = time() + 120;
        $result = RateLimitResult::deny(100, $resetAt, 10);
        $e = new RateLimitExceededException($result);

        $this->assertSame($resetAt, $e->resetAt);
    }

    // ── StorageException ──────────────────────────────────────

    #[Test]
    public function storage_exception_default_backend(): void
    {
        $e = new StorageException('Connection failed');

        $this->assertStringContainsString('unknown', $e->getMessage());
        $this->assertStringContainsString('Connection failed', $e->getMessage());
        $this->assertSame('unknown', $e->backend);
    }

    #[Test]
    public function storage_exception_redis_backend(): void
    {
        $e = new StorageException('Timeout', 'redis');

        $this->assertStringContainsString('[RateLimit:redis]', $e->getMessage());
        $this->assertStringContainsString('Timeout', $e->getMessage());
        $this->assertSame('redis', $e->backend);
    }

    #[Test]
    public function storage_exception_with_code_and_previous(): void
    {
        $prev = new \RuntimeException('underlying');
        $e = new StorageException('Script error', 'redis', 42, $prev);

        $this->assertSame(42, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
    }

    #[Test]
    public function storage_exception_is_runtime_exception(): void
    {
        $e = new StorageException('test');
        $this->assertInstanceOf(\RuntimeException::class, $e);
    }
}
