<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Attributes;

use MonkeysLegion\RateLimit\Algorithm;

use Attribute;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Apply rate limiting to a controller class or individual route method.
 *
 * Repeatable: stack multiple rate limits on one endpoint for
 * independent per-IP and per-user limits simultaneously.
 *
 * Usage:
 *   // 60 requests per minute, per-IP, token bucket
 *   #[RateLimit(maxAttempts: 60, windowSeconds: 60)]
 *
 *   // 5 requests per hour, per-user, sliding window
 *   #[RateLimit(maxAttempts: 5, windowSeconds: 3600, algorithm: Algorithm::SlidingWindow, by: 'user')]
 *
 *   // Stacked: global IP + per-user per-route
 *   #[RateLimit(maxAttempts: 1000, windowSeconds: 3600, by: 'ip')]
 *   #[RateLimit(maxAttempts: 100, windowSeconds: 60, by: 'user+route')]
 *
 *   // Named limiter reference
 *   #[RateLimit(limiter: 'api')]
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class RateLimit
{
    /**
     * @param int       $maxAttempts     Maximum attempts allowed in the window.
     * @param int       $windowSeconds   Time window in seconds.
     * @param Algorithm $algorithm       Rate limiting algorithm.
     * @param string    $by              Key strategy: 'ip', 'user', 'route', 'ip+route', 'user+route'.
     * @param int       $cost            Token cost per request (token bucket only).
     * @param ?string   $limiter         Named limiter reference (overrides other params if set).
     * @param ?string   $responseMessage Custom 429 response message.
     */
    public function __construct(
        public readonly int       $maxAttempts     = 60,
        public readonly int       $windowSeconds   = 60,
        public readonly Algorithm $algorithm       = Algorithm::TokenBucket,
        public readonly string    $by              = 'ip',
        public readonly int       $cost            = 1,
        public readonly ?string   $limiter         = null,
        public readonly ?string   $responseMessage = null,
    ) {}

    /**
     * Whether this attribute references a named limiter.
     */
    public bool $isNamedLimiter {
        get => $this->limiter !== null;
    }

    /**
     * Convert to array for route meta storage.
     *
     * @return array<string, mixed>
     */
    public function toMeta(): array
    {
        return [
            'maxAttempts'     => $this->maxAttempts,
            'windowSeconds'   => $this->windowSeconds,
            'algorithm'       => $this->algorithm->value,
            'by'              => $this->by,
            'cost'            => $this->cost,
            'limiter'         => $this->limiter,
            'responseMessage' => $this->responseMessage,
        ];
    }
}
