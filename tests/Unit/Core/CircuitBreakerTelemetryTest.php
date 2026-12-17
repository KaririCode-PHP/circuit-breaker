<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core;

use DomainException;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\CircuitBreaker;
use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\Event\CallFailed;
use KaririCode\CircuitBreaker\Event\CallSucceeded;
use KaririCode\CircuitBreaker\Event\CircuitOpened;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\Tests\Support\FrozenClock;
use KaririCode\CircuitBreaker\Tests\Support\RecordingDispatcher;
use KaririCode\CircuitBreaker\Tests\Support\RecordingLogger;
use KaririCode\CircuitBreaker\Tests\Support\UnavailableStateStore;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What logs and events carry, so dashboards and alerts can rely on it
 * (ADR-003, SPEC-001 §6).
 */
#[CoversClass(CircuitBreaker::class)]
final class CircuitBreakerTelemetryTest extends TestCase
{
    private FrozenClock $clock;

    private RecordingDispatcher $events;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
        $this->events = new RecordingDispatcher();
        $this->logger = new RecordingLogger();
    }

    #[Test]
    public function transitionsAreLoggedWithTheirFullContext(): void
    {
        $breaker = $this->breaker();
        $breaker->recordFailure($breaker->acquirePermit(), new DomainException('upstream down'));

        $opened = $this->logger->first('warning', '{from} -> {to}');
        self::assertNotNull($opened);
        self::assertSame('Circuit {circuit}: {from} -> {to}.', $opened['message']);
        self::assertSame(['circuit' => 'payment-api', 'from' => 'closed', 'to' => 'open', 'epoch' => 1], $opened['context']);

        $this->clock->advance(30.0);
        $breaker->acquirePermit();

        $halfOpened = $this->logger->first('info', '{from} -> {to}');
        self::assertNotNull($halfOpened);
        self::assertSame(['circuit' => 'payment-api', 'from' => 'open', 'to' => 'half_open', 'epoch' => 2], $halfOpened['context']);
    }

    #[Test]
    public function callEventsMeasureTheTimeFromPermitToOutcome(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 3));

        $failed = $breaker->acquirePermit();
        $this->clock->advance(2.5);
        $breaker->recordFailure($failed, new DomainException('slow failure'));

        $succeeded = $breaker->acquirePermit();
        $this->clock->advance(0.25);
        $breaker->recordSuccess($succeeded);

        self::assertSame(2.5, $this->events->ofType(CallFailed::class)[0]->durationSeconds);
        self::assertSame(0.25, $this->events->ofType(CallSucceeded::class)[0]->durationSeconds);
    }

    #[Test]
    public function storeFailuresAreLoggedWithTheCircuitTheCodeAndTheCause(): void
    {
        $breaker = $this->breaker(store: new UnavailableStateStore());

        self::assertFalse($breaker->isOpen(), 'FailOpen: the next call would run.');

        $record = $this->logger->first('warning', 'isOpen() follows the store failure policy');
        self::assertNotNull($record);
        self::assertSame(['circuit', 'code', 'exception'], array_keys($record['context']));
        self::assertSame('payment-api', $record['context']['circuit']);
        self::assertSame(CbCode::StoreUnavailable->value, $record['context']['code']);
        self::assertInstanceOf(StateStoreException::class, $record['context']['exception']);
    }

    #[Test]
    public function aFailingListenerIsLoggedWithTheEventAndTheError(): void
    {
        $error = new RuntimeException('listener broke');
        $this->events->failOn(CircuitOpened::class, $error);
        $breaker = $this->breaker();

        $breaker->recordFailure($breaker->acquirePermit(), new DomainException('upstream down'));

        $record = $this->logger->first('error', 'listener');
        self::assertNotNull($record);
        self::assertSame(['circuit' => 'payment-api', 'event' => CircuitOpened::class, 'exception' => $error], $record['context']);
    }

    #[Test]
    public function withoutADispatcherNothingIsPublishedAndNothingFails(): void
    {
        $breaker = new CircuitBreaker(
            name: CircuitName::of('payment-api'),
            config: new CircuitBreakerConfig(failureThreshold: 1),
            infrastructure: new CircuitInfrastructure(store: new InMemoryStateStore(), clock: $this->clock, events: null, logger: $this->logger),
        );

        $breaker->recordFailure($breaker->acquirePermit(), new DomainException('upstream down'));

        self::assertTrue($breaker->isOpen());
        self::assertFalse($this->logger->has('error', 'listener'), 'A missing dispatcher is not a failing listener.');
    }

    private function breaker(
        CircuitBreakerConfig $config = new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 30.0),
        ?StateStore $store = null,
    ): CircuitBreaker {
        return new CircuitBreaker(
            name: CircuitName::of('payment-api'),
            config: $config,
            infrastructure: new CircuitInfrastructure(
                store: $store ?? new InMemoryStateStore(),
                clock: $this->clock,
                events: $this->events,
                logger: $this->logger,
            ),
        );
    }
}
