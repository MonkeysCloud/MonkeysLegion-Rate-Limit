<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Middleware;

use MonkeysLegion\RateLimit\Middleware\RateLimitMiddleware;
use MonkeysLegion\RateLimit\RateLimiterManager;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Additional middleware tests covering edge cases not hit
 * by the main middleware test file.
 */
#[CoversClass(RateLimitMiddleware::class)]
final class RateLimitMiddlewareEdgeCasesTest extends TestCase
{
    private RateLimiterManager $manager;

    protected function setUp(): void
    {
        $this->manager = new RateLimiterManager(new InMemoryStorage());
    }

    #[Test]
    public function passes_through_with_empty_array_rate_limits(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);
        $request    = $this->createRequest(rateLimits: []);
        $response   = $this->createMock(ResponseInterface::class);
        $handler    = $this->createHandler($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    #[Test]
    public function passes_through_with_non_array_rate_limits(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);
        $request    = $this->createRequest(rateLimitsRaw: 'not_an_array');
        $response   = $this->createMock(ResponseInterface::class);
        $handler    = $this->createHandler($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    #[Test]
    public function custom_response_factory_is_used(): void
    {
        $customResponse = $this->createMock(ResponseInterface::class);
        $customResponse->method('getStatusCode')->willReturn(429);

        $factoryCalled = false;
        $factory = function (int $retryAfter, $result, array $headers) use (&$factoryCalled, $customResponse): ResponseInterface {
            $factoryCalled = true;
            return $customResponse;
        };

        $middleware = new RateLimitMiddleware(
            $this->manager,
            responseFactory: $factory,
        );

        $rateLimits = [self::rateLimit(maxAttempts: 1)];

        // Exhaust
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);
        $middleware->process($request, $handler);

        // Denied - should use factory
        $request = $this->createRequest(rateLimits: $rateLimits);
        $handler = $this->createHandler($response);
        $result  = $middleware->process($request, $handler);

        $this->assertTrue($factoryCalled);
        $this->assertSame($customResponse, $result);
    }

    #[Test]
    public function stacked_limits_most_restrictive_wins(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);

        $rateLimits = [
            self::rateLimit(maxAttempts: 100, by: 'ip'),      // Generous
            self::rateLimit(maxAttempts: 2, by: 'ip'),        // Tight
        ];

        // First 2 requests: should pass but with tight remaining
        for ($i = 0; $i < 2; $i++) {
            $request  = $this->createRequest(rateLimits: $rateLimits);
            $response = $this->createMock(ResponseInterface::class);
            $response->method('withHeader')->willReturn($response);
            $handler  = $this->createHandler($response);
            $middleware->process($request, $handler);
        }

        // 3rd request: tight limit exceeded
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);
        $result   = $middleware->process($request, $handler);

        $this->assertSame(429, $result->getStatusCode());
    }

    #[Test]
    public function denied_telemetry_metric_is_emitted(): void
    {
        $emittedMetrics = [];
        $callback = function (string $name, array $labels) use (&$emittedMetrics): void {
            $emittedMetrics[] = $name;
        };

        $middleware = new RateLimitMiddleware($this->manager, metricsCallback: $callback);
        $rateLimits = [self::rateLimit(maxAttempts: 1)];

        // Exhaust
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);
        $middleware->process($request, $handler);

        // Denied
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $handler  = $this->createHandler($response);
        $middleware->process($request, $handler);

        $this->assertContains('ml_rate_limit_allowed_total', $emittedMetrics);
        $this->assertContains('ml_rate_limit_denied_total', $emittedMetrics);
        $this->assertContains('ml_rate_limit_remaining', $emittedMetrics);
    }

    #[Test]
    public function sliding_window_algorithm_works_through_middleware(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);
        $rateLimits = [self::rateLimit(maxAttempts: 2, algorithm: 'sliding_window')];

        // 2 requests OK
        for ($i = 0; $i < 2; $i++) {
            $request  = $this->createRequest(rateLimits: $rateLimits);
            $response = $this->createMock(ResponseInterface::class);
            $response->method('withHeader')->willReturn($response);
            $handler  = $this->createHandler($response);
            $result   = $middleware->process($request, $handler);
            $this->assertSame($response, $result);
        }

        // 3rd denied
        $request = $this->createRequest(rateLimits: $rateLimits);
        $handler = $this->createHandler($response);
        $result  = $middleware->process($request, $handler);

        $this->assertSame(429, $result->getStatusCode());
    }

    #[Test]
    public function default_response_message_when_no_custom(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);
        $rateLimits = [self::rateLimit(maxAttempts: 1, responseMessage: null)];

        // Exhaust
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);
        $middleware->process($request, $handler);

        // Denied
        $request = $this->createRequest(rateLimits: $rateLimits);
        $handler = $this->createHandler($response);
        $result  = $middleware->process($request, $handler);

        $body = json_decode((string) $result->getBody(), true);
        $this->assertStringContainsString('Rate limit exceeded', $body['message']);
    }

    #[Test]
    public function unknown_limiter_reference_uses_inline_config(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);

        $rateLimits = [[
            'maxAttempts'     => 10,
            'windowSeconds'   => 60,
            'by'              => 'ip',
            'algorithm'       => 'token_bucket',
            'cost'            => 1,
            'limiter'         => 'nonexistent_limiter', // Not registered
            'responseMessage' => null,
        ]];

        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    #[Test]
    public function invalid_algorithm_string_falls_back_to_token_bucket(): void
    {
        $middleware = new RateLimitMiddleware($this->manager);

        $rateLimits = [self::rateLimit(algorithm: 'invalid_algo')];

        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result); // Should not crash
    }

    // ── Helpers ───────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private static function rateLimit(
        int $maxAttempts = 10,
        int $windowSeconds = 60,
        string $by = 'ip',
        string $algorithm = 'token_bucket',
        int $cost = 1,
        ?string $limiter = null,
        ?string $responseMessage = null,
    ): array {
        return [
            'maxAttempts'     => $maxAttempts,
            'windowSeconds'   => $windowSeconds,
            'by'              => $by,
            'algorithm'       => $algorithm,
            'cost'            => $cost,
            'limiter'         => $limiter,
            'responseMessage' => $responseMessage,
        ];
    }

    private function createRequest(
        ?array $rateLimits = null,
        mixed $rateLimitsRaw = '__unset__',
        string $ip = '192.168.1.1',
    ): ServerRequestInterface {
        $uri = $this->createMock(UriInterface::class);
        $uri->method('getPath')->willReturn('/api/test');

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => $ip]);
        $request->method('getUri')->willReturn($uri);
        $request->method('getHeaderLine')->willReturn('');

        $attrValue = $rateLimitsRaw !== '__unset__' ? $rateLimitsRaw : $rateLimits;

        $request->method('getAttribute')->willReturnCallback(
            fn(string $name, mixed $default = null) => match ($name) {
                '_rate_limits' => $attrValue,
                default => $default,
            },
        );

        return $request;
    }

    private function createHandler(ResponseInterface $response): RequestHandlerInterface
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);
        return $handler;
    }
}
