<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\KeyResolver;

use MonkeysLegion\RateLimit\Contracts\KeyResolverInterface;

use Psr\Http\Message\ServerRequestInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Resolves the route pattern as the bucket key.
 *
 * Uses the route path pattern (e.g., `/api/v2/users/{id}`)
 * rather than the actual request path to avoid parameter
 * explosion creating unbounded key spaces.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RouteKeyResolver implements KeyResolverInterface
{
    /**
     * @param string $attribute Request attribute name for the route pattern.
     */
    public function __construct(
        private readonly string $attribute = '_route_pattern',
    ) {}

    public function resolve(ServerRequestInterface $request): string
    {
        // Try the route pattern attribute first (set by Router dispatch)
        $pattern = $request->getAttribute($this->attribute);

        if (is_string($pattern) && $pattern !== '') {
            return 'route:' . $pattern;
        }

        // Fall back to the URI path (strips query string)
        return 'route:' . $request->getUri()->getPath();
    }

    public function type(): string
    {
        return 'route';
    }
}
