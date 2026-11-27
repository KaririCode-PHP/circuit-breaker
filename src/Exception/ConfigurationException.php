<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * A breaker, registry, store or provider was set up with values it cannot
 * work with; detected at construction, so a misconfigured circuit never
 * reaches production traffic.
 *
 *     7110  invalidCircuitName          CircuitName
 *     7111  invalidFailureThreshold     CircuitBreakerConfig
 *     7112  invalidRecoveryTimeout      CircuitBreakerConfig
 *     7113  invalidHalfOpenMaxAttempts  CircuitBreakerConfig
 *     7114  invalidIgnoredException     CircuitBreakerConfig
 *     7115  registryCapacityExceeded    CircuitBreakerRegistry
 *     7116  conflictingConfiguration    CircuitBreakerRegistry
 *     7117  invalidBinding              CircuitBreakerServiceProvider
 *     7118  invalidRegistryCapacity     CircuitBreakerRegistry
 *     7119  invalidStoreTtl             RedisStateStore
 *
 * Preconditions: operators fix it, callers cannot. Messages state the rule
 * that was broken and never repeat the rejected value (errata E-047); a
 * circuit name appears only when it is the valid identity of an existing
 * circuit (7116).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `CircuitName::of("api\n")` throws 7110: "[CB_7110] Circuit name is invalid: …".
 *
 * References: kariricode/contract 2.11.0 (Exception\Configuration); Spec
 * V4.3.3 §8.4, §8.5 and errata E-047.
 */
final class ConfigurationException extends CircuitBreakerException implements Configuration
{
    public const int INVALID_CIRCUIT_NAME = 7110;

    public const int INVALID_FAILURE_THRESHOLD = 7111;

    public const int INVALID_RECOVERY_TIMEOUT = 7112;

    public const int INVALID_HALF_OPEN_MAX_ATTEMPTS = 7113;

    public const int INVALID_IGNORED_EXCEPTION = 7114;

    public const int REGISTRY_CAPACITY_EXCEEDED = 7115;

    public const int CONFLICTING_CONFIGURATION = 7116;

    public const int INVALID_BINDING = 7117;

    public const int INVALID_REGISTRY_CAPACITY = 7118;

    public const int INVALID_STORE_TTL = 7119;

    private function __construct(int $code, string $text)
    {
        parent::__construct(message: self::tagged($code, $text), code: $code);
    }

    public static function invalidCircuitName(): self
    {
        return new self(
            self::INVALID_CIRCUIT_NAME,
            'Circuit name is invalid: use 1 to 64 characters from [A-Za-z0-9._-], starting with a letter or digit.',
        );
    }

    public static function invalidFailureThreshold(): self
    {
        return new self(self::INVALID_FAILURE_THRESHOLD, 'Failure threshold must be at least 1.');
    }

    public static function invalidRecoveryTimeout(): self
    {
        return new self(self::INVALID_RECOVERY_TIMEOUT, 'Recovery timeout must be greater than 0 and at most 86400 seconds.');
    }

    public static function invalidHalfOpenMaxAttempts(): self
    {
        return new self(self::INVALID_HALF_OPEN_MAX_ATTEMPTS, 'Half-open max attempts must be between 1 and 1000.');
    }

    public static function invalidIgnoredException(int $position): self
    {
        return new self(
            self::INVALID_IGNORED_EXCEPTION,
            sprintf('Ignored exception at position %d is not the name of a Throwable class.', $position),
        );
    }

    public static function registryCapacityExceeded(int $capacity): self
    {
        return new self(
            self::REGISTRY_CAPACITY_EXCEEDED,
            sprintf(
                'Circuit registry is full (%d circuits); a new circuit was refused. Circuit names must come from configuration, not from request data.',
                $capacity,
            ),
        );
    }

    public static function conflictingConfiguration(string $circuit): self
    {
        return new self(
            self::CONFLICTING_CONFIGURATION,
            sprintf('Circuit %s already exists with a different configuration.', self::quote($circuit)),
        );
    }

    public static function invalidBinding(string $id, string $actualType): self
    {
        return new self(
            self::INVALID_BINDING,
            sprintf('Container entry %s must be an instance of that type, got %s.', self::quote($id), $actualType),
        );
    }

    public static function invalidRegistryCapacity(int $max): self
    {
        return new self(self::INVALID_REGISTRY_CAPACITY, sprintf('Registry capacity must be between 1 and %d.', $max));
    }

    public static function invalidStoreTtl(int $min, int $max): self
    {
        return new self(
            self::INVALID_STORE_TTL,
            sprintf(
                'State store TTL must be between %d and %d seconds; a shorter TTL would let an Open circuit expire into Closed.',
                $min,
                $max,
            ),
        );
    }
}
