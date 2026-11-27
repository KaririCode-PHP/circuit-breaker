<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Psr\Clock\ClockInterface;

/**
 * PSR-20 clock that only moves when a test says so.
 *
 * Example: `$clock->advance(30.0);`
 */
final class FrozenClock implements ClockInterface
{
    public const float EPOCH = 1_767_225_600.0;

    public function __construct(
        private float $timestamp = self::EPOCH,
    ) {}

    public function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $this->timestamp), new DateTimeZone('UTC'))
            ?: throw new LogicException('Unrepresentable timestamp.');
    }

    public function advance(float $seconds): void
    {
        $this->timestamp += $seconds;
    }

    public function timestamp(): float
    {
        return $this->timestamp;
    }
}
