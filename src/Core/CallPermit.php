<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core;

use KaririCode\CircuitBreaker\Exception\PermitException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\Contract\Resilience\CallPermit as CallPermitContract;

/**
 * Proof that one call was admitted: the caller hands it back exactly once,
 * with the call's outcome, or with a release when the call never ran.
 *
 * Preconditions: settled only through the breaker that issued it
 * (recordSuccess(), recordFailure() or releasePermit()); settle() belongs
 * to that protocol. epoch ties the outcome to the circuit generation that
 * admitted the call; CircuitBreaker::UNRECORDED_EPOCH (-1) marks a permit
 * issued while the store was down under FailOpen, whose outcome is never
 * written.
 *
 * Thread-safety: belongs to one call. $isSettled latches from false to true
 * once and never back, which is what stops an outcome from counting twice.
 *
 * Side effects: none of its own; settling it through the breaker writes
 * circuit state.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $breaker = new CircuitBreaker(CircuitName::of('payment-api'), new CircuitBreakerConfig());
 *
 * $permit = $breaker->acquirePermit();   // for a call that finishes later, such as a promise
 * assert(!$permit->isSettled);
 *
 * $breaker->recordSuccess($permit);
 * assert($permit->isSettled);
 * ```
 *
 * References: kariricode/contract 2.10.0 (Resilience\CallPermit,
 * Resilience\ManualCircuitBreaker); ADR-002 (epochs).
 *
 * @api
 */
final class CallPermit implements CallPermitContract
{
    public private(set) bool $isSettled = false;

    /** @internal issued by CircuitBreaker::acquirePermit() and tryAcquirePermit() */
    public function __construct(
        public readonly CircuitName $circuit,
        public readonly int $epoch,
        public readonly float $issuedAt,
        private readonly CircuitBreaker $issuer,
    ) {}

    public function isIssuedBy(CircuitBreaker $breaker): bool
    {
        return $this->issuer === $breaker;
    }

    /**
     * @internal part of the settle-once protocol of CircuitBreaker
     *
     * @throws PermitException 7131 when the permit was already settled
     */
    public function settle(): void
    {
        if ($this->isSettled) {
            throw PermitException::alreadySettled($this->circuit->value);
        }

        $this->isSettled = true;
    }
}
