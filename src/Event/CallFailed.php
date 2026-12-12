<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * An admitted call threw; failure rates per dependency and per error class
 * are measured from these.
 *
 * Preconditions: carries the error class only, never its message, which
 * may hold personal data (errata E-047) and would give metric labels
 * unbounded cardinality. isIgnored is true for classes listed in
 * ignoredExceptions and, by default, for a fault the caller can act on
 * (ADR-007): neither counts toward opening the circuit.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `$failures->inc(['circuit' => $event->circuit->value, 'error' => $event->errorClass]);`
 *
 * References: ADR-003; ADR-007; SPEC-001 §6; Spec V4.3.3 errata E-047.
 *
 * @api
 */
final readonly class CallFailed
{
    /** @param class-string<\Throwable> $errorClass */
    public function __construct(
        public CircuitName $circuit,
        public string $errorClass,
        public bool $isIgnored,
        public float $durationSeconds,
        public float $occurredAt,
    ) {}
}
