<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Enum;

/**
 * What a breaker does with a call when its state store cannot be reached:
 * favour availability (run the call unprotected) or protection (reject it).
 *
 * Preconditions: a pure enum (Spec V4.3.3 §10); it only travels inside PHP
 * configuration objects and is never persisted.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none of its own; CircuitBreaker logs every call it admits
 * or rejects because of the store.
 *
 * Example: `new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailClosed)`
 *
 * References: ADR-001 (store failure policy, and why FailOpen is not a
 * security path); Spec V4.3.3 §8.3.
 *
 * @api
 */
enum StoreFailurePolicy
{
    /** Run the call unprotected and log a warning: availability first. */
    case FailOpen;

    /** Reject the call with CircuitOpenException 7102: protection first. */
    case FailClosed;
}
