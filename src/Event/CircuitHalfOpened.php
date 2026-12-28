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
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
 * use KaririCode\CircuitBreaker\Event\CircuitHalfOpened;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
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
 * $store = new InMemoryStateStore();
 * $name = CircuitName::of('payment-api');
 * // opened long ago, so the recovery timeout has passed
 * $store->compareAndSet($name, 0, CircuitSnapshot::open(epoch: 1, openedAt: 0.0));
 * $infrastructure = new CircuitInfrastructure(store: $store, events: $events);
 *
 * (new CircuitBreaker($name, new CircuitBreakerConfig(), $infrastructure))->acquirePermit();
 *
 * assert($events->seen[CircuitHalfOpened::class]->epoch === 2);
 * ```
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
