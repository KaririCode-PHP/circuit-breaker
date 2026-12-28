<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core\Storage;

use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;
use Override;

/**
 * Circuit state kept in the memory of this PHP process: the reference store
 * for CLI tools, tests and one long-running worker (Swoole, RoadRunner).
 *
 * Preconditions: not shared between processes. Under PHP-FPM every request
 * starts empty, so a circuit never accumulates failures there; use
 * RedisStateStore.
 *
 * Thread-safety: compareAndSet() has no suspension point, so it stays atomic
 * even when fibers interleave in the process.
 *
 * Side effects: compareAndSet() writes this object's memory when it returns
 * true.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 *
 * $store = new InMemoryStateStore();
 * $name = CircuitName::of('payment-api');
 * assert($store->load($name)->version === 0);   // a circuit never seen starts closed
 *
 * $store->compareAndSet($name, 0, CircuitSnapshot::open(epoch: 1, openedAt: 1767225600.0));
 * assert($store->load($name)->snapshot->state === CircuitState::Open);
 * ```
 *
 * References: ADR-001; SPEC-001 §4.
 *
 * @api
 */
final class InMemoryStateStore implements StateStore
{
    /** @var array<string, VersionedSnapshot> */
    private array $entries = [];

    #[Override]
    public function load(CircuitName $name): VersionedSnapshot
    {
        return $this->entries[$name->value] ?? new VersionedSnapshot(CircuitSnapshot::initial(), 0);
    }

    #[Override]
    public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
    {
        $currentVersion = $this->entries[$name->value]->version ?? 0;

        if ($currentVersion !== $expectedVersion) {
            return false;
        }

        $this->entries[$name->value] = new VersionedSnapshot($next, $currentVersion + 1);

        return true;
    }
}
