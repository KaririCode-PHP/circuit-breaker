<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Contract\Resilience\CallNotPermittedException;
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
 *     catch (CallNotPermittedException $e) {
 *         return $response->withStatus(503)->withHeader('Retry-After', (string) ($e->retryAfterSeconds ?? 1));
 *     }
 *
 * References: RFC 9110 §15.6.4 (503) and §10.2.3 (Retry-After); ARFA 1.3
 * P4; SPEC-001 §7 and §8.
 */
final class CircuitOpenException extends CircuitBreakerException implements CallNotPermittedException
{
    public const int CIRCUIT_OPEN = 7100;

    public const int TRIALS_EXHAUSTED = 7101;

    public const int STATE_UNAVAILABLE = 7102;

    private function __construct(
        string $message,
        int $code,
        public readonly string $circuit,
        public readonly ?int $retryAfterSeconds,
        ?Throwable $previous = null,
    ) {
        parent::__construct(message: $message, code: $code, previous: $previous);
    }

    public static function circuitOpen(string $circuit, ?int $retryAfterSeconds): self
    {
        return new self(
            message: self::tagged(
                self::CIRCUIT_OPEN,
                sprintf('Circuit %s is open; call rejected%s.', self::quote($circuit), self::retryHint($retryAfterSeconds)),
            ),
            code: self::CIRCUIT_OPEN,
            circuit: $circuit,
            retryAfterSeconds: $retryAfterSeconds,
        );
    }

    public static function trialsExhausted(string $circuit, ?int $retryAfterSeconds): self
    {
        return new self(
            message: self::tagged(
                self::TRIALS_EXHAUSTED,
                sprintf(
                    'Circuit %s is half-open and every trial call is in flight; call rejected%s.',
                    self::quote($circuit),
                    self::retryHint($retryAfterSeconds),
                ),
            ),
            code: self::TRIALS_EXHAUSTED,
            circuit: $circuit,
            retryAfterSeconds: $retryAfterSeconds,
        );
    }

    public static function stateUnavailable(string $circuit, Throwable $previous): self
    {
        return new self(
            message: self::tagged(
                self::STATE_UNAVAILABLE,
                sprintf('State of circuit %s is unavailable; the FailClosed policy rejected the call.', self::quote($circuit)),
            ),
            code: self::STATE_UNAVAILABLE,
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
