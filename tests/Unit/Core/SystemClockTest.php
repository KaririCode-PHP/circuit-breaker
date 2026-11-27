<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core;

use KaririCode\CircuitBreaker\Core\SystemClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SystemClock::class)]
final class SystemClockTest extends TestCase
{
    #[Test]
    public function readsTheWallClockInUtc(): void
    {
        $before = microtime(true);
        $now = (new SystemClock())->now();
        $after = microtime(true);

        self::assertSame('UTC', $now->getTimezone()->getName());
        self::assertGreaterThanOrEqual(floor($before), (float) $now->format('U.u'));
        self::assertLessThanOrEqual($after + 0.001, (float) $now->format('U.u'));
    }
}
