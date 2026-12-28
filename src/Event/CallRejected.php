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
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\Event\CallRejected;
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
 * $breaker->tryAcquirePermit();   // the circuit is open now
 *
 * $event = $events->seen[CallRejected::class];
 * assert($event->state === CircuitState::Open && $event->retryAfterSeconds > 0);
 * ```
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
