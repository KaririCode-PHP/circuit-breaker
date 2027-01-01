<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core;

use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\ValueObject\Admission;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;

/**
 * Transition rules of one circuit as a pure function, (snapshot, input,
 * now) → snapshot. Breakers persist what it returns; it never does I/O.
 *
 *     CLOSED ────(failureThreshold consecutive failures)────▶ OPEN
 *     OPEN ──────(recoveryTimeout elapsed; first call)──────▶ HALF_OPEN
 *     HALF_OPEN ─(every trial permit succeeded)─────────────▶ CLOSED
 *     HALF_OPEN ─(one failure, or a trial times out)─▶ OPEN
 *
 * Preconditions: time arrives as an argument (Unix seconds), so equal
 * inputs always yield equal outputs. When nothing changes the input
 * instance is returned, which is how the breaker skips the compare-and-set.
 * Every state change bumps the epoch; an outcome carrying another epoch is
 * stale and changes nothing.
 *
 * Thread-safety: stateless and immutable; safe to share.
 *
 * Side effects: none (ARFA 1.3 P1).
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitStateMachine;
 * use KaririCode\CircuitBreaker\Enum\CircuitState;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 *
 * $machine = new CircuitStateMachine(new CircuitBreakerConfig(recoveryTimeout: 30));
 * $open = CircuitSnapshot::open(epoch: 1, openedAt: 1767225600.0);
 *
 * $early = $machine->admit($open, now: 1767225610.0);
 * assert(!$early->isGranted && $early->retryAfterSeconds === 20);
 *
 * $later = $machine->admit($open, now: 1767225630.0);
 * assert($later->isGranted && $later->next->state === CircuitState::HalfOpen);
 * ```
 *
 * References: ADR-002; SPEC-001 §3 (transition table); Nygard, Release It!
 * (2nd ed.), ch. 5.
 *
 * @api
 */
final readonly class CircuitStateMachine
{
    public function __construct(
        private CircuitBreakerConfig $config,
    ) {}

    // ── Admission ────────────────────────────────────────────────────────

    /**
     * Closed admits every call. Open rejects until recoveryTimeout elapses,
     * then admits one call as the first trial (→ HalfOpen). HalfOpen hands
     * out at most halfOpenMaxAttempts permits per trial window.
     */
    public function admit(CircuitSnapshot $current, float $now): Admission
    {
        return match ($current->state) {
            CircuitState::Closed => Admission::granted($current),
            CircuitState::Open => $this->admitWhileOpen($current, $now),
            CircuitState::HalfOpen => $this->admitWhileHalfOpen($current, $now),
        };
    }

    // ── Outcomes ─────────────────────────────────────────────────────────

    /** Success of a call admitted under $permitEpoch. */
    public function afterSuccess(CircuitSnapshot $current, int $permitEpoch, float $now): CircuitSnapshot
    {
        if ($permitEpoch !== $current->epoch) {
            return $current;
        }

        return match ($current->state) {
            CircuitState::Closed => self::withoutFailures($current),
            CircuitState::Open => $current,
            CircuitState::HalfOpen => $this->trialSucceeded($current, $now),
        };
    }

    /** Counted failure of a call admitted under $permitEpoch. */
    public function afterFailure(CircuitSnapshot $current, int $permitEpoch, float $now): CircuitSnapshot
    {
        if ($permitEpoch !== $current->epoch) {
            return $current;
        }

        return match ($current->state) {
            CircuitState::Closed => $this->failedWhileClosed($current, $now),
            CircuitState::Open => $current,
            CircuitState::HalfOpen => CircuitSnapshot::open(epoch: $current->epoch + 1, openedAt: $now),
        };
    }

    /**
     * An ignored failure (CircuitBreakerConfig::isIgnored()): neither
     * failure nor success.
     * While half-open the trial permit is handed back for another call.
     */
    public function afterIgnoredFailure(CircuitSnapshot $current, int $permitEpoch, float $now): CircuitSnapshot
    {
        if ($permitEpoch !== $current->epoch || $current->state !== CircuitState::HalfOpen) {
            return $current;
        }

        if ($this->trialWindowLapsed($current, $now)) {
            return CircuitSnapshot::open(epoch: $current->epoch + 1, openedAt: $now);
        }

        return self::withTrialReturned($current);
    }

    /**
     * A permit whose call never ran: a half-open trial of the same epoch is
     * handed back while its window is open; anything else is left to the
     * next admission.
     */
    public function release(CircuitSnapshot $current, int $permitEpoch, float $now): CircuitSnapshot
    {
        if (
            $permitEpoch !== $current->epoch
            || $current->state !== CircuitState::HalfOpen
            || $this->trialWindowLapsed($current, $now)
        ) {
            return $current;
        }

        return self::withTrialReturned($current);
    }

    // ── Operator ─────────────────────────────────────────────────────────

    /** Forces Closed; from Open or HalfOpen that is a transition (new epoch). */
    public function reset(CircuitSnapshot $current, float $now): CircuitSnapshot
    {
        if ($current->state === CircuitState::Closed) {
            return self::withoutFailures($current);
        }

        return CircuitSnapshot::closed(epoch: $current->epoch + 1, changedAt: $now, consecutiveFailures: 0);
    }

    // ── Rules ────────────────────────────────────────────────────────────

    private function admitWhileOpen(CircuitSnapshot $current, float $now): Admission
    {
        $reopensAt = $current->changedAt + $this->config->recoveryTimeout;

        if ($now < $reopensAt) {
            return Admission::rejected($current, self::secondsUntil($reopensAt, $now));
        }

        return Admission::granted(CircuitSnapshot::halfOpen(
            epoch: $current->epoch + 1,
            changedAt: $now,
            trialPermits: 1,
            trialSuccesses: 0,
        ));
    }

    private function admitWhileHalfOpen(CircuitSnapshot $current, float $now): Admission
    {
        // When every issued trial has returned, idle time cannot indicate a lost permit.
        if ($current->trialPermits === $current->trialSuccesses) {
            return Admission::granted(CircuitSnapshot::halfOpen(
                epoch: $current->epoch,
                changedAt: $now,
                trialPermits: $current->trialPermits + 1,
                trialSuccesses: $current->trialSuccesses,
            ));
        }

        if ($this->trialWindowLapsed($current, $now)) {
            return Admission::rejected(
                CircuitSnapshot::open(epoch: $current->epoch + 1, openedAt: $now),
                self::secondsUntil($now + $this->config->recoveryTimeout, $now),
            );
        }

        if ($current->trialPermits >= $this->config->halfOpenMaxAttempts) {
            return Admission::rejected(
                $current,
                self::secondsUntil($current->changedAt + $this->config->recoveryTimeout, $now),
            );
        }

        return Admission::granted(CircuitSnapshot::halfOpen(
            epoch: $current->epoch,
            changedAt: $current->changedAt,
            trialPermits: $current->trialPermits + 1,
            trialSuccesses: $current->trialSuccesses,
        ));
    }

    private function trialSucceeded(CircuitSnapshot $current, float $now): CircuitSnapshot
    {
        if ($this->trialWindowLapsed($current, $now)) {
            return CircuitSnapshot::open(epoch: $current->epoch + 1, openedAt: $now);
        }

        $successes = $current->trialSuccesses + 1;

        if ($successes >= $this->config->halfOpenMaxAttempts) {
            return CircuitSnapshot::closed(epoch: $current->epoch + 1, changedAt: $now, consecutiveFailures: 0);
        }

        return CircuitSnapshot::halfOpen(
            epoch: $current->epoch,
            changedAt: $current->changedAt,
            trialPermits: $current->trialPermits,
            trialSuccesses: $successes,
        );
    }

    private function failedWhileClosed(CircuitSnapshot $current, float $now): CircuitSnapshot
    {
        $failures = $current->consecutiveFailures + 1;

        if ($failures >= $this->config->failureThreshold) {
            return CircuitSnapshot::open(epoch: $current->epoch + 1, openedAt: $now);
        }

        return CircuitSnapshot::closed(epoch: $current->epoch, changedAt: $current->changedAt, consecutiveFailures: $failures);
    }

    private function trialWindowLapsed(CircuitSnapshot $current, float $now): bool
    {
        return $now - $current->changedAt > $this->config->recoveryTimeout;
    }

    private static function withoutFailures(CircuitSnapshot $current): CircuitSnapshot
    {
        if ($current->consecutiveFailures === 0) {
            return $current;
        }

        return CircuitSnapshot::closed(epoch: $current->epoch, changedAt: $current->changedAt, consecutiveFailures: 0);
    }

    private static function withTrialReturned(CircuitSnapshot $current): CircuitSnapshot
    {
        return CircuitSnapshot::halfOpen(
            epoch: $current->epoch,
            changedAt: $current->changedAt,
            trialPermits: max($current->trialSuccesses, $current->trialPermits - 1),
            trialSuccesses: $current->trialSuccesses,
        );
    }

    /** max(1, ceil(deadline − now)): a rejected caller never gets "retry in 0 s". */
    private static function secondsUntil(float $deadline, float $now): int
    {
        return max(1, (int) ceil($deadline - $now));
    }
}
