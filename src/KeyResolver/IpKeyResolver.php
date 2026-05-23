<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\KeyResolver;

use MonkeysLegion\RateLimit\Contracts\KeyResolverInterface;

use Psr\Http\Message\ServerRequestInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Resolves the client IP address as the bucket key.
 *
 * Supports trusted proxy headers (X-Forwarded-For, X-Real-IP)
 * and optional SHA-256 hashing for GDPR privacy compliance.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class IpKeyResolver implements KeyResolverInterface
{
    /**
     * @param list<string> $trustedProxies CIDR ranges or IPs to trust for forwarded headers.
     * @param bool         $hashIp         Whether to SHA-256 hash the IP for privacy.
     */
    public function __construct(
        private readonly array $trustedProxies = [],
        private readonly bool  $hashIp         = false,
    ) {}

    public function resolve(ServerRequestInterface $request): string
    {
        $ip = $this->extractClientIp($request);

        if ($this->hashIp) {
            return 'ip:' . hash('sha256', $ip);
        }

        return 'ip:' . $ip;
    }

    public function type(): string
    {
        return 'ip';
    }

    // ── Internals ─────────────────────────────────────────────

    private function extractClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $remoteAddr   = $serverParams['REMOTE_ADDR'] ?? '127.0.0.1';

        // Only check forwarded headers if the direct client is a trusted proxy
        if ($this->isTrustedProxy($remoteAddr)) {
            // X-Forwarded-For: client, proxy1, proxy2
            $forwarded = $request->getHeaderLine('X-Forwarded-For');
            if ($forwarded !== '') {
                $ips = array_map('trim', explode(',', $forwarded));
                // The leftmost non-trusted IP is the real client
                foreach ($ips as $ip) {
                    if (!$this->isTrustedProxy($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        return $ip;
                    }
                }
            }

            // X-Real-IP (single value, set by Nginx typically)
            $realIp = $request->getHeaderLine('X-Real-IP');
            if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP) !== false) {
                return $realIp;
            }
        }

        return $remoteAddr;
    }

    private function isTrustedProxy(string $ip): bool
    {
        if ($this->trustedProxies === []) {
            return false;
        }

        foreach ($this->trustedProxies as $trusted) {
            if ($this->ipInRange($ip, $trusted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if an IP is within a CIDR range or matches exactly.
     */
    private function ipInRange(string $ip, string $range): bool
    {
        if (!str_contains($range, '/')) {
            return $ip === $range;
        }

        [$subnet, $bits] = explode('/', $range, 2);
        $bitsInt = (int) $bits;

        // IPv4
        $ipLong    = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $mask = -1 << (32 - $bitsInt);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}
