<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Exception;

use RuntimeException;

/**
 * Root of every exception thrown by kariricode/circuit-breaker. Each
 * concrete exception also implements exactly one exception family of
 * kariricode/contract, so an edge maps failures without knowing this
 * package:
 *
 *     7100–7109  call rejected ..... CircuitOpenException    Runtime (CallNotPermittedException)
 *     7110–7119  configuration ..... ConfigurationException  Configuration
 *     7120–7129  state store ....... StateStoreException     Runtime
 *     7130–7139  permit misuse ..... PermitException         Validation
 *     7140–7199  reserved
 *
 * Preconditions: codes come from 7100–7199, the range the ecosystem map
 * assigns to CircuitBreaker. Messages start with the code (`[CB_7110]`),
 * quote identifiers with json_encode() and never repeat a rejected value
 * (errata E-047). Codes are stable API; message wording is not.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `catch (CircuitBreakerException $e) { $logger->error($e->getMessage(), ['code' => $e->getCode()]); }`
 *
 * References: Spec V4.3.3 §8.4 and errata E-047; kariricode/contract
 * 2.11.0 (Exception families); SPEC-001 §7.
 */
abstract class CircuitBreakerException extends RuntimeException
{
    private const int QUOTE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** `[CB_7110] text`: the code stays greppable in logs, as RL_83xx and TM_70xx do. */
    protected static function tagged(int $code, string $text): string
    {
        return sprintf('[CB_%d] %s', $code, $text);
    }

    /** JSON string literal of an identifier: `api` followed by a newline becomes `"api\n"`. */
    protected static function quote(string $value): string
    {
        return json_encode($value, self::QUOTE_FLAGS);
    }
}
