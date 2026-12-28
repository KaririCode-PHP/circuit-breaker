<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Contract;

use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;

/**
 * Persistence of circuit state, reduced to one primitive: versioned
 * compare-and-set. Breakers decide; stores only keep the result.
 *
 * Preconditions: compareAndSet() writes $next at $expectedVersion + 1 only
 * while the stored version still equals $expectedVersion; false means
 * another process moved the circuit first, and the caller reloads. Stores
 * never interpret snapshots, so the transition rules live in one place
 * (CircuitStateMachine).
 *
 * The parameter names are part of the contract: the breaker calls
 * compareAndSet() with named arguments, so an implementation keeps the
 * names, or PHP fails the call with "Unknown named parameter".
 *
 * Thread-safety: compareAndSet() must be atomic among every process that
 * shares the store (one Lua script in Redis; trivially true inside one PHP
 * process).
 *
 * Side effects: load() reads; compareAndSet() writes one entry when it
 * returns true and nothing otherwise.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 *
 * $store = new InMemoryStateStore();
 * $name = CircuitName::of('payment-api');
 * $current = $store->load($name);
 * $next = CircuitSnapshot::open(epoch: 1, openedAt: 1767225600.0);
 *
 * assert($store->compareAndSet($name, $current->version, $next));
 * assert(!$store->compareAndSet($name, $current->version, $next));   // stale version: load again
 * ```
 *
 * References: ADR-001; Herlihy, "Wait-free synchronization", ACM TOPLAS
 * 13(1), 1991.
 *
 * @api
 */
interface StateStore
{
    /**
     * Current snapshot and its version; CircuitSnapshot::initial() at
     * version 0 when the circuit was never written or its entry expired.
     *
     * @throws StateStoreException 7120 unreachable, 7121 corrupted entry, 7123 unexpected reply
     */
    public function load(CircuitName $name): VersionedSnapshot;

    /** @throws StateStoreException 7120 unreachable, 7123 unexpected reply */
    public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool;
}
