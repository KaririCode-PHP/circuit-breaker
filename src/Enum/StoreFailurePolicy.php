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
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Contract\StateStore;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Enum\StoreFailurePolicy;
 * use KaririCode\CircuitBreaker\Exception\StateStoreException;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 * use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;
 *
 * $down = new class implements StateStore {
 *     public function load(CircuitName $name): VersionedSnapshot
 *     {
 *         throw StateStoreException::unavailable($name->value, 'load');
 *     }
 *
 *     public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
 *     {
 *         return false;
 *     }
 * };
 * $breaker = new CircuitBreaker(
 *     CircuitName::of('payment-api'),
 *     new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailClosed),
 *     new CircuitInfrastructure(store: $down),
 * );
 * assert($breaker->tryAcquirePermit() === null);   // FailOpen would let the call run
 * ```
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
