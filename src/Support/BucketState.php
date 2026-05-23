<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Support;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Internal value object representing raw bucket/window state
 * as returned by storage backends.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final readonly class BucketState
{
    /**
     * @param bool  $allowed    Whether the request was permitted.
     * @param int   $remaining  Remaining tokens/slots in the current window.
     * @param int   $limit      Maximum capacity of the bucket/window.
     * @param int   $retryAfter Seconds until next allowed request (0 if allowed).
     * @param float $resetAt    Unix timestamp (float for sub-second precision).
     */
    public function __construct(
        public bool  $allowed,
        public int   $remaining,
        public int   $limit,
        public int   $retryAfter = 0,
        public float $resetAt    = 0.0,
    ) {}
}
