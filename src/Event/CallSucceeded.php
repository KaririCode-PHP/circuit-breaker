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
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Event\CallSucceeded;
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
 *     new CircuitBreakerConfig(),
 *     new CircuitInfrastructure(events: $events),
 * );
 * $breaker->execute(fn (): string => 'receipt-17');
 *
 * $event = $events->seen[CallSucceeded::class];
 * assert($event->circuit->value === 'payment-api' && $event->durationSeconds >= 0.0);
 * ```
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
