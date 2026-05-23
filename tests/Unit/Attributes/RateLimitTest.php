<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Attributes;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\Attributes\RateLimit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimit::class)]
final class RateLimitTest extends TestCase
{
    #[Test]
    public function default_values(): void
    {
        $attr = new RateLimit();

        $this->assertSame(60, $attr->maxAttempts);
        $this->assertSame(60, $attr->windowSeconds);
        $this->assertSame(Algorithm::TokenBucket, $attr->algorithm);
        $this->assertSame('ip', $attr->by);
        $this->assertSame(1, $attr->cost);
        $this->assertNull($attr->limiter);
        $this->assertNull($attr->responseMessage);
        $this->assertFalse($attr->isNamedLimiter);
    }

    #[Test]
    public function custom_values(): void
    {
        $attr = new RateLimit(
            maxAttempts: 100,
            windowSeconds: 3600,
            algorithm: Algorithm::SlidingWindow,
            by: 'user+route',
            cost: 5,
            responseMessage: 'Slow down!',
        );

        $this->assertSame(100, $attr->maxAttempts);
        $this->assertSame(3600, $attr->windowSeconds);
        $this->assertSame(Algorithm::SlidingWindow, $attr->algorithm);
        $this->assertSame('user+route', $attr->by);
        $this->assertSame(5, $attr->cost);
        $this->assertSame('Slow down!', $attr->responseMessage);
    }

    #[Test]
    public function named_limiter_detection(): void
    {
        $attr = new RateLimit(limiter: 'api');

        $this->assertTrue($attr->isNamedLimiter);
        $this->assertSame('api', $attr->limiter);
    }

    #[Test]
    public function to_meta_returns_complete_array(): void
    {
        $attr = new RateLimit(
            maxAttempts: 50,
            windowSeconds: 120,
            algorithm: Algorithm::SlidingWindow,
            by: 'ip+route',
            cost: 2,
            limiter: 'premium',
            responseMessage: 'Rate limited',
        );

        $meta = $attr->toMeta();

        $this->assertSame(50, $meta['maxAttempts']);
        $this->assertSame(120, $meta['windowSeconds']);
        $this->assertSame('sliding_window', $meta['algorithm']);
        $this->assertSame('ip+route', $meta['by']);
        $this->assertSame(2, $meta['cost']);
        $this->assertSame('premium', $meta['limiter']);
        $this->assertSame('Rate limited', $meta['responseMessage']);
    }

    #[Test]
    public function attribute_is_instantiable_via_reflection(): void
    {
        $ref = new \ReflectionClass(RateLimit::class);
        $attributes = $ref->getAttributes();

        // The class itself has the #[Attribute] attribute
        $this->assertNotEmpty($attributes);

        $phpAttr = $attributes[0]->newInstance();
        $this->assertInstanceOf(\Attribute::class, $phpAttr);
    }
}
