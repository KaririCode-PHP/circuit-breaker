<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * A call was short-circuited without running: the count of these is the
 * load the breaker kept away from the failing dependency.
 *
 * Preconditions: state is Open or HalfOpen (trials exhausted), or null when
 * the store was unreachable and the FailClosed policy rejected the call;
 * retryAfterSeconds is null then too, and whole seconds (≥ 1) otherwise.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; published by the process that rejected the call,
 * for acquirePermit() and tryAcquirePermit() alike.
 *
 * Example: `$rejected->inc(['circuit' => $event->circuit->value, 'state' => $event->state?->value ?? 'unknown']);`
 *
 * References: ADR-003; SPEC-001 §6.
 *
 * @api
 */
final readonly class CallRejected
{
    public function __construct(
        public CircuitName $circuit,
        public ?CircuitState $state,
        public ?int $retryAfterSeconds,
        public float $occurredAt,
    ) {}
}
