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

#[CoversClass(RateLimitMiddleware::class)]
final class RateLimitMiddlewareTest extends TestCase
{
    private RateLimiterManager $manager;
    private RateLimitMiddleware $middleware;

    protected function setUp(): void
    {
        $this->manager    = new RateLimiterManager(new InMemoryStorage());
        $this->middleware = new RateLimitMiddleware($this->manager);
    }

    #[Test]
    public function passes_through_when_no_rate_limits_configured(): void
    {
        $request  = $this->createRequest();
        $response = $this->createMock(ResponseInterface::class);
        $handler  = $this->createHandler($response);

        $result = $this->middleware->process($request, $handler);

        $this->assertSame($response, $result);
    }

    #[Test]
    public function allows_request_under_limit(): void
    {
        $rateLimits = [[
            'maxAttempts'   => 10,
            'windowSeconds' => 60,
            'by'            => 'ip',
            'algorithm'     => 'token_bucket',
            'cost'          => 1,
            'limiter'       => null,
            'responseMessage' => null,
        ]];

        $request = $this->createRequest(rateLimits: $rateLimits);

        // Create response that supports withHeader
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);

        $handler = $this->createHandler($response);

        $result = $this->middleware->process($request, $handler);

        $this->assertSame($response, $result);
    }

    #[Test]
    public function returns_429_when_limit_exceeded(): void
    {
        $rateLimits = [[
            'maxAttempts'   => 3,
            'windowSeconds' => 60,
            'by'            => 'ip',
            'algorithm'     => 'token_bucket',
            'cost'          => 1,
            'limiter'       => null,
            'responseMessage' => null,
        ]];

        // Exhaust the limit
        for ($i = 0; $i < 3; $i++) {
            $request  = $this->createRequest(rateLimits: $rateLimits);
            $response = $this->createMock(ResponseInterface::class);
            $response->method('withHeader')->willReturn($response);
            $handler  = $this->createHandler($response);
            $this->middleware->process($request, $handler);
        }

        // Next request should be denied
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);

        $result = $this->middleware->process($request, $handler);

        $this->assertSame(429, $result->getStatusCode());
    }

    #[Test]
    public function denied_response_includes_retry_after_header(): void
    {
        $rateLimits = [[
            'maxAttempts'   => 2,
            'windowSeconds' => 60,
            'by'            => 'ip',
            'algorithm'     => 'sliding_window',
            'cost'          => 1,
            'limiter'       => null,
            'responseMessage' => null,
        ]];

        // Exhaust
        for ($i = 0; $i < 2; $i++) {
            $request  = $this->createRequest(rateLimits: $rateLimits);
            $response = $this->createMock(ResponseInterface::class);
            $response->method('withHeader')->willReturn($response);
            $handler  = $this->createHandler($response);
            $this->middleware->process($request, $handler);
        }

        // Denied
        $request = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler = $this->createHandler($response);

        $result = $this->middleware->process($request, $handler);

        $this->assertSame(429, $result->getStatusCode());
        $this->assertTrue($result->hasHeader('retry-after'));
    }

    #[Test]
    public function denied_response_body_is_json(): void
    {
        $rateLimits = [[
            'maxAttempts'     => 1,
            'windowSeconds'   => 60,
            'by'              => 'ip',
            'algorithm'       => 'token_bucket',
            'cost'            => 1,
            'limiter'         => null,
            'responseMessage' => 'Custom: too fast!',
        ]];

        // Exhaust
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);
        $this->middleware->process($request, $handler);

        // Denied
        $request  = $this->createRequest(rateLimits: $rateLimits);
        $handler  = $this->createHandler($response);
        $result   = $this->middleware->process($request, $handler);

        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('Too Many Requests', $body['error']);
        $this->assertSame('Custom: too fast!', $body['message']);
        $this->assertArrayHasKey('retry_after', $body);
    }

    #[Test]
    public function emits_telemetry_metrics(): void
    {
        $emittedMetrics = [];
        $callback = function (string $name, array $labels) use (&$emittedMetrics): void {
            $emittedMetrics[] = ['name' => $name, 'labels' => $labels];
        };

        $middleware = new RateLimitMiddleware($this->manager, metricsCallback: $callback);

        $rateLimits = [[
            'maxAttempts'   => 10,
            'windowSeconds' => 60,
            'by'            => 'ip',
            'algorithm'     => 'token_bucket',
            'cost'          => 1,
            'limiter'       => null,
            'responseMessage' => null,
        ]];

        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);

        $middleware->process($request, $handler);

        $this->assertCount(2, $emittedMetrics);
        $this->assertSame('ml_rate_limit_allowed_total', $emittedMetrics[0]['name']);
        $this->assertSame('ip', $emittedMetrics[0]['labels']['resolver']);
        $this->assertSame('ml_rate_limit_remaining', $emittedMetrics[1]['name']);
        $this->assertArrayHasKey('remaining', $emittedMetrics[1]['labels']);
        $this->assertArrayHasKey('limit', $emittedMetrics[1]['labels']);
    }

    #[Test]
    public function handles_named_limiter_reference(): void
    {
        $this->manager->define('api', fn() => [
            'maxAttempts'   => 100,
            'windowSeconds' => 60,
            'by'            => 'ip',
            'algorithm'     => 'token_bucket',
        ]);

        $rateLimits = [[
            'limiter'         => 'api',
            'maxAttempts'     => 100,
            'windowSeconds'   => 60,
            'by'              => 'ip',
            'algorithm'       => 'token_bucket',
            'cost'            => 1,
            'responseMessage' => null,
        ]];

        $request  = $this->createRequest(rateLimits: $rateLimits);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturn($response);
        $handler  = $this->createHandler($response);

        $result = $this->middleware->process($request, $handler);

        $this->assertSame($response, $result);
    }

    // ── Helpers ───────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>>|null $rateLimits
     */
    private function createRequest(?array $rateLimits = null, string $ip = '192.168.1.1'): ServerRequestInterface
    {
        $uri = $this->createMock(UriInterface::class);
        $uri->method('getPath')->willReturn('/api/test');

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => $ip]);
        $request->method('getUri')->willReturn($uri);
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getAttribute')->willReturnCallback(
            fn(string $name, mixed $default = null) => match ($name) {
                '_rate_limits' => $rateLimits,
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
