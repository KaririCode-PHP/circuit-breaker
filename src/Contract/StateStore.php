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
 * Thread-safety: compareAndSet() must be atomic among every process that
 * shares the store (one Lua script in Redis; trivially true inside one PHP
 * process).
 *
 * Side effects: load() reads; compareAndSet() writes one entry when it
 * returns true and nothing otherwise.
 *
 * Example:
 *
 *     $current = $store->load($name);
 *     $written = $store->compareAndSet(name: $name, expectedVersion: $current->version, next: $next);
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
