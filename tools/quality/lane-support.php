<?php

declare(strict_types=1);

/*
 * What the lanes of tools/quality share (ADR-008): a clock that always gives
 * the same instant. The system clock gives a new microsecond on each read,
 * and formatting a different time takes a different number of instructions,
 * which moved the counts by up to 0.4% between runs.
 */

use Psr\Clock\ClockInterface;

final readonly class LaneClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now = new DateTimeImmutable('@1767225600.25')) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
