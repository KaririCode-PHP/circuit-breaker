<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Conformance;

use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\Exception\ErrorCodeTable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CbCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-006).
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function cbCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(CbCode::class);

        self::assertSame('CB', $table->prefix);
        self::assertSame([7100, 7199], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $rows = array_values(array_filter(
            file(self::REGISTRY, FILE_IGNORE_NEW_LINES) ?: [],
            static fn(string $line): bool => str_contains($line, '| kariricode/circuit-breaker |'),
        ));

        self::assertCount(1, $rows, 'one block for kariricode/circuit-breaker');
        self::assertMatchesRegularExpression('/\A\| 7100–7199 \| CB \| kariricode\/circuit-breaker \| (released|claimed) \|/u', $rows[0]);
    }

    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'rejections' => [7100, 7109],
            'configuration' => [7110, 7119],
            'state store' => [7120, 7129],
            'permits' => [7130, 7139],
        ];

        foreach (CbCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }
    }
}
