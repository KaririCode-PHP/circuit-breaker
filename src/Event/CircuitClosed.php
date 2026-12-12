<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * The circuit accepts calls again: every trial succeeded, or an operator
 * reset it. Incidents opened by CircuitOpened resolve here.
 *
 * Preconditions: previous is HalfOpen (recovery) or Open/HalfOpen (reset());
 * occurredAt is Unix time in seconds from the breaker's PSR-20 clock.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; it is published once per transition, by the process
 * whose compare-and-set won.
 *
 * Example: `$pager->resolve('circuit-' . $event->circuit->value);`
 *
 * References: ADR-003; SPEC-001 §6.
 *
 * @api
 */
final readonly class CircuitClosed
{
    public function __construct(
        public CircuitName $circuit,
        public CircuitState $previous,
        public int $epoch,
        public float $occurredAt,
    ) {}
}
