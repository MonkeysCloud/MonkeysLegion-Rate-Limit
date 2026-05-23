<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Rate limiting algorithm selection.
 *
 * Token bucket is preferred for APIs that allow burst traffic
 * while maintaining a steady average. Sliding window provides
 * precise request counting without burst allowance.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
enum Algorithm: string
{
    case TokenBucket   = 'token_bucket';
    case SlidingWindow = 'sliding_window';

    /**
     * Human-readable label for dashboards and logs.
     */
    public function label(): string
    {
        return match ($this) {
            self::TokenBucket   => 'Token Bucket',
            self::SlidingWindow => 'Sliding Window',
        };
    }

    /**
     * Whether this algorithm supports burst traffic above the average rate.
     */
    public function supportsBurst(): bool
    {
        return match ($this) {
            self::TokenBucket   => true,
            self::SlidingWindow => false,
        };
    }
}
