<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Exception\ErrorCode;
use KaririCode\Exception\RuntimeException;
use Throwable;

/**
 * The state store did not answer as expected while running; the same call
 * may succeed later.
 *
 *     7120  unavailable                store unreachable (connection, timeout)
 *     7121  snapshotNotJson,           stored entry does not decode to a
 *           snapshotFormatUnsupported, snapshot: one named constructor per
 *           snapshotStateUnknown,      rule it breaks
 *           snapshotCounterInvalid,
 *           snapshotTimestampInvalid,
 *           snapshotContradictory,
 *           snapshotVersionMalformed
 *     7122  contentionExceeded         compare-and-set lost 16 consecutive races
 *     7123  unexpectedReplyTo,         unknown reply, or a serializing
 *           serializingConnection      connection
 *
 * Preconditions: breakers never let it escape while recording an outcome;
 * at admission, StoreFailurePolicy turns it into an unprotected call
 * (FailOpen) or a 7102 rejection (FailClosed). It reaches callers only from
 * snapshot(), reset() and direct store use. No named constructor takes its
 * text from the caller: the store's reply is typed data, `$reply`, never
 * part of the message, and so are the circuit, the operation, the field and
 * the attempts (Specification 4.8.1 §8.4, E-047; ADR-008).
 * corruptedSnapshot() and unexpectedReply(), which take a text, are
 * deprecated until 6.0.0.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Core\Storage\SnapshotCodec;
 * use KaririCode\CircuitBreaker\Exception\StateStoreException;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * try {
 *     (new SnapshotCodec())->decode('not json', CircuitName::of('payment-api'));
 * } catch (StateStoreException $refused) {
 *     assert($refused->circuit === 'payment-api');
 * }
 * assert(isset($refused));
 * ```
 *
 * References: kariricode/exception RuntimeException (the contract's
 * Runtime family); ADR-001; ADR-006; ADR-008; SPEC-001 §5.
 *
 * @api
 */
final class StateStoreException extends RuntimeException
{
    /** The circuit whose state the store could not give. */
    public private(set) ?string $circuit = null;

    /** The store operation that failed: load, compare-and-set, HMGET… */
    public private(set) ?string $operation = null;

    /** The field of a stored snapshot that breaks its rule. */
    public private(set) ?string $field = null;

    /** The compare-and-set races lost before the decision was abandoned. */
    public private(set) ?int $attempts = null;

    /** The store's own reply, for the operator; never part of the message. */
    public private(set) ?string $reply = null;

    /**
     * @deprecated 5.1.0 Private in 6.0.0: build it through its named constructors (Specification 4.8.1 §8.4; ADR-008).
     */
    public function __construct(ErrorCode $errorCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: $errorCode, message: $message, previous: $previous);
    }

    public static function unavailable(string $circuit, string $operation, ?Throwable $previous = null): self
    {
        $unavailable = new self(
            errorCode: CbCode::StoreUnavailable,
            message: sprintf('State store unavailable during %s of circuit %s.', $operation, self::quote($circuit)),
            previous: $previous,
        );
        $unavailable->circuit = $circuit;
        $unavailable->operation = $operation;

        return $unavailable;
    }

    public static function snapshotNotJson(string $circuit, ?Throwable $previous = null): self
    {
        $corrupted = new self(
            errorCode: CbCode::CorruptedSnapshot,
            message: sprintf('Stored state of circuit %s is corrupted (not a flat JSON object); inspect or delete the entry.', self::quote($circuit)),
            previous: $previous,
        );
        $corrupted->circuit = $circuit;

        return $corrupted;
    }

    public static function snapshotFormatUnsupported(string $circuit): self
    {
        $corrupted = new self(
            CbCode::CorruptedSnapshot,
            sprintf('Stored state of circuit %s is corrupted (unsupported format); inspect or delete the entry.', self::quote($circuit)),
        );
        $corrupted->circuit = $circuit;

        return $corrupted;
    }

    public static function snapshotStateUnknown(string $circuit): self
    {
        $corrupted = new self(
            CbCode::CorruptedSnapshot,
            sprintf('Stored state of circuit %s is corrupted (unknown state); inspect or delete the entry.', self::quote($circuit)),
        );
        $corrupted->circuit = $circuit;

        return $corrupted;
    }

    public static function snapshotCounterInvalid(string $circuit, string $field): self
    {
        $corrupted = new self(
            CbCode::CorruptedSnapshot,
            sprintf(
                'Stored state of circuit %s is corrupted (field %s is not a non-negative integer); inspect or delete the entry.',
                self::quote($circuit),
                self::quote($field),
            ),
        );
        $corrupted->circuit = $circuit;
        $corrupted->field = $field;

        return $corrupted;
    }

    public static function snapshotTimestampInvalid(string $circuit): self
    {
        $corrupted = new self(
            CbCode::CorruptedSnapshot,
            sprintf('Stored state of circuit %s is corrupted (field "t" is not a non-negative timestamp); inspect or delete the entry.', self::quote($circuit)),
        );
        $corrupted->circuit = $circuit;
        $corrupted->field = 't';

        return $corrupted;
    }

    public static function snapshotContradictory(string $circuit): self
    {
        $corrupted = new self(
            CbCode::CorruptedSnapshot,
            sprintf('Stored state of circuit %s is corrupted (fields contradict the state); inspect or delete the entry.', self::quote($circuit)),
        );
        $corrupted->circuit = $circuit;

        return $corrupted;
    }

    public static function snapshotVersionMalformed(string $circuit): self
    {
        $corrupted = new self(
            CbCode::CorruptedSnapshot,
            sprintf('Stored state of circuit %s is corrupted (missing or malformed version field); inspect or delete the entry.', self::quote($circuit)),
        );
        $corrupted->circuit = $circuit;

        return $corrupted;
    }

    public static function contentionExceeded(string $circuit, int $attempts): self
    {
        $contention = new self(
            CbCode::ContentionExceeded,
            sprintf('Circuit %s lost %d consecutive compare-and-set races; decision abandoned.', self::quote($circuit), $attempts),
        );
        $contention->circuit = $circuit;
        $contention->attempts = $attempts;

        return $contention;
    }

    public static function unexpectedReplyTo(string $operation, string $reply): self
    {
        $unexpected = new self(CbCode::UnexpectedReply, sprintf('State store gave an unexpected reply to %s.', $operation));
        $unexpected->operation = $operation;
        $unexpected->reply = $reply;

        return $unexpected;
    }

    public static function serializingConnection(): self
    {
        $serializing = new self(
            CbCode::UnexpectedReply,
            'Redis connection serializes values; set OPT_SERIALIZER to SERIALIZER_NONE.',
        );
        $serializing->operation = 'connection setup';

        return $serializing;
    }

    /**
     * @deprecated 5.1.0 Removed in 6.0.0: use the snapshot… named constructor of the rule, which states it (Specification 4.8.1 §8.4; ADR-008).
     */
    public static function corruptedSnapshot(string $circuit, string $reason, ?Throwable $previous = null): self
    {
        $corrupted = new self(
            errorCode: CbCode::CorruptedSnapshot,
            message: sprintf('Stored state of circuit %s is corrupted (%s); inspect or delete the entry.', self::quote($circuit), $reason),
            previous: $previous,
        );
        $corrupted->circuit = $circuit;

        return $corrupted;
    }

    /**
     * @deprecated 5.1.0 Removed in 6.0.0: use unexpectedReplyTo() or serializingConnection(), whose messages never repeat the reply (Specification 4.8.1 §8.4, E-047; ADR-008).
     */
    public static function unexpectedReply(string $operation, string $detail): self
    {
        $unexpected = new self(
            CbCode::UnexpectedReply,
            sprintf('State store gave an unexpected reply to %s: %s.', $operation, self::quote($detail)),
        );
        $unexpected->operation = $operation;
        $unexpected->reply = $detail;

        return $unexpected;
    }
}
