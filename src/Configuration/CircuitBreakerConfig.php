<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Configuration;

use KaririCode\CircuitBreaker\Enum\StoreFailurePolicy;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\Exception\Category;
use Throwable;

/**
 * Trip and recovery rules of one circuit: how many consecutive failures
 * open it, how long it stays open, how many trial calls probe recovery,
 * which errors never count, and what to do while the state store is down.
 * By default a fault the caller can act on never counts: its category, as
 * kariricode/exception reads it, says that the dependency answered
 * (Validation, Protocol, NotFound, Unauthenticated, PermissionDenied,
 * Conflict, ResourceExhausted; ADR-007).
 *
 * Preconditions: failureThreshold ≥ 1; recoveryTimeout in (0, 86400]
 * seconds and not NaN; halfOpenMaxAttempts in [1, 1000]; ignoredExceptions
 * holds names of Throwable classes. recoveryTimeout must exceed the
 * protected operation's own timeout, because it also bounds the half-open
 * trial window.
 *
 * Thread-safety: immutable; one instance can configure any number of
 * breakers.
 *
 * Side effects: none; an invalid value throws ConfigurationException
 * (7111–7114) at construction.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 *
 * $config = new CircuitBreakerConfig(
 *     failureThreshold: 3,
 *     ignoredExceptions: [DomainException::class],
 * );
 *
 * assert($config->isIgnored(new DomainException('card declined')));   // the dependency answered
 * assert(!$config->isIgnored(new RuntimeException('gateway timeout')));
 * ```
 *
 * References: ADR-002 (trigger and trial permits); ADR-007 (client faults
 * do not count); Resilience4j, "CircuitBreaker"
 * (permittedNumberOfCallsInHalfOpenState, ignoreExceptions); KaririCode
 * Specification ADR-001 (decision 4).
 *
 * @api
 */
final readonly class CircuitBreakerConfig
{
    private const float MAX_RECOVERY_TIMEOUT = 86_400.0;

    private const int MAX_HALF_OPEN_ATTEMPTS = 1_000;

    /**
     * @param int          $failureThreshold    consecutive failures that open the circuit
     * @param float        $recoveryTimeout     seconds Open lasts; also the half-open window
     * @param int          $halfOpenMaxAttempts trial calls while half-open; all must succeed
     * @param list<string> $ignoredExceptions   Throwable classes counted neither as failure nor success
     * @param bool         $ignoreClientFaults  a fault the caller can act on counts neither as failure nor success
     */
    public function __construct(
        public int $failureThreshold = 5,
        public float $recoveryTimeout = 30.0,
        public int $halfOpenMaxAttempts = 1,
        public array $ignoredExceptions = [],
        public StoreFailurePolicy $storeFailurePolicy = StoreFailurePolicy::FailOpen,
        public bool $ignoreClientFaults = true,
    ) {
        if ($failureThreshold < 1) {
            throw ConfigurationException::invalidFailureThreshold();
        }

        if (is_nan($recoveryTimeout) || $recoveryTimeout <= 0.0 || $recoveryTimeout > self::MAX_RECOVERY_TIMEOUT) {
            throw ConfigurationException::invalidRecoveryTimeout();
        }

        if ($halfOpenMaxAttempts < 1 || $halfOpenMaxAttempts > self::MAX_HALF_OPEN_ATTEMPTS) {
            throw ConfigurationException::invalidHalfOpenMaxAttempts();
        }

        foreach ($ignoredExceptions as $position => $class) {
            if (!self::isThrowableClass($class)) {
                throw ConfigurationException::invalidIgnoredException($position);
            }
        }
    }

    /** Listed in ignoredExceptions, or a client fault while ignoreClientFaults holds. */
    public function isIgnored(Throwable $error): bool
    {
        return ($this->ignoreClientFaults && Category::of($error)->isClientFault())
            || array_any(
                $this->ignoredExceptions,
                static fn(string $class): bool => $error instanceof $class,
            );
    }

    public function equals(self $other): bool
    {
        return $this->failureThreshold === $other->failureThreshold
            && $this->recoveryTimeout === $other->recoveryTimeout
            && $this->halfOpenMaxAttempts === $other->halfOpenMaxAttempts
            && $this->ignoredExceptions === $other->ignoredExceptions
            && $this->storeFailurePolicy === $other->storeFailurePolicy
            && $this->ignoreClientFaults === $other->ignoreClientFaults;
    }

    /**
     * Takes mixed: list<string> is a docblock type that PHP does not enforce,
     * so an entry read from configuration can be anything.
     */
    private static function isThrowableClass(mixed $class): bool
    {
        return is_string($class) && is_a(object_or_class: $class, class: Throwable::class, allow_string: true);
    }
}
