<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\KeyResolver;

use MonkeysLegion\RateLimit\Contracts\KeyResolverInterface;

use Psr\Http\Message\ServerRequestInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Combines multiple key resolvers into a single composite key.
 *
 * This is the primary mechanism for multi-dimensional rate limiting:
 * e.g., "per-user per-route" or "per-IP per-route" buckets.
 *
 * Usage:
 *   $resolver = new CompositeKeyResolver([
 *       new IpKeyResolver(),
 *       new RouteKeyResolver(),
 *   ]);
 *   // Resolves to: "ip:192.168.1.1:route:/api/users"
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class CompositeKeyResolver implements KeyResolverInterface
{
    /** @var list<KeyResolverInterface> */
    private readonly array $resolvers;

    /**
     * @param list<KeyResolverInterface> $resolvers Resolvers to combine (order matters).
     * @param string                     $separator Key segment separator.
     */
    public function __construct(
        array $resolvers,
        private readonly string $separator = ':',
    ) {
        if ($resolvers === []) {
            throw new \InvalidArgumentException(
                'CompositeKeyResolver requires at least one resolver.',
            );
        }

        $this->resolvers = array_values($resolvers);
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $segments = [];

        foreach ($this->resolvers as $resolver) {
            $segments[] = $resolver->resolve($request);
        }

        return implode($this->separator, $segments);
    }

    public function type(): string
    {
        $types = array_map(
            static fn(KeyResolverInterface $r): string => $r->type(),
            $this->resolvers,
        );

        return implode('+', $types);
    }

    // ── Factory ───────────────────────────────────────────────

    /**
     * Build a CompositeKeyResolver from a `+` separated strategy string.
     *
     * Supported tokens: 'ip', 'user', 'route'
     *
     * @param string               $strategy e.g., 'ip+route', 'user+route'
     * @param list<string>         $trustedProxies For IpKeyResolver.
     * @param bool                 $hashIp         For IpKeyResolver.
     */
    public static function fromString(
        string $strategy,
        array $trustedProxies = [],
        bool $hashIp = false,
    ): KeyResolverInterface {
        $parts = array_map('trim', explode('+', $strategy));

        // Single resolver — return directly without wrapping
        if (count($parts) === 1) {
            return self::buildResolver($parts[0], $trustedProxies, $hashIp);
        }

        $resolvers = array_map(
            static fn(string $part): KeyResolverInterface => self::buildResolver(
                $part,
                $trustedProxies,
                $hashIp,
            ),
            $parts,
        );

        return new self($resolvers);
    }

    /**
     * @param list<string> $trustedProxies
     */
    private static function buildResolver(
        string $type,
        array $trustedProxies,
        bool $hashIp,
    ): KeyResolverInterface {
        return match ($type) {
            'ip'    => new IpKeyResolver(trustedProxies: $trustedProxies, hashIp: $hashIp),
            'user'  => new UserKeyResolver(fallback: new IpKeyResolver(
                trustedProxies: $trustedProxies,
                hashIp: $hashIp,
            )),
            'route' => new RouteKeyResolver(),
            default => throw new \InvalidArgumentException(
                "Unknown key resolver type: '{$type}'. Supported: ip, user, route.",
            ),
        };
    }
}
