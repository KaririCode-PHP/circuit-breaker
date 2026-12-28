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
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\Event\CircuitClosed;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $events = new class implements EventDispatcherInterface {
 *     public array $seen = [];
 *
 *     public function dispatch(object $event): object
 *     {
 *         return $this->seen[$event::class] = $event;
 *     }
 * };
 * $breaker = new CircuitBreaker(
 *     CircuitName::of('payment-api'),
 *     new CircuitBreakerConfig(failureThreshold: 1),
 *     new CircuitInfrastructure(events: $events),
 * );
 * try {
 *     $breaker->execute(fn () => throw new RuntimeException('gateway timeout'));
 * } catch (RuntimeException) {
 * }
 * $breaker->reset();   // an operator closes it
 *
 * $event = $events->seen[CircuitClosed::class];
 * assert($event->previous === CircuitState::Open);
 * ```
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
