<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Configuration;

use InvalidArgumentException;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Enum\StoreFailurePolicy;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(CircuitBreakerConfig::class)]
#[CoversClass(ConfigurationException::class)]
final class CircuitBreakerConfigTest extends TestCase
{
    #[Test]
    public function defaultsAreValid(): void
    {
        $config = new CircuitBreakerConfig();

        self::assertSame(5, $config->failureThreshold);
        self::assertSame(30.0, $config->recoveryTimeout);
        self::assertSame(1, $config->halfOpenMaxAttempts);
        self::assertSame([], $config->ignoredExceptions);
        self::assertSame(StoreFailurePolicy::FailOpen, $config->storeFailurePolicy);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidThresholds(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-3];
    }

    #[Test]
    #[DataProvider('invalidThresholds')]
    public function rejectsAFailureThresholdBelowOne(int $threshold): void
    {
        $this->expectExceptionCode(CbCode::InvalidFailureThreshold->value);

        new CircuitBreakerConfig(failureThreshold: $threshold);
    }

    /** @return iterable<string, array{int, float, int}> */
    public static function boundaryValues(): iterable
    {
        yield 'smallest values' => [1, 0.001, 1];
        yield 'largest values' => [1_000_000, 86_400.0, 1_000];
    }

    #[Test]
    #[DataProvider('boundaryValues')]
    public function acceptsTheBoundariesOfEveryRange(int $threshold, float $timeout, int $attempts): void
    {
        $config = new CircuitBreakerConfig(failureThreshold: $threshold, recoveryTimeout: $timeout, halfOpenMaxAttempts: $attempts);

        self::assertSame([$threshold, $timeout, $attempts], [$config->failureThreshold, $config->recoveryTimeout, $config->halfOpenMaxAttempts]);
    }

    /** @param list<string> $ignored */
    private static function config(
        int $threshold = 3,
        float $timeout = 10.0,
        int $attempts = 2,
        array $ignored = [LogicException::class],
        StoreFailurePolicy $policy = StoreFailurePolicy::FailClosed,
    ): CircuitBreakerConfig {
        return new CircuitBreakerConfig(
            failureThreshold: $threshold,
            recoveryTimeout: $timeout,
            halfOpenMaxAttempts: $attempts,
            ignoredExceptions: $ignored,
            storeFailurePolicy: $policy,
        );
    }

    /** @return iterable<string, array{float}> */
    public static function invalidRecoveryTimeouts(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'above one day' => [86_400.5];
        yield 'infinite' => [INF];
        yield 'not a number' => [NAN];
    }

    #[Test]
    #[DataProvider('invalidRecoveryTimeouts')]
    public function rejectsARecoveryTimeoutOutsideItsRange(float $seconds): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(CbCode::InvalidRecoveryTimeout->value);

        new CircuitBreakerConfig(recoveryTimeout: $seconds);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidHalfOpenAttempts(): iterable
    {
        yield 'zero' => [0];
        yield 'above the maximum' => [1_001];
    }

    #[Test]
    #[DataProvider('invalidHalfOpenAttempts')]
    public function rejectsHalfOpenAttemptsOutsideTheirRange(int $attempts): void
    {
        $this->expectExceptionCode(CbCode::InvalidHalfOpenMaxAttempts->value);

        new CircuitBreakerConfig(halfOpenMaxAttempts: $attempts);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidIgnoredEntries(): iterable
    {
        yield 'not a Throwable' => [stdClass::class];
        yield 'unknown class' => ['No\\Such\\Failure'];
        yield 'not a string' => [42];
    }

    #[Test]
    #[DataProvider('invalidIgnoredEntries')]
    public function rejectsIgnoredEntriesThatAreNotThrowableClasses(mixed $entry): void
    {
        $this->expectExceptionCode(CbCode::InvalidIgnoredException->value);

        /** @phpstan-ignore argument.type */
        new CircuitBreakerConfig(ignoredExceptions: [$entry]);
    }

    #[Test]
    public function matchesIgnoredExceptionsBySubtype(): void
    {
        $config = new CircuitBreakerConfig(ignoredExceptions: [LogicException::class]);

        self::assertTrue($config->isIgnored(new InvalidArgumentException('bad input')));
        self::assertFalse($config->isIgnored(new RuntimeException('upstream down')));
    }

    #[Test]
    public function equalityComparesEveryField(): void
    {
        $base = self::config();

        self::assertTrue($base->equals(self::config()));
        self::assertFalse($base->equals(self::config(threshold: 4)));
        self::assertFalse($base->equals(self::config(timeout: 11.0)));
        self::assertFalse($base->equals(self::config(attempts: 1)));
        self::assertFalse($base->equals(self::config(ignored: [])));
        self::assertFalse($base->equals(self::config(policy: StoreFailurePolicy::FailOpen)));
    }

    #[Test]
    public function messagesStateTheRuleWithoutTheRejectedValue(): void
    {
        try {
            new CircuitBreakerConfig(ignoredExceptions: [LogicException::class, "CANARY-7f3a\nClass"]);
            self::fail('Expected a configuration error.');
        } catch (ConfigurationException $error) {
            self::assertSame('[CB_7114] Ignored exception at position 1 is not the name of a Throwable class.', $error->getMessage());
        }
    }
}
