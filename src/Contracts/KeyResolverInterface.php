<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Contracts;

use Psr\Http\Message\ServerRequestInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Resolves a unique bucket key from an incoming HTTP request.
 *
 * Implementations determine how rate limit buckets are partitioned:
 * per-IP, per-user, per-route, or any combination thereof.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
interface KeyResolverInterface
{
    /**
     * Resolve a unique identifier string from the request.
     *
     * @param ServerRequestInterface $request The incoming HTTP request.
     *
     * @return string A deterministic key string for bucket identification.
     */
    public function resolve(ServerRequestInterface $request): string;

    /**
     * Get the resolver type identifier for logging and telemetry.
     *
     * @return string e.g. 'ip', 'user', 'route', 'composite'
     */
    public function type(): string;
}
