<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\ValueObject;

/**
 * A snapshot together with the store version it was read at: the token a
 * compare-and-set must present to write the next snapshot.
 *
 * Preconditions: version 0 means the circuit was never written or its
 * entry expired; written versions start at 1 and grow by one per write.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `new VersionedSnapshot(CircuitSnapshot::initial(), 0)`
 *
 * References: ADR-001; Herlihy, "Wait-free synchronization", ACM TOPLAS
 * 13(1), 1991.
 *
 * @api
 */
final readonly class VersionedSnapshot
{
    public function __construct(
        public CircuitSnapshot $snapshot,
        public int $version,
    ) {}
}
