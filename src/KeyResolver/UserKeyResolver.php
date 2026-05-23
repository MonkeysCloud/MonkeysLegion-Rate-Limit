<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\KeyResolver;

use MonkeysLegion\RateLimit\Contracts\KeyResolverInterface;

use Psr\Http\Message\ServerRequestInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Resolves the authenticated user identifier as the bucket key.
 *
 * Reads the `_user_id` request attribute (set by the auth middleware).
 * Falls back to the IP address when the user is unauthenticated.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class UserKeyResolver implements KeyResolverInterface
{
    /**
     * @param string                  $attribute       Request attribute name for user ID.
     * @param KeyResolverInterface|null $fallback       Resolver to use when unauthenticated.
     * @param string                  $anonymousPrefix Prefix for fallback keys.
     */
    public function __construct(
        private readonly string $attribute = '_user_id',
        private readonly ?KeyResolverInterface $fallback = null,
        private readonly string $anonymousPrefix = 'anon',
    ) {}

    public function resolve(ServerRequestInterface $request): string
    {
        $userId = $request->getAttribute($this->attribute);

        if ($userId !== null && $userId !== '') {
            return 'user:' . (string) $userId;
        }

        // Fall back to IP or custom resolver
        if ($this->fallback !== null) {
            return $this->anonymousPrefix . ':' . $this->fallback->resolve($request);
        }

        // Bare IP fallback when no resolver is injected
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? '127.0.0.1';
        return $this->anonymousPrefix . ':ip:' . $ip;
    }

    public function type(): string
    {
        return 'user';
    }
}
