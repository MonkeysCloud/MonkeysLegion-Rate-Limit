<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Storage;

use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Exceptions\StorageException;
use MonkeysLegion\RateLimit\Support\BucketState;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Redis-backed storage with atomic Lua scripts for both
 * token bucket and sliding window algorithms.
 *
 * All operations are single-round-trip atomic: EVALSHA with
 * automatic EVAL fallback on NOSCRIPT errors. Script SHA1
 * hashes are cached for the lifetime of the instance.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class RedisStorage implements StorageInterface
{
    // ── Lua Scripts ───────────────────────────────────────────

    /**
     * Token bucket: refill based on elapsed time, then try to consume.
     *
     * KEYS[1] = bucket key
     * ARGV[1] = capacity
     * ARGV[2] = refill rate (tokens/sec, float as string)
     * ARGV[3] = current timestamp (microseconds as string)
     * ARGV[4] = cost
     *
     * Returns: {allowed(0|1), remaining, reset_at_microseconds}
     */
    private const string LUA_TOKEN_BUCKET = <<<'LUA'
        local key = KEYS[1]
        local capacity = tonumber(ARGV[1])
        local refill_rate = tonumber(ARGV[2])
        local now = tonumber(ARGV[3])
        local cost = tonumber(ARGV[4])

        local data = redis.call('HMGET', key, 'tokens', 'last_refill')
        local tokens = tonumber(data[1])
        local last_refill = tonumber(data[2])

        if tokens == nil then
            tokens = capacity
            last_refill = now
        end

        local elapsed = math.max(0, now - last_refill) / 1000000
        tokens = math.min(capacity, tokens + elapsed * refill_rate)

        local allowed = 0
        if tokens >= cost then
            tokens = tokens - cost
            allowed = 1
        end

        redis.call('HMSET', key, 'tokens', string.format('%.6f', tokens), 'last_refill', now)

        local ttl = math.ceil(capacity / math.max(refill_rate, 0.001)) + 10
        redis.call('EXPIRE', key, ttl)

        local time_to_full = 0
        if tokens < capacity then
            time_to_full = math.ceil((capacity - tokens) / math.max(refill_rate, 0.001))
        end
        local reset_at = now + time_to_full * 1000000

        return {allowed, math.floor(tokens), reset_at}
        LUA;

    /**
     * Sliding window: remove expired entries, count, optionally add.
     *
     * KEYS[1] = window key
     * ARGV[1] = window size in microseconds
     * ARGV[2] = max requests
     * ARGV[3] = current timestamp in microseconds
     * ARGV[4] = unique request ID
     *
     * Returns: {allowed(0|1), remaining, retry_after_seconds}
     */
    private const string LUA_SLIDING_WINDOW = <<<'LUA'
        local key = KEYS[1]
        local window_us = tonumber(ARGV[1])
        local max_requests = tonumber(ARGV[2])
        local now = tonumber(ARGV[3])
        local unique_id = ARGV[4]

        redis.call('ZREMRANGEBYSCORE', key, '-inf', now - window_us)

        local count = redis.call('ZCARD', key)

        if count < max_requests then
            redis.call('ZADD', key, now, unique_id)
            redis.call('PEXPIRE', key, math.ceil(window_us / 1000))
            return {1, max_requests - count - 1, 0}
        end

        local oldest = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
        local retry_after = 0
        if #oldest >= 2 then
            retry_after = math.ceil((tonumber(oldest[2]) + window_us - now) / 1000000)
            if retry_after < 0 then retry_after = 0 end
        end

        return {0, 0, retry_after}
        LUA;

    // ── State ─────────────────────────────────────────────────

    /** @var array<string, string> Cached SHA1 hashes for EVALSHA. */
    private array $scriptSha = [];

    public function __construct(
        private readonly \Redis $redis,
        private readonly string $prefix = 'ml_rl:',
    ) {}

    // ── StorageInterface ──────────────────────────────────────

    public function consumeToken(
        string $key,
        int $capacity,
        float $refillRate,
        int $cost = 1,
    ): BucketState {
        $nowUs = $this->microtimeInt();

        /** @var array{int, int, int} $result */
        $result = $this->evalScript(
            'token_bucket',
            self::LUA_TOKEN_BUCKET,
            [$this->prefixKey($key)],
            [(string) $capacity, sprintf('%.6f', $refillRate), (string) $nowUs, (string) $cost],
        );

        $allowed   = (bool) $result[0];
        $remaining = (int) $result[1];
        $resetAtUs = (int) $result[2];

        $retryAfter = 0;
        if (!$allowed && $refillRate > 0) {
            $retryAfter = (int) ceil($cost / $refillRate);
        }

        return new BucketState(
            allowed: $allowed,
            remaining: $remaining,
            limit: $capacity,
            retryAfter: $retryAfter,
            resetAt: $resetAtUs / 1_000_000,
        );
    }

    public function recordHit(
        string $key,
        int $windowSeconds,
        int $maxRequests,
    ): BucketState {
        $nowUs      = $this->microtimeInt();
        $windowUs   = $windowSeconds * 1_000_000;
        $uniqueId   = $nowUs . ':' . bin2hex(random_bytes(4));

        /** @var array{int, int, int} $result */
        $result = $this->evalScript(
            'sliding_window',
            self::LUA_SLIDING_WINDOW,
            [$this->prefixKey($key)],
            [(string) $windowUs, (string) $maxRequests, (string) $nowUs, $uniqueId],
        );

        $allowed    = (bool) $result[0];
        $remaining  = (int) $result[1];
        $retryAfter = (int) $result[2];

        return new BucketState(
            allowed: $allowed,
            remaining: $remaining,
            limit: $maxRequests,
            retryAfter: $retryAfter,
            resetAt: ($nowUs + $windowUs) / 1_000_000,
        );
    }

    public function clear(string $key): void
    {
        $this->redis->del($this->prefixKey($key));
    }

    public function getCurrentCount(string $key, int $windowSeconds = 0): int
    {
        $prefixed = $this->prefixKey($key);

        // Sliding window — count sorted set members in the current window
        if ($windowSeconds > 0) {
            $nowUs    = $this->microtimeInt();
            $minScore = $nowUs - ($windowSeconds * 1_000_000);
            return (int) $this->redis->zCount($prefixed, (string) $minScore, '+inf');
        }

        // Token bucket — read the tokens field from the hash
        $tokens = $this->redis->hGet($prefixed, 'tokens');

        if ($tokens === false) {
            return 0;
        }

        return (int) floor((float) $tokens);
    }

    // ── Internals ─────────────────────────────────────────────

    /**
     * Execute a Lua script with EVALSHA → EVAL fallback.
     *
     * @param string        $name Script identifier for SHA caching.
     * @param string        $lua  The Lua source code.
     * @param list<string>  $keys Redis keys.
     * @param list<string>  $args Script arguments.
     *
     * @return mixed Redis script return value.
     *
     * @throws StorageException On Redis errors.
     */
    private function evalScript(string $name, string $lua, array $keys, array $args): mixed
    {
        try {
            // Try EVALSHA first (cached SHA1)
            if (isset($this->scriptSha[$name])) {
                $result = $this->redis->evalSha(
                    $this->scriptSha[$name],
                    [...$keys, ...$args],
                    count($keys),
                );

                if ($result !== false) {
                    return $result;
                }

                // SHA no longer cached on server — fall through to EVAL
                unset($this->scriptSha[$name]);
            }

            // Load and cache the SHA
            $sha = $this->redis->script('load', $lua);

            if (is_string($sha)) {
                $this->scriptSha[$name] = $sha;
            }

            // Execute via EVAL (guaranteed to work even if SCRIPT LOAD failed)
            $result = $this->redis->eval(
                $lua,
                [...$keys, ...$args],
                count($keys),
            );

            if ($result === false) {
                $error = $this->redis->getLastError();
                $this->redis->clearLastError();
                throw new StorageException(
                    "Lua script '{$name}' failed: {$error}",
                    backend: 'redis',
                );
            }

            return $result;
        } catch (StorageException $e) {
            throw $e;
        } catch (\RedisException $e) {
            throw new StorageException(
                "Redis connection error: {$e->getMessage()}",
                backend: 'redis',
                previous: $e,
            );
        }
    }

    private function prefixKey(string $key): string
    {
        return $this->prefix . $key;
    }

    /**
     * Current time in microseconds as an integer.
     */
    private function microtimeInt(): int
    {
        return (int) (microtime(true) * 1_000_000);
    }

    // ── Accessors ─────────────────────────────────────────────

    /**
     * Get the underlying Redis connection.
     */
    public function getRedis(): \Redis
    {
        return $this->redis;
    }

    /**
     * Get the key prefix.
     */
    public string $keyPrefix {
        get => $this->prefix;
    }
}
