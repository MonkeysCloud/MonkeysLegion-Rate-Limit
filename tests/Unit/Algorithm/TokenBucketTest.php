<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Algorithm;

use MonkeysLegion\RateLimit\Algorithm\TokenBucket;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenBucket::class)]
final class TokenBucketTest extends TestCase
{
    private InMemoryStorage $storage;
    private TokenBucket $bucket;

    protected function setUp(): void
    {
        $this->storage = new InMemoryStorage();
        $this->bucket  = new TokenBucket($this->storage);
    }

    #[Test]
    public function attempt_with_available_tokens_allows_request(): void
    {
        $result = $this->bucket->attempt('test_key', 10, 60);

        $this->assertTrue($result->allowed);
        $this->assertSame(10, $result->limit);
        $this->assertGreaterThanOrEqual(8, $result->remaining);
        $this->assertSame(0, $result->retryAfter);
    }

    #[Test]
    public function attempt_exhausts_tokens_and_denies(): void
    {
        $key = 'exhaust_key';

        // Exhaust all 5 tokens
        for ($i = 0; $i < 5; $i++) {
            $result = $this->bucket->attempt($key, 5, 60);
            $this->assertTrue($result->allowed, "Request {$i} should be allowed");
        }

        // 6th request should be denied
        $result = $this->bucket->attempt($key, 5, 60);
        $this->assertFalse($result->allowed);
        $this->assertTrue($result->exceeded);
        $this->assertSame(0, $result->remaining);
        $this->assertGreaterThan(0, $result->retryAfter);
    }

    #[Test]
    public function attempt_with_custom_cost_consumes_multiple_tokens(): void
    {
        $key = 'cost_key';

        // Consume 3 tokens at once from a bucket of 5
        $result = $this->bucket->attempt($key, 5, 60, cost: 3);
        $this->assertTrue($result->allowed);

        // Consume 3 more — should fail (only 2 remaining)
        $result = $this->bucket->attempt($key, 5, 60, cost: 3);
        $this->assertFalse($result->allowed);
    }

    #[Test]
    public function attempt_result_has_correct_headers(): void
    {
        $result = $this->bucket->attempt('header_key', 100, 60);

        $headers = $result->toHeaders();
        $this->assertArrayHasKey('X-RateLimit-Limit', $headers);
        $this->assertArrayHasKey('X-RateLimit-Remaining', $headers);
        $this->assertArrayHasKey('X-RateLimit-Reset', $headers);
        $this->assertArrayNotHasKey('Retry-After', $headers);
        $this->assertSame('100', $headers['X-RateLimit-Limit']);
    }

    #[Test]
    public function denied_result_includes_retry_after_header(): void
    {
        $key = 'denied_header_key';

        // Exhaust tokens
        for ($i = 0; $i < 3; $i++) {
            $this->bucket->attempt($key, 3, 60);
        }

        $result = $this->bucket->attempt($key, 3, 60);
        $headers = $result->toHeaders();

        $this->assertArrayHasKey('Retry-After', $headers);
        $this->assertGreaterThan(0, (int) $headers['Retry-After']);
    }

    #[Test]
    public function check_does_not_consume_tokens(): void
    {
        $key = 'check_key';

        // First attempt consumes a token
        $this->bucket->attempt($key, 10, 60);

        // Check should not consume
        $checkResult = $this->bucket->check($key, 10, 60);
        $this->assertTrue($checkResult->allowed);

        // Verify remaining hasn't changed further
        $checkResult2 = $this->bucket->check($key, 10, 60);
        $this->assertSame($checkResult->remaining, $checkResult2->remaining);
    }

    #[Test]
    public function different_keys_have_independent_buckets(): void
    {
        // Exhaust key A
        for ($i = 0; $i < 3; $i++) {
            $this->bucket->attempt('key_a', 3, 60);
        }

        // Key B should still have tokens
        $result = $this->bucket->attempt('key_b', 3, 60);
        $this->assertTrue($result->allowed);
    }

    #[Test]
    public function result_retry_after_header_returns_string(): void
    {
        $key = 'header_string_key';

        for ($i = 0; $i < 2; $i++) {
            $this->bucket->attempt($key, 2, 60);
        }

        $result = $this->bucket->attempt($key, 2, 60);
        $this->assertIsString($result->retryAfterHeader);
    }
}
