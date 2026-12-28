<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\ValueObject;

use KaririCode\CircuitBreaker\Exception\ConfigurationException;

/**
 * Identity of one protected dependency ("payment-api", "geo.lookup"):
 * breakers, store keys, log lines and metric labels all refer to it.
 *
 * Preconditions: 1 to 64 characters from [A-Za-z0-9._-], starting with a
 * letter or digit. The alphabet keeps the name safe as a Redis key suffix
 * and a metric label; `\z` rather than `$` rejects a trailing newline.
 * Names come from configuration, never from request data.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $name = CircuitName::of('payment-api');
 *
 * assert($name->value === 'payment-api');
 * assert($name->equals(CircuitName::of('payment-api')));
 * ```
 *
 * References: SPEC-001 §2; PHP manual, "PCRE: Anchors" (`$` also matches
 * before a final newline, `\z` does not).
 *
 * @api
 */
final readonly class CircuitName
{
    private const string PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/';

    private function __construct(
        public string $value,
    ) {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw ConfigurationException::invalidCircuitName();
        }
    }

    /** @throws ConfigurationException 7110 when the name breaks the alphabet or the length */
    public static function of(string $value): self
    {
        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
