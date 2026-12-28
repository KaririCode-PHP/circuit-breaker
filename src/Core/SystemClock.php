<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use Psr\Clock\ClockInterface;

/**
 * Wall-clock time for breakers in production, in UTC; tests and
 * simulations inject a frozen PSR-20 clock instead of sleeping.
 *
 * Preconditions: breakers compare times taken on different hosts, so the
 * hosts sharing a store should keep their clocks synchronized (NTP); skew
 * shifts recovery timeouts by its size (ADR-001).
 *
 * Thread-safety: stateless.
 *
 * Side effects: reads the system clock.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Core\SystemClock;
 *
 * $now = (new SystemClock())->now();
 *
 * assert($now->getTimezone()->getName() === 'UTC');
 * ```
 *
 * References: PHP-FIG PSR-20 (Clock).
 *
 * @api
 */
final readonly class SystemClock implements ClockInterface
{
    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
