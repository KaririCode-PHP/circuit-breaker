<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\ValueObject;

use KaririCode\CircuitBreaker\Enum\CircuitState;

/**
 * Complete state of one circuit at one moment: the unit a state store
 * reads and writes, so every process that shares the store sees one
 * sequence of states.
 *
 * Preconditions: built only through the named constructors, which keep the
 * fields consistent with the state: Closed has no trial counters, Open has
 * no counters at all, HalfOpen has no failures. changedAt is Unix time in
 * seconds; epoch grows by one on every state change, and an outcome
 * admitted under another epoch is stale.
 *
 * Thread-safety: immutable (ARFA 1.3 P1); every transition yields a new
 * instance.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 *
 * $open = CircuitSnapshot::open(epoch: 3, openedAt: 1767225600.0);
 *
 * assert($open->state === CircuitState::Open && $open->consecutiveFailures === 0);
 * assert(CircuitSnapshot::initial()->state === CircuitState::Closed);
 * ```
 *
 * References: ADR-001 (versioned snapshot); ADR-002 (epochs); SPEC-001 §3.
 *
 * @api
 */
final readonly class CircuitSnapshot
{
    private function __construct(
        public CircuitState $state,
        public int $epoch,
        public float $changedAt,
        public int $consecutiveFailures,
        public int $trialPermits,
        public int $trialSuccesses,
    ) {}

    /** State of a circuit that was never written: Closed, epoch 0. */
    public static function initial(): self
    {
        return self::closed(epoch: 0, changedAt: 0.0, consecutiveFailures: 0);
    }

    public static function closed(int $epoch, float $changedAt, int $consecutiveFailures): self
    {
        return new self(
            state: CircuitState::Closed,
            epoch: $epoch,
            changedAt: $changedAt,
            consecutiveFailures: $consecutiveFailures,
            trialPermits: 0,
            trialSuccesses: 0,
        );
    }

    public static function open(int $epoch, float $openedAt): self
    {
        return new self(
            state: CircuitState::Open,
            epoch: $epoch,
            changedAt: $openedAt,
            consecutiveFailures: 0,
            trialPermits: 0,
            trialSuccesses: 0,
        );
    }

    public static function halfOpen(int $epoch, float $changedAt, int $trialPermits, int $trialSuccesses): self
    {
        return new self(
            state: CircuitState::HalfOpen,
            epoch: $epoch,
            changedAt: $changedAt,
            consecutiveFailures: 0,
            trialPermits: $trialPermits,
            trialSuccesses: $trialSuccesses,
        );
    }
}
