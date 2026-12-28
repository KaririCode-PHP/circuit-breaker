<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Exception\ErrorCode;
use KaririCode\Exception\ValidationException;
use Throwable;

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
 * failures (ADR-003). The circuit is also typed data, `$circuit`
 * (Specification 4.8.1 §8.4; ADR-008).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Exception\CbCode;
 * use KaririCode\CircuitBreaker\Exception\PermitException;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $breaker = new CircuitBreaker(CircuitName::of('payment-api'), new CircuitBreakerConfig());
 * $permit = $breaker->acquirePermit();
 * $breaker->recordSuccess($permit);
 *
 * try {
 *     $breaker->recordSuccess($permit);   // the outcome is recorded once
 * } catch (PermitException $refused) {
 *     assert($refused->errorCode === CbCode::AlreadySettled);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: kariricode/contract 2.10.0 (ManualCircuitBreaker, settle
 * once); kariricode/exception ValidationException; Spec V4.3.3 §8.1 and
 * §8.5; ADR-006; ADR-008.
 *
 * @api
 */
final class PermitException extends ValidationException
{
    /** The circuit of the breaker the permit was handed to. */
    public private(set) ?string $circuit = null;

    /**
     * @deprecated 5.1.0 Private in 6.0.0: build it through its named constructors (Specification 4.8.1 §8.4; ADR-008).
     */
    public function __construct(ErrorCode $errorCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: $errorCode, message: $message, previous: $previous);
    }

    public static function foreignPermit(string $circuit): self
    {
        $foreign = new self(
            CbCode::ForeignPermit,
            sprintf(
                'Permit was not issued by the breaker of circuit %s; settle it with the breaker that issued it.',
                self::quote($circuit),
            ),
        );
        $foreign->circuit = $circuit;

        return $foreign;
    }

    public static function alreadySettled(string $circuit): self
    {
        $settled = new self(
            CbCode::AlreadySettled,
            sprintf('Permit of circuit %s was already settled; record each outcome exactly once.', self::quote($circuit)),
        );
        $settled->circuit = $circuit;

        return $settled;
    }
}
