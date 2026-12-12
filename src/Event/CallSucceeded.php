<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * An admitted call returned normally; the latency of the protected
 * dependency is measured from these.
 *
 * Preconditions: durationSeconds runs from permit to outcome, so rejected
 * calls never dilute latency percentiles; both times come from the
 * breaker's PSR-20 clock.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `$latency->observe($event->durationSeconds, ['circuit' => $event->circuit->value]);`
 *
 * References: ADR-003; SPEC-001 §6.
 *
 * @api
 */
final readonly class CallSucceeded
{
    public function __construct(
        public CircuitName $circuit,
        public float $durationSeconds,
        public float $occurredAt,
    ) {}
}
