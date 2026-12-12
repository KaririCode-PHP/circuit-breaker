<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * recoveryTimeout elapsed and the first call after it became a trial; up to
 * halfOpenMaxAttempts trial calls now probe whether the dependency
 * recovered.
 *
 * Preconditions: occurredAt is Unix time in seconds from the breaker's
 * PSR-20 clock; epoch is the generation the trials belong to.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; it is published once per transition, by the process
 * whose compare-and-set won.
 *
 * Example: `$logger->info('Probing {circuit}.', ['circuit' => $event->circuit->value]);`
 *
 * References: ADR-002 (trial permits); ADR-003; SPEC-001 §6.
 *
 * @api
 */
final readonly class CircuitHalfOpened
{
    public function __construct(
        public CircuitName $circuit,
        public int $epoch,
        public float $occurredAt,
    ) {}
}
