<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

/**
 * The state store did not answer as expected while running; the same call
 * may succeed later.
 *
 *     7120  unavailable         store unreachable (connection, timeout)
 *     7121  corruptedSnapshot   stored entry does not decode to a snapshot
 *     7122  contentionExceeded  compare-and-set lost 16 consecutive races
 *     7123  unexpectedReply     unknown reply, or a serializing connection
 *
 * Preconditions: breakers never let it escape while recording an outcome;
 * at admission, StoreFailurePolicy turns it into an unprotected call
 * (FailOpen) or a 7102 rejection (FailClosed). It reaches callers only from
 * snapshot(), reset() and direct store use.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `catch (StateStoreException $e) { $health->degrade('circuit-store', $e->getCode()); }`
 *
 * References: kariricode/exception RuntimeException (the contract's
 * Runtime family); ADR-001; ADR-006; SPEC-001 §5.
 *
 * @api
 */
final class StateStoreException extends RuntimeException
{
    public static function unavailable(string $circuit, string $operation, ?Throwable $previous = null): self
    {
        return new self(
            errorCode: CbCode::StoreUnavailable,
            message: sprintf('State store unavailable during %s of circuit %s.', $operation, self::quote($circuit)),
            previous: $previous,
        );
    }

    public static function corruptedSnapshot(string $circuit, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            errorCode: CbCode::CorruptedSnapshot,
            message: sprintf('Stored state of circuit %s is corrupted (%s); inspect or delete the entry.', self::quote($circuit), $reason),
            previous: $previous,
        );
    }

    public static function contentionExceeded(string $circuit, int $attempts): self
    {
        return new self(
            CbCode::ContentionExceeded,
            sprintf('Circuit %s lost %d consecutive compare-and-set races; decision abandoned.', self::quote($circuit), $attempts),
        );
    }

    public static function unexpectedReply(string $operation, string $detail): self
    {
        return new self(
            CbCode::UnexpectedReply,
            sprintf('State store gave an unexpected reply to %s: %s.', $operation, self::quote($detail)),
        );
    }
}
