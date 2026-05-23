<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Middleware;

use MonkeysLegion\RateLimit\Algorithm;
use MonkeysLegion\RateLimit\Contracts\KeyResolverInterface;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Support\RateLimitResult;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * PSR-15 middleware that enforces rate limits configured via
 * #[RateLimit] attributes or the router's #[Throttle] attribute.
 *
 * Reads `_rate_limits` from request attributes (set by Router dispatch),
 * evaluates each limit, and returns 429 if any limit is exceeded.
 *
 * Response headers follow RFC 6585 + draft-ietf-httpapi-ratelimit-headers:
 *   X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset, Retry-After
 *
 * Telemetry integration is optional — inject a metrics callback
 * to emit counters for allowed/denied requests.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    /**
     * @param RateLimiterManager                     $manager  Rate limiter manager.
     * @param null|callable(string, array<string, string>): void $metricsCallback Optional telemetry callback.
     * @param null|callable(int, string, array<string, string>): ResponseInterface $responseFactory Custom 429 response factory.
     */
    public function __construct(
        private readonly RateLimiterManager $manager,
        private readonly mixed $metricsCallback = null,
        private readonly mixed $responseFactory = null,
    ) {}

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        $rateLimits = $request->getAttribute('_rate_limits');

        // No rate limits configured — pass through
        if ($rateLimits === null || !is_array($rateLimits) || $rateLimits === []) {
            return $handler->handle($request);
        }

        // Evaluate each rate limit
        $mostRestrictive = null;
        $allHeaders      = [];

        /** @var array<string, mixed> $config */
        foreach ($rateLimits as $config) {
            $result = $this->evaluateLimit($request, $config);

            if ($result === null) {
                continue;
            }

            // Track the most restrictive result (lowest remaining or denied)
            if ($mostRestrictive === null
                || (!$result->allowed && $mostRestrictive->allowed)
                || ($result->remaining < $mostRestrictive->remaining)
            ) {
                $mostRestrictive = $result;
            }

            // Merge headers (most restrictive wins)
            $allHeaders = $result->toHeaders();

            // Emit telemetry
            $this->emitMetrics($result, $config);
        }

        // Rate limit exceeded — return 429
        if ($mostRestrictive !== null && !$mostRestrictive->allowed) {
            return $this->buildDeniedResponse($mostRestrictive, $config ?? [], $allHeaders);
        }

        // All limits passed — continue pipeline and attach headers
        $response = $handler->handle($request);

        if ($mostRestrictive !== null) {
            foreach ($mostRestrictive->toHeaders() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }

    // ── Internals ─────────────────────────────────────────────

    /**
     * Evaluate a single rate limit configuration.
     *
     * @param array<string, mixed> $config
     */
    private function evaluateLimit(
        ServerRequestInterface $request,
        array $config,
    ): ?RateLimitResult {
        // Handle named limiter references
        if (isset($config['limiter']) && is_string($config['limiter'])) {
            if ($this->manager->hasLimiter($config['limiter'])) {
                $config = [...$this->manager->getNamedConfig($config['limiter']), ...$config];
            }
        }

        $maxAttempts   = (int) ($config['maxAttempts'] ?? 60);
        $windowSeconds = (int) ($config['windowSeconds'] ?? 60);
        $by            = (string) ($config['by'] ?? 'ip');
        $algorithmStr  = (string) ($config['algorithm'] ?? 'token_bucket');
        $cost          = (int) ($config['cost'] ?? 1);

        $algorithm = Algorithm::tryFrom($algorithmStr) ?? Algorithm::TokenBucket;

        // Resolve the bucket key
        $resolver = $this->manager->buildKeyResolver($by);
        $key      = $resolver->resolve($request);

        return $this->manager->attempt($key, $maxAttempts, $windowSeconds, $algorithm, $cost);
    }

    /**
     * Build a 429 Too Many Requests response.
     *
     * @param array<string, mixed>  $config
     * @param array<string, string> $headers
     */
    private function buildDeniedResponse(
        RateLimitResult $result,
        array $config,
        array $headers,
    ): ResponseInterface {
        // Custom response factory
        if ($this->responseFactory !== null && is_callable($this->responseFactory)) {
            return ($this->responseFactory)($result->retryAfter, $result, $headers);
        }

        // Default JSON response
        $message = $config['responseMessage']
            ?? "Rate limit exceeded. Try again in {$result->retryAfter} seconds.";

        $body = json_encode([
            'error'       => 'Too Many Requests',
            'message'     => $message,
            'retry_after' => $result->retryAfter,
        ], JSON_THROW_ON_ERROR);

        // Build response using PSR-7 response class from the request's implementation
        // We create a minimal response — the actual class is resolved at runtime
        $headers['Content-Type'] = 'application/json';
        $headers['Retry-After']  = $result->retryAfterHeader;

        return new \MonkeysLegion\RateLimit\Support\JsonResponse($body, 429, $headers);
    }

    /**
     * Emit telemetry metrics for a rate limit evaluation.
     *
     * Emits the following metrics:
     * - `ml_rate_limit_allowed_total` — counter for allowed requests
     * - `ml_rate_limit_denied_total` — counter for denied requests
     * - `ml_rate_limit_remaining` — gauge of remaining capacity
     *
     * @param array<string, mixed> $config
     */
    private function emitMetrics(RateLimitResult $result, array $config): void
    {
        if ($this->metricsCallback === null || !is_callable($this->metricsCallback)) {
            return;
        }

        $labels = [
            'resolver'  => (string) ($config['by'] ?? 'ip'),
            'algorithm' => (string) ($config['algorithm'] ?? 'token_bucket'),
        ];

        $metricName = $result->allowed
            ? 'ml_rate_limit_allowed_total'
            : 'ml_rate_limit_denied_total';

        ($this->metricsCallback)($metricName, $labels);

        // Emit remaining gauge
        ($this->metricsCallback)('ml_rate_limit_remaining', [
            ...$labels,
            'remaining' => (string) $result->remaining,
            'limit'     => (string) $result->limit,
        ]);
    }
}
