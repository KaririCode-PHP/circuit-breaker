<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Event;

use KaririCode\CircuitBreaker\ValueObject\CircuitName;

/**
 * An admitted call threw; failure rates per dependency and per error class
 * are measured from these.
 *
 * Preconditions: carries the error class only, never its message, which
 * may hold personal data (errata E-047) and would give metric labels
 * unbounded cardinality. isIgnored is true for classes listed in
 * ignoredExceptions and, by default, for a fault the caller can act on
 * (ADR-007): neither counts toward opening the circuit.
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
 * use KaririCode\CircuitBreaker\Event\CallFailed;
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
 * try {
 *     $breaker->execute(fn () => throw new RuntimeException('gateway timeout'));
 * } catch (RuntimeException) {
 * }
 *
 * $event = $events->seen[CallFailed::class];
 * assert($event->errorClass === RuntimeException::class && !$event->isIgnored);
 * ```
 *
 * References: ADR-003; ADR-007; SPEC-001 §6; Spec V4.3.3 errata E-047.
 *
 * @api
 */
final readonly class CallFailed
{
    /** @param class-string<\Throwable> $errorClass */
    public function __construct(
        public CircuitName $circuit,
        public string $errorClass,
        public bool $isIgnored,
        public float $durationSeconds,
        public float $occurredAt,
    ) {}
}
