<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * PSR-3 logger that keeps every record for assertions.
 *
 * Example: `self::assertTrue($logger->has('warning', 'FailOpen'));`
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public private(set) array $records = [];

    /** @param array<mixed> $context */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => is_string($level) ? $level : get_debug_type($level), 'message' => (string) $message, 'context' => $context];
    }

    public function has(string $level, string $fragment): bool
    {
        return $this->first($level, $fragment) !== null;
    }

    /** @return array{level: string, message: string, context: array<mixed>}|null */
    public function first(string $level, string $fragment): ?array
    {
        foreach ($this->records as $record) {
            if ($record['level'] === $level && str_contains($record['message'], $fragment)) {
                return $record;
            }
        }

        return null;
    }
}
