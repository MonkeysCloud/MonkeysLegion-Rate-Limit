<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Exceptions;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Thrown when the rate limit storage backend encounters an error.
 *
 * Wraps underlying connection failures (Redis timeout, auth failure)
 * or script execution errors with additional context.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class StorageException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $backend = 'unknown',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            "[RateLimit:{$backend}] {$message}",
            $code,
            $previous,
        );
    }
}
