<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\ValueObject;

use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

#[CoversClass(CircuitName::class)]
#[CoversClass(ConfigurationException::class)]
final class CircuitNameTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function validNames(): iterable
    {
        yield 'single character' => ['a'];
        yield 'kebab case' => ['payment-api'];
        yield 'dotted' => ['geo.lookup'];
        yield 'snake case with version' => ['v2_orders'];
        yield 'digits only' => ['123'];
        yield 'sixty-four characters' => [str_repeat('a', 64)];
    }

    #[Test]
    #[DataProvider('validNames')]
    public function acceptsNamesFromTheSafeAlphabet(string $value): void
    {
        self::assertSame($value, CircuitName::of($value)->value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'trailing newline' => ["api\n"];
        yield 'leading dash' => ['-api'];
        yield 'leading dot' => ['.api'];
        yield 'space' => ['api key'];
        yield 'slash' => ['api/v1'];
        yield 'colon' => ['api:v1'];
        yield 'non-ASCII' => ['ação'];
        yield 'NUL byte' => ["api\0"];
        yield 'sixty-five characters' => [str_repeat('a', 65)];
    }

    #[Test]
    #[DataProvider('invalidNames')]
    public function rejectsAnythingElse(string $value): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(CbCode::InvalidCircuitName->value);

        CircuitName::of($value);
    }

    #[Test]
    public function errorStatesTheRuleWithoutTheRejectedName(): void
    {
        try {
            CircuitName::of("CANARY-7f3a\n");
            self::fail('Expected the name to be rejected.');
        } catch (ConfigurationException $error) {
            self::assertStringStartsWith('[CB_7110] Circuit name is invalid', $error->getMessage());
            self::assertStringNotContainsString('CANARY-7f3a', $error->getMessage(), 'errata E-047');
        }
    }

    #[Test]
    public function acceptsExactlyTheNamesOfTheSpecifiedAlphabet(): void
    {
        $random = new Randomizer(new Mt19937(7110));
        $safe = 'abcxyzABCXYZ0189._-';
        $mixed = $safe . " /:\n\0\xc3\xa7";
        $accepted = 0;

        for ($sample = 0; $sample < 4_000; ++$sample) {
            $length = $random->getInt(0, 70);
            $value = $length === 0 ? '' : $random->getBytesFromString($random->getInt(0, 1) === 0 ? $safe : $mixed, $length);
            $expected = self::followsTheRule($value);

            try {
                CircuitName::of($value);
                $actual = true;
                ++$accepted;
            } catch (ConfigurationException) {
                $actual = false;
            }

            self::assertSame($expected, $actual, json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: 'unprintable');
        }

        self::assertGreaterThan(100, $accepted, 'The generator must also produce valid names.');
    }

    /** Spec of SPEC-001 §2 written without a regex: 1–64 bytes of [A-Za-z0-9._-], alphanumeric first. */
    private static function followsTheRule(string $value): bool
    {
        $alphanumeric = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

        return $value !== ''
            && strlen($value) <= 64
            && strspn($value, $alphanumeric, 0, 1) === 1
            && strspn($value, $alphanumeric . '._-') === strlen($value);
    }

    #[Test]
    public function equalityIsByValue(): void
    {
        self::assertTrue(CircuitName::of('payment-api')->equals(CircuitName::of('payment-api')));
        self::assertFalse(CircuitName::of('payment-api')->equals(CircuitName::of('geo-lookup')));
    }
}
