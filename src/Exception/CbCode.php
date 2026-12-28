<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;
use Override;

/**
 * The error codes of kariricode/circuit-breaker: block 7100–7199 of the
 * ecosystem registry under the prefix CB, so a log line that starts with
 * `[CB_7110]` names this package and one failure. The layout follows the
 * failure kinds:
 *
 *     7100–7109  call rejected ...... CircuitOpenException  (Runtime, CallNotPermittedException)
 *     7110–7119  configuration ...... ConfigurationException
 *     7120–7129  state store ........ StateStoreException   (Runtime)
 *     7130–7139  permit misuse ...... PermitException       (Validation)
 *     7140–7199  reserved
 *
 * Preconditions: a code is stable API (registry rule 4). A case is never
 * renumbered and a retired value is never reused.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Exception\CbCode;
 *
 * $code = CbCode::CircuitOpen;
 *
 * assert($code->value === 7100 && CbCode::prefix() === 'CB');
 * assert(CbCode::from(7110) === CbCode::InvalidCircuitName);
 * ```
 *
 * References: KaririCode Spec V4.3.3 §8.4; kariricode/exception ErrorCode
 * and CODE-BLOCKS.md; ADR-006.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
enum CbCode: int implements ErrorCode
{
    case CircuitOpen = 7100;
    case TrialsExhausted = 7101;
    case StateUnavailable = 7102;
    case InvalidCircuitName = 7110;
    case InvalidFailureThreshold = 7111;
    case InvalidRecoveryTimeout = 7112;
    case InvalidHalfOpenMaxAttempts = 7113;
    case InvalidIgnoredException = 7114;
    case RegistryCapacityExceeded = 7115;
    case ConflictingConfiguration = 7116;
    case InvalidBinding = 7117;
    case InvalidRegistryCapacity = 7118;
    case InvalidStoreTtl = 7119;
    case StoreUnavailable = 7120;
    case CorruptedSnapshot = 7121;
    case ContentionExceeded = 7122;
    case UnexpectedReply = 7123;
    case ForeignPermit = 7130;
    case AlreadySettled = 7131;

    #[Override]
    public static function prefix(): string
    {
        return 'CB';
    }

    #[Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(7100, 7199);
    }
}
