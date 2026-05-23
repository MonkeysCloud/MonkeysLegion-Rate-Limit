<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit;

use MonkeysLegion\RateLimit\Algorithm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Algorithm::class)]
final class AlgorithmTest extends TestCase
{
    #[Test]
    public function token_bucket_has_correct_value(): void
    {
        $this->assertSame('token_bucket', Algorithm::TokenBucket->value);
    }

    #[Test]
    public function sliding_window_has_correct_value(): void
    {
        $this->assertSame('sliding_window', Algorithm::SlidingWindow->value);
    }

    #[Test]
    public function token_bucket_label(): void
    {
        $this->assertSame('Token Bucket', Algorithm::TokenBucket->label());
    }

    #[Test]
    public function sliding_window_label(): void
    {
        $this->assertSame('Sliding Window', Algorithm::SlidingWindow->label());
    }

    #[Test]
    public function token_bucket_supports_burst(): void
    {
        $this->assertTrue(Algorithm::TokenBucket->supportsBurst());
    }

    #[Test]
    public function sliding_window_does_not_support_burst(): void
    {
        $this->assertFalse(Algorithm::SlidingWindow->supportsBurst());
    }

    #[Test]
    public function from_valid_string(): void
    {
        $this->assertSame(Algorithm::TokenBucket, Algorithm::from('token_bucket'));
        $this->assertSame(Algorithm::SlidingWindow, Algorithm::from('sliding_window'));
    }

    #[Test]
    public function from_invalid_string_throws(): void
    {
        $this->expectException(\ValueError::class);
        Algorithm::from('invalid');
    }

    #[Test]
    public function try_from_valid_string(): void
    {
        $this->assertSame(Algorithm::TokenBucket, Algorithm::tryFrom('token_bucket'));
        $this->assertSame(Algorithm::SlidingWindow, Algorithm::tryFrom('sliding_window'));
    }

    #[Test]
    public function try_from_invalid_string_returns_null(): void
    {
        $this->assertNull(Algorithm::tryFrom('invalid'));
    }

    #[Test]
    public function cases_returns_both_algorithms(): void
    {
        $cases = Algorithm::cases();
        $this->assertCount(2, $cases);
        $this->assertContains(Algorithm::TokenBucket, $cases);
        $this->assertContains(Algorithm::SlidingWindow, $cases);
    }
}
