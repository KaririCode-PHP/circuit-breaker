<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Support;

use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;
use RuntimeException;

/**
 * StateStore that fails with 7120 while down and delegates to an
 * in-memory store while up; starts down unless told otherwise.
 *
 * Example: `$store = new UnavailableStateStore(isDown: false); $store->takeDown();`
 */
final class UnavailableStateStore implements StateStore
{
    public private(set) int $refusedCalls = 0;

    public function __construct(
        private bool $isDown = true,
        private readonly StateStore $inner = new InMemoryStateStore(),
    ) {}

    public function takeDown(): void
    {
        $this->isDown = true;
    }

    public function bringUp(): void
    {
        $this->isDown = false;
    }

    public function load(CircuitName $name): VersionedSnapshot
    {
        $this->guard($name, 'load');

        return $this->inner->load($name);
    }

    public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
    {
        $this->guard($name, 'compare-and-set');

        return $this->inner->compareAndSet(name: $name, expectedVersion: $expectedVersion, next: $next);
    }

    private function guard(CircuitName $name, string $operation): void
    {
        if ($this->isDown) {
            ++$this->refusedCalls;

            throw StateStoreException::unavailable($name->value, $operation, new RuntimeException('Connection refused'));
        }
    }
}
