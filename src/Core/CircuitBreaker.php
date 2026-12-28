<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core;

use Closure;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\Enum\StoreFailurePolicy;
use KaririCode\CircuitBreaker\Event\CallFailed;
use KaririCode\CircuitBreaker\Event\CallRejected;
use KaririCode\CircuitBreaker\Event\CallSucceeded;
use KaririCode\CircuitBreaker\Event\CircuitClosed;
use KaririCode\CircuitBreaker\Event\CircuitHalfOpened;
use KaririCode\CircuitBreaker\Event\CircuitOpened;
use KaririCode\CircuitBreaker\Exception\CircuitOpenException;
use KaririCode\CircuitBreaker\Exception\PermitException;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\ValueObject\Admission;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\Contract\Resilience\CallPermit as CallPermitContract;
use KaririCode\Contract\Resilience\ManualCircuitBreaker;
use Override;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Circuit breaker of one dependency: rejects calls fast while the
 * dependency is failing, probes its recovery with a bounded number of trial
 * calls, and shares that decision with every process using the same state
 * store.
 *
 * Preconditions: one instance per circuit name (CircuitBreakerRegistry).
 * Every permit is settled exactly once, by the instance that issued it:
 * recordSuccess() or recordFailure() when the call ran, releasePermit()
 * when it did not. Pass every Throwable of an admitted call to
 * recordFailure(); the configuration decides whether it counts.
 *
 * Thread-safety: holds no mutable state of its own. Every decision is load
 * → pure transition (CircuitStateMachine) → compare-and-set, retried up to
 * 16 times when another process wins the race; one instance serves
 * concurrent calls because each permit carries its call's identity.
 *
 * Side effects: writes the state store when a decision changes the circuit
 * (a counted failure, a transition, a trial reservation). Dispatches PSR-14
 * events: one per transition, published only by the process whose write
 * won, and one per rejected or finished call. Logs transitions and store
 * failures through PSR-3. A store failure while recording an outcome is
 * logged, never thrown, so the caller always sees the operation's own
 * result or error.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $config = new CircuitBreakerConfig(failureThreshold: 2);
 * $breaker = new CircuitBreaker(CircuitName::of('payment-api'), $config);
 * assert($breaker->execute(fn (): string => 'receipt-17') === 'receipt-17');
 *
 * foreach ([1, 2] as $attempt) {
 *     try {
 *         $breaker->execute(fn () => throw new RuntimeException('gateway timeout'));
 *     } catch (RuntimeException) {
 *     }
 * }
 * assert($breaker->isOpen());   // further calls are rejected without running
 * ```
 *
 * References: SPEC-001 §2–§6; ADR-001, ADR-002, ADR-003; kariricode/contract
 * 2.10.0 (Resilience\ManualCircuitBreaker); Fowler, "CircuitBreaker" (2014).
 *
 * @api
 */
final readonly class CircuitBreaker implements ManualCircuitBreaker
{
    /** Epoch of a permit issued while the store is down (FailOpen); never written. */
    public const int UNRECORDED_EPOCH = -1;

    private const int MAX_COMMIT_ATTEMPTS = 16;

    private CircuitStateMachine $machine;

    public function __construct(
        public CircuitName $name,
        public CircuitBreakerConfig $config,
        private CircuitInfrastructure $infrastructure = new CircuitInfrastructure(),
    ) {
        $this->machine = new CircuitStateMachine($config);
    }

    // ── kariricode/contract: CircuitBreaker ──────────────────────────────

    /**
     * Runs $operation when the call is admitted and records its outcome; an
     * exception thrown by the operation is rethrown unchanged.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     *
     * @throws CircuitOpenException 7100, 7101 or 7102 when the call is rejected
     * @throws Throwable            whatever $operation throws, rethrown unchanged
     */
    #[Override]
    public function execute(callable $operation): mixed
    {
        $permit = $this->acquirePermit();

        try {
            $result = $operation();
        } catch (Throwable $error) {
            $this->recordFailure($permit, $error);

            throw $error;
        }

        $this->recordSuccess($permit);

        return $result;
    }

    /**
     * Whether the next call would be rejected. Advisory: it reads the store
     * and never writes, so an Open circuit past its timeout reads as not
     * open here while the stored state still says Open.
     */
    #[Override]
    public function isOpen(): bool
    {
        try {
            $loaded = $this->infrastructure->store->load($this->name);
        } catch (StateStoreException $failure) {
            $this->logStoreFailure(
                level: LogLevel::WARNING,
                message: 'Circuit {circuit}: state unavailable; isOpen() follows the store failure policy.',
                failure: $failure,
            );

            return $this->config->storeFailurePolicy === StoreFailurePolicy::FailClosed;
        }

        return !$this->machine->admit($loaded->snapshot, $this->now())->isGranted;
    }

    // ── kariricode/contract: ManualCircuitBreaker ────────────────────────

    /** A permit, or null when the call is rejected (7100, 7101, 7102); builds no exception for a rejection. */
    #[Override]
    public function tryAcquirePermit(): ?CallPermit
    {
        $outcome = $this->admit();

        return $outcome instanceof CallPermit ? $outcome : null;
    }

    /**
     * The rejection is built here, where it is thrown, so its line is this
     * one (Specification 4.8.1 §8.4, E-074).
     *
     * @throws CircuitOpenException 7100, 7101 or 7102 when the call is rejected
     */
    #[Override]
    public function acquirePermit(): CallPermit
    {
        $outcome = $this->admit();

        if ($outcome instanceof CallPermit) {
            return $outcome;
        }

        if ($outcome instanceof StateStoreException) {
            throw CircuitOpenException::stateUnavailable($this->name->value, $outcome);
        }

        throw $outcome->next->state === CircuitState::HalfOpen
            ? CircuitOpenException::trialsExhausted($this->name->value, $outcome->retryAfterSeconds)
            : CircuitOpenException::circuitOpen($this->name->value, $outcome->retryAfterSeconds);
    }

    /** @throws PermitException 7130 permit of another breaker, 7131 already settled */
    #[Override]
    public function recordSuccess(CallPermitContract $permit): void
    {
        $own = $this->settle($permit);
        $now = $this->now();
        $this->dispatch(new CallSucceeded(circuit: $this->name, durationSeconds: $now - $own->issuedAt, occurredAt: $now));

        $this->persistOutcome(
            $own,
            fn(CircuitSnapshot $current, float $at): CircuitSnapshot => $this->machine->afterSuccess(
                current: $current,
                permitEpoch: $own->epoch,
                now: $at,
            ),
        );
    }

    /** @throws PermitException 7130 permit of another breaker, 7131 already settled */
    #[Override]
    public function recordFailure(CallPermitContract $permit, Throwable $error): void
    {
        $own = $this->settle($permit);
        $isIgnored = $this->config->isIgnored($error);
        $now = $this->now();
        $this->dispatch(new CallFailed(
            circuit: $this->name,
            errorClass: $error::class,
            isIgnored: $isIgnored,
            durationSeconds: $now - $own->issuedAt,
            occurredAt: $now,
        ));

        $this->persistOutcome(
            $own,
            $isIgnored
                ? fn(CircuitSnapshot $current, float $at): CircuitSnapshot => $this->machine->afterIgnoredFailure(
                    current: $current,
                    permitEpoch: $own->epoch,
                    now: $at,
                )
                : fn(CircuitSnapshot $current, float $at): CircuitSnapshot => $this->machine->afterFailure(
                    current: $current,
                    permitEpoch: $own->epoch,
                    now: $at,
                ),
        );
    }

    /**
     * The admitted call did not run: nothing is recorded, and a half-open
     * trial held by the permit becomes free again.
     *
     * @throws PermitException 7130 permit of another breaker, 7131 already settled
     */
    #[Override]
    public function releasePermit(CallPermitContract $permit): void
    {
        $own = $this->settle($permit);

        $this->persistOutcome(
            $own,
            fn(CircuitSnapshot $current, float $at): CircuitSnapshot => $this->machine->release(
                current: $current,
                permitEpoch: $own->epoch,
                now: $at,
            ),
        );
    }

    /** Query paired with the 7130 and 7131 guards (Spec V4.3.3 §8.5): true when settling would succeed. */
    public function canSettle(CallPermitContract $permit): bool
    {
        return $permit instanceof CallPermit && $permit->isIssuedBy($this) && !$permit->isSettled;
    }

    // ── Inspection and operator actions ──────────────────────────────────

    /**
     * Stored snapshot. Time-based moves (Open → HalfOpen) happen on the next
     * admission, so an Open circuit past its timeout still reads as Open.
     *
     * @throws StateStoreException
     */
    public function snapshot(): CircuitSnapshot
    {
        return $this->infrastructure->store->load($this->name)->snapshot;
    }

    /**
     * Forces the circuit Closed (operator action). From Open or HalfOpen the
     * epoch moves on, so outcomes of calls admitted before become stale.
     *
     * @throws StateStoreException
     */
    public function reset(): void
    {
        $this->commit(
            fn(CircuitSnapshot $current, float $now): CircuitSnapshot => $this->machine->reset($current, $now),
        );
    }

    // ── Admission ────────────────────────────────────────────────────────

    /**
     * A permit, or why the call is rejected: the refused admission, or the
     * store failure that the FailClosed policy turns into a rejection. No
     * exception is built here: acquirePermit() builds it where it throws it,
     * and tryAcquirePermit() returns null without one.
     */
    private function admit(): CallPermit|Admission|StateStoreException
    {
        try {
            $admission = $this->commit(
                fn(CircuitSnapshot $current, float $now): Admission => $this->machine->admit($current, $now),
            );
        } catch (StateStoreException $failure) {
            return $this->admitWithoutStore($failure);
        }

        if (!$admission->isGranted) {
            return $this->reject($admission);
        }

        return new CallPermit(circuit: $this->name, epoch: $admission->next->epoch, issuedAt: $this->now(), issuer: $this);
    }

    /** Announces the refused admission and hands it back as the reason of the rejection. */
    private function reject(Admission $admission): Admission
    {
        $this->dispatch(new CallRejected(
            circuit: $this->name,
            state: $admission->next->state,
            retryAfterSeconds: $admission->retryAfterSeconds,
            occurredAt: $this->now(),
        ));

        return $admission;
    }

    /** An unprotected permit (FailOpen), or the store failure as the reason of the rejection (FailClosed). */
    private function admitWithoutStore(StateStoreException $failure): CallPermit|StateStoreException
    {
        if ($this->config->storeFailurePolicy === StoreFailurePolicy::FailClosed) {
            $this->logStoreFailure(
                level: LogLevel::ERROR,
                message: 'Circuit {circuit}: state unavailable, call rejected (FailClosed).',
                failure: $failure,
            );
            $this->dispatch(new CallRejected(circuit: $this->name, state: null, retryAfterSeconds: null, occurredAt: $this->now()));

            return $failure;
        }

        $this->logStoreFailure(
            level: LogLevel::WARNING,
            message: 'Circuit {circuit}: state unavailable, call admitted unprotected (FailOpen).',
            failure: $failure,
        );

        return new CallPermit(circuit: $this->name, epoch: self::UNRECORDED_EPOCH, issuedAt: $this->now(), issuer: $this);
    }

    // ── Compare-and-set loop ─────────────────────────────────────────────

    /**
     * Load → pure decision → compare-and-set, retried while another process
     * wins the race. Only the winner announces the transition.
     *
     * @template TDecision of Admission|CircuitSnapshot
     *
     * @param Closure(CircuitSnapshot, float): TDecision $decide
     *
     * @return TDecision
     *
     * @throws StateStoreException
     */
    private function commit(Closure $decide): Admission|CircuitSnapshot
    {
        $store = $this->infrastructure->store;

        for ($attempt = 1; $attempt <= self::MAX_COMMIT_ATTEMPTS; ++$attempt) {
            $loaded = $store->load($this->name);
            $now = $this->now();
            $decision = $decide($loaded->snapshot, $now);
            $next = self::nextSnapshot($decision);

            if ($next === $loaded->snapshot) {
                return $decision;
            }

            if ($store->compareAndSet(name: $this->name, expectedVersion: $loaded->version, next: $next)) {
                $this->announce(from: $loaded->snapshot, to: $next, now: $now);

                return $decision;
            }
        }

        throw StateStoreException::contentionExceeded($this->name->value, self::MAX_COMMIT_ATTEMPTS);
    }

    private static function nextSnapshot(Admission|CircuitSnapshot $decision): CircuitSnapshot
    {
        return $decision instanceof Admission ? $decision->next : $decision;
    }

    /** @param Closure(CircuitSnapshot, float): CircuitSnapshot $step */
    private function persistOutcome(CallPermit $permit, Closure $step): void
    {
        if ($permit->epoch === self::UNRECORDED_EPOCH) {
            return;
        }

        try {
            $this->commit($step);
        } catch (StateStoreException $failure) {
            $this->logStoreFailure(
                level: LogLevel::WARNING,
                message: 'Circuit {circuit}: outcome not recorded, state store failed.',
                failure: $failure,
            );
        }
    }

    private function settle(CallPermitContract $permit): CallPermit
    {
        if (!$permit instanceof CallPermit || !$permit->isIssuedBy($this)) {
            throw PermitException::foreignPermit($this->name->value);
        }

        $permit->settle();

        return $permit;
    }

    // ── Telemetry ────────────────────────────────────────────────────────

    private function announce(CircuitSnapshot $from, CircuitSnapshot $to, float $now): void
    {
        if ($from->epoch === $to->epoch) {
            return;
        }

        $this->infrastructure->logger->log(
            level: $to->state === CircuitState::Open ? LogLevel::WARNING : LogLevel::INFO,
            message: 'Circuit {circuit}: {from} -> {to}.',
            context: ['circuit' => $this->name->value, 'from' => $from->state->value, 'to' => $to->state->value, 'epoch' => $to->epoch],
        );

        $this->dispatch(match ($to->state) {
            CircuitState::Open => new CircuitOpened(circuit: $this->name, previous: $from->state, epoch: $to->epoch, occurredAt: $now),
            CircuitState::HalfOpen => new CircuitHalfOpened(circuit: $this->name, epoch: $to->epoch, occurredAt: $now),
            CircuitState::Closed => new CircuitClosed(circuit: $this->name, previous: $from->state, epoch: $to->epoch, occurredAt: $now),
        });
    }

    /** PSR-14 lets listener errors reach the emitter; this emitter logs them and moves on. */
    private function dispatch(object $event): void
    {
        $events = $this->infrastructure->events;

        if ($events === null) {
            return;
        }

        try {
            $events->dispatch($event);
        } catch (Throwable $error) {
            $this->infrastructure->logger->error(
                'Circuit {circuit}: listener of {event} failed; circuit state is unaffected.',
                ['circuit' => $this->name->value, 'event' => $event::class, 'exception' => $error],
            );
        }
    }

    private function logStoreFailure(string $level, string $message, StateStoreException $failure): void
    {
        $this->infrastructure->logger->log(
            level: $level,
            message: $message,
            context: ['circuit' => $this->name->value, 'code' => $failure->getCode(), 'exception' => $failure],
        );
    }

    private function now(): float
    {
        return (float) $this->infrastructure->clock->now()->format('U.u');
    }
}
