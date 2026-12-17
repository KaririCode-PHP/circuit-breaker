<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core\Storage;

use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(InMemoryStateStore::class)]
#[CoversClass(VersionedSnapshot::class)]
final class InMemoryStateStoreTest extends TestCase
{
    #[Test]
    public function unknownCircuitLoadsTheInitialSnapshotAtVersionZero(): void
    {
        $loaded = (new InMemoryStateStore())->load(CircuitName::of('payment-api'));

        self::assertSame(0, $loaded->version);
        self::assertEquals(CircuitSnapshot::initial(), $loaded->snapshot);
    }

    #[Test]
    public function compareAndSetWritesTheNextVersion(): void
    {
        $store = new InMemoryStateStore();
        $name = CircuitName::of('payment-api');
        $open = CircuitSnapshot::open(epoch: 1, openedAt: 1_767_225_600.0);

        self::assertTrue($store->compareAndSet(name: $name, expectedVersion: 0, next: $open));

        $loaded = $store->load($name);
        self::assertSame(1, $loaded->version);
        self::assertSame($open, $loaded->snapshot);
    }

    #[Test]
    public function staleVersionIsRejectedWithoutWriting(): void
    {
        $store = new InMemoryStateStore();
        $name = CircuitName::of('payment-api');
        $store->compareAndSet(name: $name, expectedVersion: 0, next: CircuitSnapshot::open(epoch: 1, openedAt: 1_767_225_600.0));

        self::assertFalse($store->compareAndSet(name: $name, expectedVersion: 0, next: CircuitSnapshot::closed(epoch: 2, changedAt: 1_767_225_630.0, consecutiveFailures: 0)));
        self::assertSame(1, $store->load($name)->version);
        self::assertSame(1, $store->load($name)->snapshot->epoch);
    }

    #[Test]
    public function circuitsAreIsolated(): void
    {
        $store = new InMemoryStateStore();
        $store->compareAndSet(name: CircuitName::of('payment-api'), expectedVersion: 0, next: CircuitSnapshot::open(epoch: 1, openedAt: 1_767_225_600.0));

        self::assertSame(0, $store->load(CircuitName::of('geo-lookup'))->version);
    }
}
