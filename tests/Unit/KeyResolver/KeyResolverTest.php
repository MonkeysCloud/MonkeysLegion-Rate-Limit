<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\KeyResolver;

use MonkeysLegion\RateLimit\KeyResolver\CompositeKeyResolver;
use MonkeysLegion\RateLimit\KeyResolver\IpKeyResolver;
use MonkeysLegion\RateLimit\KeyResolver\RouteKeyResolver;
use MonkeysLegion\RateLimit\KeyResolver\UserKeyResolver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;

#[CoversClass(IpKeyResolver::class)]
#[CoversClass(UserKeyResolver::class)]
#[CoversClass(RouteKeyResolver::class)]
#[CoversClass(CompositeKeyResolver::class)]
final class KeyResolverTest extends TestCase
{
    #[Test]
    public function ip_resolver_extracts_remote_addr(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1');

        $resolver = new IpKeyResolver();
        $key = $resolver->resolve($request);

        $this->assertSame('ip:10.0.0.1', $key);
        $this->assertSame('ip', $resolver->type());
    }

    #[Test]
    public function ip_resolver_uses_forwarded_header_for_trusted_proxy(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1', forwarded: '203.0.113.50, 10.0.0.1');

        $resolver = new IpKeyResolver(trustedProxies: ['10.0.0.1']);
        $key = $resolver->resolve($request);

        $this->assertSame('ip:203.0.113.50', $key);
    }

    #[Test]
    public function ip_resolver_ignores_forwarded_header_for_untrusted_proxy(): void
    {
        $request = $this->createRequestWithIp('192.168.1.1', forwarded: '203.0.113.50');

        $resolver = new IpKeyResolver(trustedProxies: ['10.0.0.0/8']);
        $key = $resolver->resolve($request);

        $this->assertSame('ip:192.168.1.1', $key);
    }

    #[Test]
    public function ip_resolver_hashes_ip_when_enabled(): void
    {
        $request = $this->createRequestWithIp('192.168.1.1');

        $resolver = new IpKeyResolver(hashIp: true);
        $key = $resolver->resolve($request);

        $expectedHash = hash('sha256', '192.168.1.1');
        $this->assertSame("ip:{$expectedHash}", $key);
    }

    #[Test]
    public function user_resolver_uses_user_id_attribute(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1');
        $request = $this->withAttribute($request, '_user_id', 42);

        $resolver = new UserKeyResolver();
        $key = $resolver->resolve($request);

        $this->assertSame('user:42', $key);
        $this->assertSame('user', $resolver->type());
    }

    #[Test]
    public function user_resolver_falls_back_to_ip_when_unauthenticated(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1');

        $resolver = new UserKeyResolver();
        $key = $resolver->resolve($request);

        $this->assertStringContainsString('anon', $key);
        $this->assertStringContainsString('10.0.0.1', $key);
    }

    #[Test]
    public function route_resolver_uses_route_pattern_attribute(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1', path: '/api/users/123');
        $request = $this->withAttribute($request, '_route_pattern', '/api/users/{id}');

        $resolver = new RouteKeyResolver();
        $key = $resolver->resolve($request);

        $this->assertSame('route:/api/users/{id}', $key);
        $this->assertSame('route', $resolver->type());
    }

    #[Test]
    public function route_resolver_falls_back_to_uri_path(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1', path: '/api/users');

        $resolver = new RouteKeyResolver();
        $key = $resolver->resolve($request);

        $this->assertSame('route:/api/users', $key);
    }

    #[Test]
    public function composite_resolver_combines_multiple_keys(): void
    {
        $request = $this->createRequestWithIp('10.0.0.1', path: '/api/users');

        $resolver = new CompositeKeyResolver([
            new IpKeyResolver(),
            new RouteKeyResolver(),
        ]);

        $key = $resolver->resolve($request);

        $this->assertSame('ip:10.0.0.1:route:/api/users', $key);
        $this->assertSame('ip+route', $resolver->type());
    }

    #[Test]
    public function composite_resolver_rejects_empty_resolvers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CompositeKeyResolver([]);
    }

    #[Test]
    #[DataProvider('fromStringProvider')]
    public function composite_from_string_creates_correct_resolver(string $strategy, string $expectedType): void
    {
        $resolver = CompositeKeyResolver::fromString($strategy);
        $this->assertSame($expectedType, $resolver->type());
    }

    public static function fromStringProvider(): iterable
    {
        yield 'ip only'     => ['ip', 'ip'];
        yield 'user only'   => ['user', 'user'];
        yield 'route only'  => ['route', 'route'];
        yield 'ip+route'    => ['ip+route', 'ip+route'];
        yield 'user+route'  => ['user+route', 'user+route'];
    }

    #[Test]
    public function composite_from_string_rejects_unknown_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown key resolver type');
        CompositeKeyResolver::fromString('invalid');
    }

    // ── Helpers ───────────────────────────────────────────────

    private function createRequestWithIp(
        string $ip,
        string $path = '/',
        string $forwarded = '',
    ): ServerRequestInterface {
        $uri = $this->createMock(UriInterface::class);
        $uri->method('getPath')->willReturn($path);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => $ip]);
        $request->method('getUri')->willReturn($uri);
        $request->method('getAttribute')->willReturnCallback(
            fn(string $name, mixed $default = null) => $default,
        );

        if ($forwarded !== '') {
            $request->method('getHeaderLine')->willReturnCallback(
                fn(string $name) => match (strtolower($name)) {
                    'x-forwarded-for' => $forwarded,
                    default => '',
                },
            );
        } else {
            $request->method('getHeaderLine')->willReturn('');
        }

        return $request;
    }

    private function withAttribute(ServerRequestInterface $request, string $name, mixed $value): ServerRequestInterface
    {
        $mock = $this->createMock(ServerRequestInterface::class);
        $mock->method('getServerParams')->willReturn($request->getServerParams());
        $mock->method('getUri')->willReturn($request->getUri());
        $mock->method('getHeaderLine')->willReturn('');
        $mock->method('getAttribute')->willReturnCallback(
            fn(string $attrName, mixed $default = null) => $attrName === $name ? $value : $default,
        );

        return $mock;
    }
}
