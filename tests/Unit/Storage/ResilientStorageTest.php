<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Tests\Unit\Storage;

use MonkeysLegion\RateLimit\Contracts\StorageInterface;
use MonkeysLegion\RateLimit\Exceptions\StorageException;
use MonkeysLegion\RateLimit\Storage\InMemoryStorage;
use MonkeysLegion\RateLimit\Storage\ResilientStorage;
use MonkeysLegion\RateLimit\Support\BucketState;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;

#[CoversClass(ResilientStorage::class)]
final class ResilientStorageTest extends TestCase
{
    // ── Fail-Open Behavior ────────────────────────────────────

    #[Test]
    public function fail_open_allows_request_when_primary_throws(): void
    {
        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(primary: $primary, failOpen: true);

        $state = $storage->consumeToken('key', 10, 1.0);

        $this->assertTrue($state->allowed);
        $this->assertSame(10, $state->remaining);
    }

    #[Test]
    public function fail_open_allows_sliding_window_when_primary_throws(): void
    {
        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(primary: $primary, failOpen: true);

        $state = $storage->recordHit('key', 60, 10);

        $this->assertTrue($state->allowed);
        $this->assertSame(10, $state->remaining);
    }

    // ── Fail-Closed Behavior ──────────────────────────────────

    #[Test]
    public function fail_closed_denies_request_when_primary_throws(): void
    {
        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(primary: $primary, failOpen: false);

        $state = $storage->consumeToken('key', 10, 1.0);

        $this->assertFalse($state->allowed);
        $this->assertSame(0, $state->remaining);
        $this->assertGreaterThan(0, $state->retryAfter);
    }

    // ── Fallback Storage ──────────────────────────────────────

    #[Test]
    public function uses_fallback_when_primary_fails(): void
    {
        $primary  = $this->createFailingStorage();
        $fallback = new InMemoryStorage();
        $storage  = new ResilientStorage(primary: $primary, fallback: $fallback);

        $state = $storage->consumeToken('key', 10, 1.0);

        $this->assertTrue($state->allowed);
        // Fallback should track state
        $this->assertGreaterThanOrEqual(8, $state->remaining);
    }

    #[Test]
    public function fallback_tracks_state_independently(): void
    {
        $primary  = $this->createFailingStorage();
        $fallback = new InMemoryStorage();
        $storage  = new ResilientStorage(primary: $primary, fallback: $fallback);

        // Exhaust tokens in fallback
        for ($i = 0; $i < 3; $i++) {
            $storage->consumeToken('key', 3, 0.001);
        }

        $state = $storage->consumeToken('key', 3, 0.001);
        $this->assertFalse($state->allowed);
    }

    #[Test]
    public function fallback_sliding_window_works(): void
    {
        $primary  = $this->createFailingStorage();
        $fallback = new InMemoryStorage();
        $storage  = new ResilientStorage(primary: $primary, fallback: $fallback);

        $s1 = $storage->recordHit('key', 60, 5);
        $s2 = $storage->recordHit('key', 60, 5);

        $this->assertSame(4, $s1->remaining);
        $this->assertSame(3, $s2->remaining);
    }

    // ── Circuit Breaker ───────────────────────────────────────

    #[Test]
    public function circuit_breaker_opens_after_threshold(): void
    {
        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(
            primary: $primary,
            failOpen: true,
            circuitThreshold: 3,
            circuitRecoverySeconds: 60,
        );

        // Trip the circuit breaker
        $storage->consumeToken('k1', 5, 1.0);
        $storage->consumeToken('k2', 5, 1.0);
        $storage->consumeToken('k3', 5, 1.0);

        $this->assertTrue($storage->isCircuitOpen);
        $this->assertFalse($storage->isUsingPrimary);
        $this->assertSame(3, $storage->consecutiveFailures);
    }

    #[Test]
    public function circuit_breaker_skips_primary_when_open(): void
    {
        $callCount = 0;
        $primary = $this->createCountingFailingStorage($callCount);

        $storage = new ResilientStorage(
            primary: $primary,
            failOpen: true,
            circuitThreshold: 2,
            circuitRecoverySeconds: 60,
        );

        // 2 failures to open circuit
        $storage->consumeToken('k1', 5, 1.0);
        $storage->consumeToken('k2', 5, 1.0);
        $this->assertSame(2, $callCount);

        // Next calls should NOT hit primary (circuit is open)
        $storage->consumeToken('k3', 5, 1.0);
        $storage->consumeToken('k4', 5, 1.0);
        $this->assertSame(2, $callCount); // Still 2, primary not called
    }

    // ── Primary Success ───────────────────────────────────────

    #[Test]
    public function delegates_to_primary_when_healthy(): void
    {
        $primary = new InMemoryStorage();
        $storage = new ResilientStorage(primary: $primary, failOpen: true);

        $state = $storage->consumeToken('key', 10, 1.0);

        $this->assertTrue($state->allowed);
        $this->assertFalse($storage->isCircuitOpen);
        $this->assertSame(0, $storage->consecutiveFailures);
    }

    #[Test]
    public function resets_failure_count_on_success(): void
    {
        $callCount = 0;
        $failUntil = 2;

        // Fail for first 2 calls, then succeed
        $primary = $this->createMock(StorageInterface::class);
        $primary->method('consumeToken')
            ->willReturnCallback(function () use (&$callCount, $failUntil): BucketState {
                $callCount++;
                if ($callCount <= $failUntil) {
                    throw new StorageException('Connection failed', 'redis');
                }
                return new BucketState(true, 9, 10, 0, microtime(true) + 60);
            });

        $storage = new ResilientStorage(
            primary: $primary,
            failOpen: true,
            circuitThreshold: 5, // High threshold so circuit doesn't open
        );

        // 2 failures
        $storage->consumeToken('k1', 10, 1.0);
        $storage->consumeToken('k2', 10, 1.0);
        $this->assertSame(2, $storage->consecutiveFailures);

        // Success resets counter
        $storage->consumeToken('k3', 10, 1.0);
        $this->assertSame(0, $storage->consecutiveFailures);
    }

    // ── Logging ───────────────────────────────────────────────

    #[Test]
    public function logs_warning_on_primary_failure(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())
            ->method('warning')
            ->with(
                $this->stringContains('primary storage failure'),
                $this->isType('array'),
            );

        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(primary: $primary, logger: $logger);

        $storage->consumeToken('key', 5, 1.0);
    }

    #[Test]
    public function logs_error_when_circuit_opens(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('circuit breaker OPENED'),
                $this->isType('array'),
            );

        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(
            primary: $primary,
            logger: $logger,
            circuitThreshold: 2,
        );

        $storage->consumeToken('k1', 5, 1.0);
        $storage->consumeToken('k2', 5, 1.0); // Opens circuit
    }

    // ── Clear & GetCurrentCount ───────────────────────────────

    #[Test]
    public function clear_does_not_throw_when_primary_fails(): void
    {
        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(primary: $primary, failOpen: true);

        // Should not throw
        $storage->clear('key');
        $this->assertTrue(true); // No exception = pass
    }

    #[Test]
    public function get_current_count_returns_zero_when_primary_fails_without_fallback(): void
    {
        $primary = $this->createFailingStorage();
        $storage = new ResilientStorage(primary: $primary, failOpen: true);

        $count = $storage->getCurrentCount('key', 60);
        $this->assertSame(0, $count);
    }

    // ── Helpers ───────────────────────────────────────────────

    private function createFailingStorage(): StorageInterface
    {
        $mock = $this->createMock(StorageInterface::class);
        $mock->method('consumeToken')->willThrowException(
            new StorageException('Connection refused', 'redis'),
        );
        $mock->method('recordHit')->willThrowException(
            new StorageException('Connection refused', 'redis'),
        );
        $mock->method('getCurrentCount')->willThrowException(
            new StorageException('Connection refused', 'redis'),
        );
        $mock->method('clear')->willThrowException(
            new StorageException('Connection refused', 'redis'),
        );
        return $mock;
    }

    private function createCountingFailingStorage(int &$count): StorageInterface
    {
        $mock = $this->createMock(StorageInterface::class);
        $mock->method('consumeToken')->willReturnCallback(
            function () use (&$count): never {
                $count++;
                throw new StorageException('Connection refused', 'redis');
            },
        );
        return $mock;
    }
}
