<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Contract\Resilience\CallNotPermittedException;
use KaririCode\Exception\RuntimeException;
use Throwable;

/**
 * A call was rejected without running the protected operation, because the
 * dependency is considered unhealthy or its health is unknown.
 *
 * Implements the contract's CallNotPermittedException, which belongs to the
 * Runtime family (kariricode/contract 2.11.0): consumers catch the contract
 * type, and an edge that only knows the families answers 503 with
 * Retry-After when retryAfterSeconds is known.
 *
 *     7100  circuitOpen       circuit Open (or its trial window lapsed)
 *     7101  trialsExhausted   HalfOpen and every trial permit is in flight
 *     7102  stateUnavailable  store unreachable under the FailClosed policy
 *
 * Preconditions: retryAfterSeconds is whole seconds, at least 1, and null
 * only for 7102 (state unknown).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Exception\CbCode;
 * use KaririCode\CircuitBreaker\Exception\CircuitOpenException;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $config = new CircuitBreakerConfig(failureThreshold: 1);
 * $breaker = new CircuitBreaker(CircuitName::of('payment-api'), $config);
 * try {
 *     $breaker->execute(fn () => throw new RuntimeException('gateway timeout'));
 * } catch (RuntimeException) {
 * }
 *
 * try {
 *     $breaker->execute(fn (): string => 'never runs');
 * } catch (CircuitOpenException $refused) {
 *     assert($refused->errorCode === CbCode::CircuitOpen);
 *     assert($refused->retryAfterSeconds > 0);   // for a Retry-After header
 * }
 * assert(isset($refused));
 * ```
 *
 * References: RFC 9110 §15.6.4 (503) and §10.2.3 (Retry-After); ARFA 1.3
 * P4; kariricode/exception RuntimeException; SPEC-001 §7 and §8; ADR-006.
 *
 * @api
 */
final class CircuitOpenException extends RuntimeException implements CallNotPermittedException
{
    private function __construct(
        CbCode $code,
        string $message,
        public readonly string $circuit,
        public readonly ?int $retryAfterSeconds,
        ?Throwable $previous = null,
    ) {
        parent::__construct(errorCode: $code, message: $message, previous: $previous);
    }

    public static function circuitOpen(string $circuit, ?int $retryAfterSeconds): self
    {
        return new self(
            code: CbCode::CircuitOpen,
            message: sprintf('Circuit %s is open; call rejected%s.', self::quote($circuit), self::retryHint($retryAfterSeconds)),
            circuit: $circuit,
            retryAfterSeconds: $retryAfterSeconds,
        );
    }

    public static function trialsExhausted(string $circuit, ?int $retryAfterSeconds): self
    {
        return new self(
            code: CbCode::TrialsExhausted,
            message: sprintf(
                'Circuit %s is half-open and every trial call is in flight; call rejected%s.',
                self::quote($circuit),
                self::retryHint($retryAfterSeconds),
            ),
            circuit: $circuit,
            retryAfterSeconds: $retryAfterSeconds,
        );
    }

    public static function stateUnavailable(string $circuit, Throwable $previous): self
    {
        return new self(
            code: CbCode::StateUnavailable,
            message: sprintf('State of circuit %s is unavailable; the FailClosed policy rejected the call.', self::quote($circuit)),
            circuit: $circuit,
            retryAfterSeconds: null,
            previous: $previous,
        );
    }

    private static function retryHint(?int $seconds): string
    {
        return $seconds === null ? '' : sprintf('; retry in %d s', $seconds);
    }
}
