<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * The circuit tripped: calls to the dependency are rejected until
 * recoveryTimeout elapses. Alerting and dashboards start here.
 *
 * Preconditions: previous is Closed (failure threshold reached) or HalfOpen
 * (a trial failed or the trial window lapsed); occurredAt is Unix time in
 * seconds from the breaker's PSR-20 clock.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; it is published once per transition, by the process
 * whose compare-and-set won.
 *
 * Example: `$opened->inc(['circuit' => $event->circuit->value, 'from' => $event->previous->value]);`
 *
 * References: ADR-003 (events); SPEC-001 §6; PSR-14.
 *
 * @api
 */
final readonly class CircuitOpened
{
    public function __construct(
        public CircuitName $circuit,
        public CircuitState $previous,
        public int $epoch,
        public float $occurredAt,
    ) {}
}
