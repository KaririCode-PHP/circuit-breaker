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
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\Event\CircuitOpened;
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
 *
 * $event = $events->seen[CircuitOpened::class];
 * assert($event->previous === CircuitState::Closed && $event->circuit->value === 'payment-api');
 * ```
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
