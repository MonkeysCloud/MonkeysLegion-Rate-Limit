<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit;

use MonkeysLegion\RateLimit\Algorithm\SlidingWindow;
use MonkeysLegion\RateLimit\Algorithm\TokenBucket;
use MonkeysLegion\RateLimit\Attributes\RateLimit as RateLimitAttribute;
use MonkeysLegion\RateLimit\Contracts\KeyResolverInterface;
use MonkeysLegion\RateLimit\Contracts\RateLimiterInterface;
use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\KeyResolver\CompositeKeyResolver;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

use Closure;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Central factory and registry for rate limiters.
 *
 * Manages named limiters, provides factory methods for creating
 * limiters from attribute configurations, and orchestrates
 * algorithm selection and key resolution.
 *
 * Usage:
 *   $manager = new RateLimiterManager($redisStorage);
 *
 *   // Define a named limiter
 *   $manager->define('api', fn() => [
 *       'maxAttempts'   => 100,
 *       'windowSeconds' => 60,
 *       'by'            => 'ip+route',
 *       'algorithm'     => Algorithm::TokenBucket,
 *   ]);
 *
 *   // Attempt a request
 *   $result = $manager->attempt('my_key', 100, 60);
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RateLimiterManager implements RateLimiterInterface
{
    // ── State ─────────────────────────────────────────────────

    private readonly TokenBucket $tokenBucket;
    private readonly SlidingWindow $slidingWindow;

    /** @var array<string, Closure> Named limiter definitions. */
    private array $limiters = [];

    /** @var array<string, array<string, mixed>> Resolved limiter configs. */
    private array $resolvedConfigs = [];

    /** @var list<string> Trusted proxy IPs for key resolvers. */
    private array $trustedProxies = [];

    /** @var bool Whether to hash IPs for privacy. */
    private bool $hashIps = false;

    public function __construct(
        private readonly StorageInterface $storage = new InMemoryStorage(),
    ) {
        $this->tokenBucket   = new TokenBucket($this->storage);
        $this->slidingWindow = new SlidingWindow($this->storage);
    }

    // ── Configuration ─────────────────────────────────────────

    /**
     * Define a named rate limiter.
     *
     * @param string  $name     Limiter name (e.g., 'api', 'login', 'webhook').
     * @param Closure $callback Returns an array of rate limit configuration.
     */
    public function define(string $name, Closure $callback): void
    {
        $this->limiters[$name] = $callback;
        unset($this->resolvedConfigs[$name]);
    }

    /**
     * Configure trusted proxies for IP resolution.
     *
     * @param list<string> $proxies CIDR ranges or IPs.
     */
    public function setTrustedProxies(array $proxies): void
    {
        $this->trustedProxies = $proxies;
    }

    /**
     * Enable or disable IP hashing for GDPR compliance.
     */
    public function setHashIps(bool $hash): void
    {
        $this->hashIps = $hash;
    }

    // ── Named Limiters ────────────────────────────────────────

    /**
     * Get the configuration for a named limiter.
     *
     * @return array<string, mixed>
     */
    public function getNamedConfig(string $name): array
    {
        if (isset($this->resolvedConfigs[$name])) {
            return $this->resolvedConfigs[$name];
        }

        if (!isset($this->limiters[$name])) {
            throw new \InvalidArgumentException(
                "Rate limiter '{$name}' is not defined. Use define() to register it.",
            );
        }

        $config = ($this->limiters[$name])();

        if (!is_array($config)) {
            throw new \InvalidArgumentException(
                "Rate limiter '{$name}' callback must return an array.",
            );
        }

        $this->resolvedConfigs[$name] = $config;

        return $config;
    }

    /**
     * Check if a named limiter is defined.
     */
    public function hasLimiter(string $name): bool
    {
        return isset($this->limiters[$name]);
    }

    // ── Key Resolution ────────────────────────────────────────

    /**
     * Build a key resolver from a strategy string.
     *
     * @param string $strategy e.g., 'ip', 'user', 'route', 'ip+route'
     */
    public function buildKeyResolver(string $strategy): KeyResolverInterface
    {
        return CompositeKeyResolver::fromString(
            strategy: $strategy,
            trustedProxies: $this->trustedProxies,
            hashIp: $this->hashIps,
        );
    }

    // ── Attribute Factory ─────────────────────────────────────

    /**
     * Attempt a rate-limited request directly from a #[RateLimit] attribute.
     *
     * Convenience method for standalone (non-middleware) usage:
     *
     *   $attr   = new RateLimit(maxAttempts: 100, by: 'ip+route');
     *   $result = $manager->fromAttribute($attr, $request);
     *
     * @param RateLimitAttribute                  $attr    The rate limit attribute.
     * @param \Psr\Http\Message\ServerRequestInterface $request The incoming request (for key resolution).
     *
     * @return RateLimitResult
     */
    public function fromAttribute(
        RateLimitAttribute $attr,
        \Psr\Http\Message\ServerRequestInterface $request,
    ): RateLimitResult {
        // Resolve named limiter config if referenced
        $maxAttempts   = $attr->maxAttempts;
        $windowSeconds = $attr->windowSeconds;
        $algorithm     = $attr->algorithm;
        $by            = $attr->by;
        $cost          = $attr->cost;

        if ($attr->isNamedLimiter && $this->hasLimiter($attr->limiter)) {
            $namedConfig   = $this->getNamedConfig($attr->limiter);
            $maxAttempts   = (int) ($namedConfig['maxAttempts'] ?? $maxAttempts);
            $windowSeconds = (int) ($namedConfig['windowSeconds'] ?? $windowSeconds);
            $by            = (string) ($namedConfig['by'] ?? $by);
            $cost          = (int) ($namedConfig['cost'] ?? $cost);

            $algoStr = $namedConfig['algorithm'] ?? null;
            if ($algoStr !== null) {
                $algorithm = $algoStr instanceof Algorithm
                    ? $algoStr
                    : (Algorithm::tryFrom((string) $algoStr) ?? $algorithm);
            }
        }

        $resolver = $this->buildKeyResolver($by);
        $key      = $resolver->resolve($request);

        return $this->attempt($key, $maxAttempts, $windowSeconds, $algorithm, $cost);
    }

    // ── RateLimiterInterface ──────────────────────────────────

    public function attempt(
        string $key,
        int $maxAttempts,
        int $windowSeconds,
        Algorithm $algorithm = Algorithm::TokenBucket,
        int $cost = 1,
    ): RateLimitResult {
        return match ($algorithm) {
            Algorithm::TokenBucket => $this->tokenBucket->attempt(
                $key,
                $maxAttempts,
                $windowSeconds,
                $cost,
            ),
            Algorithm::SlidingWindow => $this->slidingWindow->attempt(
                $key,
                $maxAttempts,
                $windowSeconds,
            ),
        };
    }

    public function tooManyAttempts(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        return $this->remaining($key, $maxAttempts, $windowSeconds) <= 0;
    }

    public function remaining(string $key, int $maxAttempts, int $windowSeconds): int
    {
        $count = $this->storage->getCurrentCount($key, $windowSeconds);
        return max(0, $maxAttempts - $count);
    }

    public function resetIn(string $key, int $windowSeconds): int
    {
        // Approximation — accurate reset time comes from the attempt result
        return $windowSeconds;
    }

    public function clear(string $key): void
    {
        $this->storage->clear($key);
    }

    // ── Accessors ─────────────────────────────────────────────

    /**
     * The underlying storage backend.
     */
    public StorageInterface $storageBackend {
        get => $this->storage;
    }

    /**
     * The token bucket algorithm instance.
     */
    public TokenBucket $tokenBucketAlgorithm {
        get => $this->tokenBucket;
    }

    /**
     * The sliding window algorithm instance.
     */
    public SlidingWindow $slidingWindowAlgorithm {
        get => $this->slidingWindow;
    }
}
