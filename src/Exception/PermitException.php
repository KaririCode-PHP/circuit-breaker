<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Contract\Exception\Validation;

/**
 * A permit was handed back in a way the settle-once protocol forbids: to a
 * breaker that did not issue it, or a second time.
 *
 *     7130  foreignPermit   permit issued by another breaker instance
 *     7131  alreadySettled  outcome of this permit already recorded
 *
 * Preconditions: both are defects in the calling code, so they are thrown,
 * not logged; CircuitBreaker::canSettle() is the query to check first
 * (Spec V4.3.3 §8.5). Family Validation: the permit is input the caller
 * supplied and can correct, and retry policies do not retry validation
 * failures (ADR-003).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `$breaker->recordSuccess($permit); $breaker->recordSuccess($permit); // 7131`
 *
 * References: kariricode/contract 2.10.0 (ManualCircuitBreaker, settle
 * once) and 2.11.0 (Exception\Validation); Spec V4.3.3 §8.1 and §8.5.
 */
final class PermitException extends CircuitBreakerException implements Validation
{
    public const int FOREIGN_PERMIT = 7130;

    public const int ALREADY_SETTLED = 7131;

    private function __construct(int $code, string $text)
    {
        parent::__construct(message: self::tagged($code, $text), code: $code);
    }

    public static function foreignPermit(string $circuit): self
    {
        return new self(
            self::FOREIGN_PERMIT,
            sprintf(
                'Permit was not issued by the breaker of circuit %s; settle it with the breaker that issued it.',
                self::quote($circuit),
            ),
        );
    }

    public static function alreadySettled(string $circuit): self
    {
        return new self(
            self::ALREADY_SETTLED,
            sprintf('Permit of circuit %s was already settled; record each outcome exactly once.', self::quote($circuit)),
        );
    }
}
