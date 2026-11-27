<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Contract\Exception\Runtime;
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
 * References: kariricode/contract 2.11.0 (Exception\Runtime); ADR-001;
 * SPEC-001 §5.
 */
final class StateStoreException extends CircuitBreakerException implements Runtime
{
    public const int UNAVAILABLE = 7120;

    public const int CORRUPTED_SNAPSHOT = 7121;

    public const int CONTENTION_EXCEEDED = 7122;

    public const int UNEXPECTED_REPLY = 7123;

    private function __construct(int $code, string $text, ?Throwable $previous = null)
    {
        parent::__construct(message: self::tagged($code, $text), code: $code, previous: $previous);
    }

    public static function unavailable(string $circuit, string $operation, ?Throwable $previous = null): self
    {
        return new self(
            code: self::UNAVAILABLE,
            text: sprintf('State store unavailable during %s of circuit %s.', $operation, self::quote($circuit)),
            previous: $previous,
        );
    }

    public static function corruptedSnapshot(string $circuit, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            code: self::CORRUPTED_SNAPSHOT,
            text: sprintf('Stored state of circuit %s is corrupted (%s); inspect or delete the entry.', self::quote($circuit), $reason),
            previous: $previous,
        );
    }

    public static function contentionExceeded(string $circuit, int $attempts): self
    {
        return new self(
            self::CONTENTION_EXCEEDED,
            sprintf('Circuit %s lost %d consecutive compare-and-set races; decision abandoned.', self::quote($circuit), $attempts),
        );
    }

    public static function unexpectedReply(string $operation, string $detail): self
    {
        return new self(
            self::UNEXPECTED_REPLY,
            sprintf('State store gave an unexpected reply to %s: %s.', $operation, self::quote($detail)),
        );
    }
}
