<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Provider;

use Closure;
use DomainException;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\Event\CircuitOpened;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\Provider\CircuitBreakerServiceProvider;
use KaririCode\CircuitBreaker\Tests\Support\ArrayContainer;
use KaririCode\CircuitBreaker\Tests\Support\FrozenClock;
use KaririCode\CircuitBreaker\Tests\Support\RecordingDispatcher;
use KaririCode\CircuitBreaker\Tests\Support\RecordingLogger;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

#[CoversClass(CircuitBreakerServiceProvider::class)]
#[CoversClass(ConfigurationException::class)]
#[CoversClass(CircuitInfrastructure::class)]
final class CircuitBreakerServiceProviderTest extends TestCase
{
    #[Test]
    public function registersTheRegistryAsALazySingleton(): void
    {
        $container = new ArrayContainer();
        $container->instance(StateStore::class, new InMemoryStateStore());
        $provider = new CircuitBreakerServiceProvider();

        $provider->register($container);
        $provider->boot();
        self::assertSame(0, $container->factoryCalls);

        $registry = $container->get(CircuitBreakerRegistry::class);
        self::assertInstanceOf(CircuitBreakerRegistry::class, $registry);
        self::assertSame($registry, $container->get(CircuitBreakerRegistry::class));
        self::assertSame(1, $container->factoryCalls);
    }

    #[Test]
    public function wiresTheBoundStoreClockDispatcherAndLogger(): void
    {
        $store = new InMemoryStateStore();
        $events = new RecordingDispatcher();
        $logger = new RecordingLogger();
        $container = new ArrayContainer();
        $container->instance(StateStore::class, $store);
        $container->instance(ClockInterface::class, new FrozenClock());
        $container->instance(EventDispatcherInterface::class, $events);
        $container->instance(LoggerInterface::class, $logger);
        (new CircuitBreakerServiceProvider())->register($container);

        $registry = $container->get(CircuitBreakerRegistry::class);
        self::assertInstanceOf(CircuitBreakerRegistry::class, $registry);
        $breaker = $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 1));

        try {
            $breaker->execute(self::throwing(new DomainException('down')));
        } catch (DomainException) {
            // Expected: opens the circuit.
        }

        $stored = $store->load(CircuitName::of('payment-api'));
        self::assertSame(CircuitState::Open, $stored->snapshot->state);
        self::assertSame(FrozenClock::EPOCH, $stored->snapshot->changedAt);
        self::assertCount(1, $events->ofType(CircuitOpened::class));
        self::assertTrue($logger->has('warning', '{from} -> {to}'));
        self::assertFalse($logger->has('warning', 'No StateStore bound'));
    }

    #[Test]
    public function missingStoreFallsBackToProcessLocalStateWithAWarning(): void
    {
        $logger = new RecordingLogger();
        $container = new ArrayContainer();
        $container->instance(LoggerInterface::class, $logger);
        (new CircuitBreakerServiceProvider())->register($container);

        $registry = $container->get(CircuitBreakerRegistry::class);

        self::assertInstanceOf(CircuitBreakerRegistry::class, $registry);
        self::assertTrue($logger->has('warning', 'No StateStore bound'));
        self::assertFalse($registry->get('payment-api')->isOpen());
    }

    #[Test]
    public function entryOfTheWrongTypeFailsWith7117(): void
    {
        $container = new ArrayContainer();
        $container->instance(StateStore::class, new stdClass());
        (new CircuitBreakerServiceProvider())->register($container);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(CbCode::InvalidBinding->value);

        $container->get(CircuitBreakerRegistry::class);
    }

    #[Test]
    public function appliesTheProviderDefaultsAndCapacity(): void
    {
        $container = new ArrayContainer();
        $container->instance(StateStore::class, new InMemoryStateStore());
        (new CircuitBreakerServiceProvider(new CircuitBreakerConfig(failureThreshold: 7), capacity: 1))->register($container);

        $registry = $container->get(CircuitBreakerRegistry::class);
        self::assertInstanceOf(CircuitBreakerRegistry::class, $registry);
        self::assertSame(7, $registry->get('payment-api')->config->failureThreshold);

        $this->expectExceptionCode(CbCode::RegistryCapacityExceeded->value);
        $registry->get('geo-lookup');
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
