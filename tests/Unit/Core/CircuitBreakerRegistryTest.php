<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core;

use Closure;
use DomainException;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\Storage\InMemoryStateStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(CircuitBreakerRegistry::class)]
#[CoversClass(ConfigurationException::class)]
final class CircuitBreakerRegistryTest extends TestCase
{
    #[Test]
    public function returnsOneBreakerPerCircuitName(): void
    {
        $registry = new CircuitBreakerRegistry();

        $payments = $registry->get('payment-api');

        self::assertSame($payments, $registry->get('payment-api'));
        self::assertNotSame($payments, $registry->get('geo-lookup'));
        self::assertSame(['payment-api', 'geo-lookup'], $registry->names());
        self::assertCount(2, $registry);
        self::assertTrue($registry->has('payment-api'));
        self::assertFalse($registry->has('unknown'));
    }

    #[Test]
    public function newBreakersUseTheRegistryDefaults(): void
    {
        $defaults = new CircuitBreakerConfig(failureThreshold: 7);
        $registry = new CircuitBreakerRegistry(defaults: $defaults);

        self::assertSame($defaults, $registry->get('payment-api')->config);
    }

    #[Test]
    public function namesKeepNumericCircuitNamesAsStrings(): void
    {
        $registry = new CircuitBreakerRegistry();
        $registry->get('123');
        $registry->get('payment-api');

        self::assertSame(['123', 'payment-api'], $registry->names());
        self::assertTrue($registry->has('123'));
        self::assertFalse($registry->has('geo-lookup'));
        self::assertCount(2, $registry);
    }

    #[Test]
    public function rejectsInvalidCircuitNames(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(ConfigurationException::INVALID_CIRCUIT_NAME);

        (new CircuitBreakerRegistry())->get("api\n");
    }

    #[Test]
    public function refusesAConflictingConfigurationForAnExistingCircuit(): void
    {
        $registry = new CircuitBreakerRegistry();
        $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 3));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(ConfigurationException::CONFLICTING_CONFIGURATION);

        $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 4));
    }

    #[Test]
    public function acceptsAnEqualConfigurationOrNoneForAnExistingCircuit(): void
    {
        $registry = new CircuitBreakerRegistry();
        $breaker = $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 3));

        self::assertSame($breaker, $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 3)));
        self::assertSame($breaker, $registry->get('payment-api'));
    }

    #[Test]
    public function refusesNewCircuitsBeyondItsCapacity(): void
    {
        $registry = new CircuitBreakerRegistry(capacity: 2);
        $registry->get('a');
        $registry->get('b');

        try {
            $registry->get('c');
            self::fail('The registry must be bounded.');
        } catch (ConfigurationException $full) {
            self::assertSame(ConfigurationException::REGISTRY_CAPACITY_EXCEEDED, $full->getCode());
        }

        self::assertSame(['a', 'b'], $registry->names());
        self::assertTrue($registry->has('a'));
        $registry->get('a');
    }

    /** @return iterable<string, array{int}> */
    public static function invalidCapacities(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'above the maximum' => [4_097];
    }

    #[Test]
    #[DataProvider('invalidCapacities')]
    public function rejectsAnInvalidCapacity(int $capacity): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(ConfigurationException::INVALID_REGISTRY_CAPACITY);

        new CircuitBreakerRegistry(capacity: $capacity);
    }

    #[Test]
    public function breakersKeepTheirStateInTheSharedStore(): void
    {
        $infrastructure = new CircuitInfrastructure(store: new InMemoryStateStore());
        $config = new CircuitBreakerConfig(failureThreshold: 1);
        $first = new CircuitBreakerRegistry($infrastructure);

        try {
            $first->get('payment-api', $config)->execute(self::throwing(new DomainException('down')));
        } catch (DomainException) {
            // Expected: opens the circuit.
        }

        $second = new CircuitBreakerRegistry($infrastructure);
        self::assertTrue($second->get('payment-api', $config)->isOpen());
    }

    #[Test]
    public function capacityBoundsAreInclusive(): void
    {
        $single = new CircuitBreakerRegistry(capacity: 1);
        $single->get('payment-api');

        try {
            $single->get('geo-lookup');
            self::fail('A registry of capacity 1 holds exactly one circuit.');
        } catch (ConfigurationException $full) {
            self::assertSame(ConfigurationException::REGISTRY_CAPACITY_EXCEEDED, $full->getCode());
        }

        self::assertCount(0, new CircuitBreakerRegistry(capacity: 4_096));
    }

    /**
     * Operation that throws $error. Typed as returning mixed: a `fn(): never`
     * would make static analysis treat execute() itself as never returning.
     *
     * @return Closure(): mixed
     */
    private static function throwing(Throwable $error): Closure
    {
        return static fn(): mixed => throw $error;
    }
}
