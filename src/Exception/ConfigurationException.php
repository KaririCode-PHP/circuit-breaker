<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Exception\ErrorCode;
use Throwable;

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
 * circuit (7116). What a handler reads is typed data: `$position`,
 * `$capacity`, `$circuit`, `$entryId`, `$actualType`, `$minimum` and
 * `$maximum` (Specification 4.8.1 §8.4; ADR-008).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Exception\CbCode;
 * use KaririCode\CircuitBreaker\Exception\ConfigurationException;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * try {
 *     CircuitName::of("payment api\n");
 * } catch (ConfigurationException $refused) {
 *     assert($refused->errorCode === CbCode::InvalidCircuitName);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: kariricode/exception ConfigurationException (the contract's
 * Configuration family); Spec V4.3.3 §8.4, §8.5 and errata E-047; ADR-006;
 * ADR-008.
 *
 * @api
 */
final class ConfigurationException extends ConfigurationFailure
{
    /** The position of the entry of ignoredExceptions that is not a Throwable class (7114). */
    public private(set) ?int $position = null;

    /** The number of circuits the full registry holds (7115). */
    public private(set) ?int $capacity = null;

    /** The existing circuit a different configuration was asked for (7116). */
    public private(set) ?string $circuit = null;

    /** The container entry that holds the wrong type (7117). */
    public private(set) ?string $entryId = null;

    /** The type the container entry holds (7117). */
    public private(set) ?string $actualType = null;

    /** The least value the setting accepts, when its rule is a range (7118, 7119). */
    public private(set) ?int $minimum = null;

    /** The greatest value the setting accepts, when its rule is a range (7118, 7119). */
    public private(set) ?int $maximum = null;

    /**
     * @deprecated 5.1.0 Private in 6.0.0: build it through its named constructors (Specification 4.8.1 §8.4; ADR-008).
     */
    public function __construct(ErrorCode $errorCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: $errorCode, message: $message, previous: $previous);
    }

    public static function invalidCircuitName(): self
    {
        return new self(
            CbCode::InvalidCircuitName,
            'Circuit name is invalid: use 1 to 64 characters from [A-Za-z0-9._-], starting with a letter or digit.',
        );
    }

    public static function invalidFailureThreshold(): self
    {
        return new self(CbCode::InvalidFailureThreshold, 'Failure threshold must be at least 1.');
    }

    public static function invalidRecoveryTimeout(): self
    {
        return new self(CbCode::InvalidRecoveryTimeout, 'Recovery timeout must be greater than 0 and at most 86400 seconds.');
    }

    public static function invalidHalfOpenMaxAttempts(): self
    {
        return new self(CbCode::InvalidHalfOpenMaxAttempts, 'Half-open max attempts must be between 1 and 1000.');
    }

    public static function invalidIgnoredException(int $position): self
    {
        $invalid = new self(
            CbCode::InvalidIgnoredException,
            sprintf('Ignored exception at position %d is not the name of a Throwable class.', $position),
        );
        $invalid->position = $position;

        return $invalid;
    }

    public static function registryCapacityExceeded(int $capacity): self
    {
        $full = new self(
            CbCode::RegistryCapacityExceeded,
            sprintf(
                'Circuit registry is full (%d circuits); a new circuit was refused. Circuit names must come from configuration, not from request data.',
                $capacity,
            ),
        );
        $full->capacity = $capacity;

        return $full;
    }

    public static function conflictingConfiguration(string $circuit): self
    {
        $conflict = new self(
            CbCode::ConflictingConfiguration,
            sprintf('Circuit %s already exists with a different configuration.', self::quote($circuit)),
        );
        $conflict->circuit = $circuit;

        return $conflict;
    }

    public static function invalidBinding(string $id, string $actualType): self
    {
        $invalid = new self(
            CbCode::InvalidBinding,
            sprintf('Container entry %s must be an instance of that type, got %s.', self::quote($id), $actualType),
        );
        $invalid->entryId = $id;
        $invalid->actualType = $actualType;

        return $invalid;
    }

    public static function invalidRegistryCapacity(int $max): self
    {
        $invalid = new self(CbCode::InvalidRegistryCapacity, sprintf('Registry capacity must be between 1 and %d.', $max));
        $invalid->minimum = 1;
        $invalid->maximum = $max;

        return $invalid;
    }

    public static function invalidStoreTtl(int $min, int $max): self
    {
        $invalid = new self(
            CbCode::InvalidStoreTtl,
            sprintf(
                'State store TTL must be between %d and %d seconds; a shorter TTL would let an Open circuit expire into Closed.',
                $min,
                $max,
            ),
        );
        $invalid->minimum = $min;
        $invalid->maximum = $max;

        return $invalid;
    }
}
