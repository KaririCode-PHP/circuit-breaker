<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core\Storage;

use JsonException;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;

/**
 * Wire format of a snapshot for remote stores, so a corrupted or foreign
 * entry fails loudly instead of steering the breaker: compact JSON,
 * format 1.
 *
 *     {"fmt":1,"s":"half_open","e":7,"t":1767225630.25,"f":0,"p":2,"k":1}
 *
 * fmt format · s state · e epoch · t changedAt (Unix seconds) · f
 * consecutive failures · p trial permits · k trial successes.
 *
 * Preconditions: decode() accepts only a flat object of format 1 with
 * non-negative integer counters, a non-negative timestamp, a known state
 * and fields consistent with it (no trial permits while Open, no more
 * successes than permits); anything else is 7121.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Core\Storage\SnapshotCodec;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 *
 * $codec = new SnapshotCodec();
 * $name = CircuitName::of('payment-api');
 * $open = CircuitSnapshot::open(epoch: 3, openedAt: 1767225600.0);
 *
 * assert($codec->decode($codec->encode($open), $name) == $open);
 * ```
 *
 * References: RFC 8259 (JSON); ADR-001; SPEC-001 §4.
 *
 * @api
 */
final readonly class SnapshotCodec
{
    public const int FORMAT = 1;

    /** A flat JSON object needs depth 2 (object + scalars); nesting is rejected. */
    private const int MAX_DEPTH = 2;

    /** One transition per microsecond needs 31 years to get here; PHP_INT_MAX would overflow at the next one. */
    private const int MAX_COUNTER = 1_000_000_000_000_000;

    /** 9999-12-31T23:59:59Z in Unix seconds. JSON reads a longer number as infinity, which never lapses. */
    private const float MAX_TIMESTAMP = 253_402_300_799.0;

    private const int ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES;

    public function encode(CircuitSnapshot $snapshot): string
    {
        return json_encode([
            'fmt' => self::FORMAT,
            's' => $snapshot->state->value,
            'e' => $snapshot->epoch,
            't' => $snapshot->changedAt,
            'f' => $snapshot->consecutiveFailures,
            'p' => $snapshot->trialPermits,
            'k' => $snapshot->trialSuccesses,
        ], self::ENCODE_FLAGS);
    }

    /** @throws StateStoreException 7121 when the payload is not a valid format-1 snapshot */
    public function decode(string $payload, CircuitName $circuit): CircuitSnapshot
    {
        $fields = self::fields($payload, $circuit);
        $state = self::requiredState($fields, $circuit);
        $epoch = self::requiredCounter(fields: $fields, field: 'e', circuit: $circuit);
        $changedAt = self::requiredTimestamp($fields, $circuit);
        $failures = self::requiredCounter(fields: $fields, field: 'f', circuit: $circuit);
        $permits = self::requiredCounter(fields: $fields, field: 'p', circuit: $circuit);
        $successes = self::requiredCounter(fields: $fields, field: 'k', circuit: $circuit);

        $snapshot = match ($state) {
            CircuitState::Closed => $permits + $successes === 0
                ? CircuitSnapshot::closed(epoch: $epoch, changedAt: $changedAt, consecutiveFailures: $failures)
                : null,
            CircuitState::Open => $failures + $permits + $successes === 0
                ? CircuitSnapshot::open(epoch: $epoch, openedAt: $changedAt)
                : null,
            CircuitState::HalfOpen => $failures === 0 && $successes <= $permits
                ? CircuitSnapshot::halfOpen(epoch: $epoch, changedAt: $changedAt, trialPermits: $permits, trialSuccesses: $successes)
                : null,
        };

        return $snapshot ?? throw StateStoreException::snapshotContradictory($circuit->value);
    }

    /** @return array<mixed> */
    private static function fields(string $payload, CircuitName $circuit): array
    {
        try {
            $decoded = json_decode(json: $payload, associative: true, depth: self::MAX_DEPTH, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw StateStoreException::snapshotNotJson(circuit: $circuit->value, previous: $error);
        }

        if (!is_array($decoded) || ($decoded['fmt'] ?? null) !== self::FORMAT) {
            throw StateStoreException::snapshotFormatUnsupported($circuit->value);
        }

        return $decoded;
    }

    /** @param array<mixed> $fields */
    private static function requiredState(array $fields, CircuitName $circuit): CircuitState
    {
        return self::state($fields['s'] ?? null) ?? throw StateStoreException::snapshotStateUnknown($circuit->value);
    }

    /** @param array<mixed> $fields */
    private static function requiredCounter(array $fields, string $field, CircuitName $circuit): int
    {
        return self::counter($fields[$field] ?? null) ?? throw StateStoreException::snapshotCounterInvalid($circuit->value, $field);
    }

    /** @param array<mixed> $fields */
    private static function requiredTimestamp(array $fields, CircuitName $circuit): float
    {
        return self::timestamp($fields['t'] ?? null) ?? throw StateStoreException::snapshotTimestampInvalid($circuit->value);
    }

    private static function state(mixed $value): ?CircuitState
    {
        return is_string($value) ? CircuitState::tryFrom($value) : null;
    }

    private static function counter(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_COUNTER ? $value : null;
    }

    private static function timestamp(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= self::MAX_TIMESTAMP ? (float) $value : null;
    }
}
