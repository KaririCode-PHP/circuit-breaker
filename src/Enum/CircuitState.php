<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Enum;

/**
 * Operating mode of a circuit: whether calls to the protected dependency
 * flow, are short-circuited, or probe whether it has recovered.
 *
 * Preconditions: the backing values are an external contract (Spec V4.3.3
 * §10): state stores persist them, and events, logs and metric labels carry
 * them. Changing a value is a breaking storage change; renaming a case is
 * not.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $breaker = new CircuitBreaker(CircuitName::of('payment-api'), new CircuitBreakerConfig());
 *
 * assert($breaker->snapshot()->state === CircuitState::Closed);
 * assert(CircuitState::from('half_open') === CircuitState::HalfOpen);
 * ```
 *
 * References: SPEC-001 §3; ADR-002.
 *
 * @api
 */
enum CircuitState: string
{
    /** Calls flow through; consecutive failures are counted. */
    case Closed = 'closed';

    /** Calls are rejected until the recovery timeout elapses. */
    case Open = 'open';

    /** A bounded number of trial calls probe whether the dependency recovered. */
    case HalfOpen = 'half_open';
}
