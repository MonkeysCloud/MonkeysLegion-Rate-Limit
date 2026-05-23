# Changelog

All notable changes to `monkeyslegion-rate-limit` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0] - 2026-05-22

### Added
- Token bucket algorithm with Redis Lua atomic operations
- Sliding window algorithm with Redis sorted sets
- `#[RateLimit]` PHP 8.4 attribute (repeatable, class + method targets)
- `RedisStorage` backend with `EVALSHA` + `EVAL` fallback
- `InMemoryStorage` backend for development and testing
- Per-IP, per-user, per-route, and composite key resolvers
- `CompositeKeyResolver` for multi-dimensional rate limiting
- `RateLimitMiddleware` — PSR-15 middleware with RFC-compliant headers
- `RateLimiterManager` — factory + named limiter registry
- `RateLimiter` — static facade for programmatic access
- Telemetry integration (optional `MetricsInterface` injection)
- IP privacy hashing support (GDPR compliance)
- Trusted proxy support for `X-Forwarded-For` / `X-Real-IP`
- Backwards compatibility bridge with router's `#[Throttle]` attribute
