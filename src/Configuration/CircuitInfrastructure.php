<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Configuration;

use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\Core\SystemClock;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Collaborators shared by the breakers of an application: where circuit
 * state lives, what time it is, and where telemetry goes.
 *
 * Preconditions: the default InMemoryStateStore keeps state per process,
 * which suits CLI tools, tests and one long-running worker; under PHP-FPM
 * every request starts empty and the circuit never opens, so use
 * RedisStateStore there. events is optional; logger defaults to a
 * NullLogger.
 *
 * Thread-safety: immutable; the concurrency guarantees are those of the
 * StateStore it holds.
 *
 * Side effects: none of its own.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $store = new InMemoryStateStore();
 * $infrastructure = new CircuitInfrastructure(store: $store);   // RedisStateStore in production
 *
 * $config = new CircuitBreakerConfig(failureThreshold: 1);
 * $first = new CircuitBreaker(CircuitName::of('payment-api'), $config, $infrastructure);
 * $second = new CircuitBreaker(CircuitName::of('payment-api'), $config, $infrastructure);
 *
 * try {
 *     $first->execute(fn () => throw new RuntimeException('timeout'));
 * } catch (RuntimeException) {
 * }
 * assert($second->isOpen());   // the state is shared through the store
 * ```
 *
 * References: PSR-20 (Clock), PSR-14 (Event Dispatcher), PSR-3 (Logger
 * Interface); ADR-001.
 *
 * @api
 */
final readonly class CircuitInfrastructure
{
    public function __construct(
        public StateStore $store = new InMemoryStateStore(),
        public ClockInterface $clock = new SystemClock(),
        public ?EventDispatcherInterface $events = null,
        public LoggerInterface $logger = new NullLogger(),
    ) {}
}
