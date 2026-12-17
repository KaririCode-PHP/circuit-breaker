<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core;

use Closure;
use DomainException;
use InvalidArgumentException;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\CallPermit;
use KaririCode\CircuitBreaker\Core\CircuitBreaker;
use KaririCode\CircuitBreaker\Core\CircuitStateMachine;
use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\Enum\StoreFailurePolicy;
use KaririCode\CircuitBreaker\Event\CallFailed;
use KaririCode\CircuitBreaker\Event\CallRejected;
use KaririCode\CircuitBreaker\Event\CallSucceeded;
use KaririCode\CircuitBreaker\Event\CircuitClosed;
use KaririCode\CircuitBreaker\Event\CircuitHalfOpened;
use KaririCode\CircuitBreaker\Event\CircuitOpened;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\CircuitOpenException;
use KaririCode\CircuitBreaker\Exception\PermitException;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\Tests\Support\FrozenClock;
use KaririCode\CircuitBreaker\Tests\Support\RecordingDispatcher;
use KaririCode\CircuitBreaker\Tests\Support\RecordingLogger;
use KaririCode\CircuitBreaker\Tests\Support\UnavailableStateStore;
use KaririCode\CircuitBreaker\ValueObject\Admission;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Resilience\CallNotPermittedException;
use KaririCode\Contract\Resilience\CallPermit as CallPermitContract;
use KaririCode\Contract\Resilience\ManualCircuitBreaker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[CoversClass(CircuitBreaker::class)]
#[CoversClass(CircuitStateMachine::class)]
#[CoversClass(CallPermit::class)]
#[CoversClass(CircuitSnapshot::class)]
#[CoversClass(Admission::class)]
#[CoversClass(VersionedSnapshot::class)]
#[CoversClass(CircuitOpenException::class)]
#[CoversClass(PermitException::class)]
#[CoversClass(StateStoreException::class)]
#[CoversClass(CallFailed::class)]
#[CoversClass(CallRejected::class)]
#[CoversClass(CallSucceeded::class)]
#[CoversClass(CircuitClosed::class)]
#[CoversClass(CircuitHalfOpened::class)]
#[CoversClass(CircuitOpened::class)]
final class CircuitBreakerTest extends TestCase
{
    private const string CIRCUIT = 'payment-api';

    private FrozenClock $clock;

    private InMemoryStateStore $store;

    private RecordingDispatcher $events;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
        $this->store = new InMemoryStateStore();
        $this->events = new RecordingDispatcher();
        $this->logger = new RecordingLogger();
    }

    // ── Closed ───────────────────────────────────────────────────────────

    #[Test]
    public function opensAfterConsecutiveFailuresAndRejectsWithoutRunningTheCall(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 2, recoveryTimeout: 30.0));
        self::failTimes($breaker, 2);
        $ran = false;

        $rejected = self::rejectionOf(static function () use ($breaker, &$ran): void {
            $breaker->execute(static function () use (&$ran): void {
                $ran = true;
            });
        });

        self::assertFalse($ran);
        self::assertInstanceOf(CallNotPermittedException::class, $rejected);
        self::assertSame(CbCode::CircuitOpen->value, $rejected->getCode());
        self::assertSame(30, $rejected->retryAfterSeconds);
        self::assertSame(self::CIRCUIT, $rejected->circuit);
        self::assertSame(CircuitState::Open, $breaker->snapshot()->state);
        self::assertSame(1, $breaker->snapshot()->epoch);
        self::assertCount(1, $this->events->ofType(CircuitOpened::class));
        self::assertSame(CircuitState::Closed, $this->events->ofType(CircuitOpened::class)[0]->previous);
        self::assertCount(1, $this->events->ofType(CallRejected::class));
    }

    #[Test]
    public function successResetsTheConsecutiveFailureCount(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 3));
        self::failTimes($breaker, 2);
        self::assertSame(2, $breaker->snapshot()->consecutiveFailures);

        self::assertSame('charged', $breaker->execute(static fn(): string => 'charged'));
        self::assertSame(0, $breaker->snapshot()->consecutiveFailures);

        self::failTimes($breaker, 2);
        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
        self::assertSame([], $this->events->ofType(CircuitOpened::class));
    }

    #[Test]
    public function successOnAHealthyCircuitReturnsTheResultWithoutWriting(): void
    {
        $breaker = $this->breaker();
        $clock = $this->clock;

        $result = $breaker->execute(static function () use ($clock): string {
            $clock->advance(0.25);

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(0, $this->store->load(CircuitName::of(self::CIRCUIT))->version);
        $succeeded = $this->events->ofType(CallSucceeded::class);
        self::assertCount(1, $succeeded);
        self::assertEqualsWithDelta(0.25, $succeeded[0]->durationSeconds, 1e-6);
    }

    // ── Half-open ────────────────────────────────────────────────────────

    #[Test]
    public function halfOpenAdmitsOnlyTheConfiguredNumberOfTrials(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 30.0, halfOpenMaxAttempts: 2));
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);

        $breaker->acquirePermit();
        $breaker->acquirePermit();
        $rejected = self::rejectionOf(static fn(): CallPermit => $breaker->acquirePermit());

        self::assertSame(CbCode::TrialsExhausted->value, $rejected->getCode());
        self::assertSame(30, $rejected->retryAfterSeconds);
        self::assertSame(CircuitState::HalfOpen, $breaker->snapshot()->state);
        self::assertSame(2, $breaker->snapshot()->trialPermits);
        self::assertCount(1, $this->events->ofType(CircuitHalfOpened::class));
    }

    #[Test]
    public function closesOnlyWhenEveryTrialSucceeds(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 30.0, halfOpenMaxAttempts: 2));
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $first = $breaker->acquirePermit();
        $second = $breaker->acquirePermit();

        $breaker->recordSuccess($first);
        self::assertSame(CircuitState::HalfOpen, $breaker->snapshot()->state);
        self::assertSame(1, $breaker->snapshot()->trialSuccesses);

        $breaker->recordSuccess($second);
        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
        self::assertSame(3, $breaker->snapshot()->epoch);
        $closed = $this->events->ofType(CircuitClosed::class);
        self::assertCount(1, $closed);
        self::assertSame(CircuitState::HalfOpen, $closed[0]->previous);
        self::assertSame('ok', $breaker->execute(static fn(): string => 'ok'));
    }

    #[Test]
    public function anyTrialFailureReopensTheCircuit(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 30.0, halfOpenMaxAttempts: 2));
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $first = $breaker->acquirePermit();
        $second = $breaker->acquirePermit();

        $breaker->recordFailure($first, new DomainException('still down'));
        $breaker->recordSuccess($second);

        self::assertSame(CircuitState::Open, $breaker->snapshot()->state);
        self::assertSame(3, $breaker->snapshot()->epoch);
        $opened = $this->events->ofType(CircuitOpened::class);
        self::assertCount(2, $opened);
        self::assertSame(CircuitState::HalfOpen, $opened[1]->previous);
    }

    #[Test]
    public function lateTrialResultAfterTheWindowLapsedReopensInsteadOfClosing(): void
    {
        $breaker = $this->breaker();
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $trial = $breaker->acquirePermit();
        $this->clock->advance(30.5);

        $breaker->recordSuccess($trial);

        self::assertSame(CircuitState::Open, $breaker->snapshot()->state);
        self::assertSame([], $this->events->ofType(CircuitClosed::class));
        self::assertCount(2, $this->events->ofType(CircuitOpened::class));
    }

    #[Test]
    public function nextCallClosesALapsedWindowAndTheLateResultTurnsStale(): void
    {
        $breaker = $this->breaker();
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $trial = $breaker->acquirePermit();
        $this->clock->advance(30.5);

        $rejected = self::rejectionOf(static fn(): CallPermit => $breaker->acquirePermit());
        self::assertSame(CbCode::CircuitOpen->value, $rejected->getCode());
        self::assertSame(30, $rejected->retryAfterSeconds);
        self::assertSame(3, $breaker->snapshot()->epoch);

        $breaker->recordSuccess($trial);

        self::assertSame(CircuitState::Open, $breaker->snapshot()->state);
        self::assertSame(3, $breaker->snapshot()->epoch);
    }

    #[Test]
    public function ignoredExceptionNeitherCountsNorConsumesATrial(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(
            failureThreshold: 1,
            recoveryTimeout: 30.0,
            ignoredExceptions: [InvalidArgumentException::class],
        ));

        try {
            $breaker->execute(self::throwing(new InvalidArgumentException('bad input')));
            self::fail('The ignored exception must be rethrown.');
        } catch (InvalidArgumentException) {
            self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
        }
        self::assertSame(0, $breaker->snapshot()->consecutiveFailures);

        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $trial = $breaker->acquirePermit();
        $breaker->recordFailure($trial, new InvalidArgumentException('bad input'));
        self::assertSame(CircuitState::HalfOpen, $breaker->snapshot()->state);
        self::assertSame(0, $breaker->snapshot()->trialPermits);

        $breaker->recordSuccess($breaker->acquirePermit());
        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);

        $ignored = array_values(array_filter(
            $this->events->ofType(CallFailed::class),
            static fn(CallFailed $event): bool => $event->isIgnored,
        ));
        self::assertCount(2, $ignored);
        self::assertSame(InvalidArgumentException::class, $ignored[0]->errorClass);
    }

    /** ADR-007: the dependency answered "not found"; it is not failing. */
    #[Test]
    public function aClientFaultOfTheDependencyDoesNotOpenTheCircuit(): void
    {
        $breaker = $this->breaker();
        $notFound = new class ('order 42') extends \RuntimeException implements NotFound {};

        for ($call = 0; $call < 3; ++$call) {
            try {
                $breaker->execute(self::throwing($notFound));
            } catch (\RuntimeException $caught) {
                self::assertSame($notFound, $caught);
            }
        }

        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
        self::assertSame(0, $breaker->snapshot()->consecutiveFailures);
        self::assertTrue($this->events->ofType(CallFailed::class)[0]->isIgnored);
    }

    // ── Manual permits (kariricode/contract ManualCircuitBreaker) ────────

    #[Test]
    public function implementsTheManualCircuitBreakerOfTheContract(): void
    {
        self::assertInstanceOf(ManualCircuitBreaker::class, $this->breaker());
    }

    #[Test]
    public function tryAcquirePermitReturnsNullWhereAcquirePermitThrows(): void
    {
        $breaker = $this->breaker();
        $permit = $breaker->tryAcquirePermit();
        self::assertInstanceOf(CallPermit::class, $permit);
        $breaker->recordFailure($permit, new DomainException('down'));

        self::assertNull($breaker->tryAcquirePermit());
        $rejected = $this->events->ofType(CallRejected::class);
        self::assertCount(1, $rejected);
        self::assertSame(CircuitState::Open, $rejected[0]->state);
        self::assertSame(30, $rejected[0]->retryAfterSeconds);

        $this->clock->advance(30.0);
        self::assertInstanceOf(CallPermit::class, $breaker->tryAcquirePermit());
        self::assertNull($breaker->tryAcquirePermit(), 'The only trial permit is in flight.');
        self::assertSame(CircuitState::HalfOpen, $this->events->ofType(CallRejected::class)[1]->state);
    }

    #[Test]
    #[Group('fail-closed')]
    public function tryAcquirePermitReturnsNullWhileTheStoreIsDownUnderFailClosed(): void
    {
        $breaker = $this->breaker(
            new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailClosed),
            new UnavailableStateStore(),
        );

        self::assertNull($breaker->tryAcquirePermit());
        self::assertNull($this->events->ofType(CallRejected::class)[0]->state);
        self::assertTrue($this->logger->has('error', 'FailClosed'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function corruptedStateRejectsTheCallUnderFailClosed(): void
    {
        $corrupted = new class implements StateStore {
            public function load(CircuitName $name): VersionedSnapshot
            {
                throw StateStoreException::corruptedSnapshot($name->value, 'unknown state');
            }

            public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
            {
                throw new RuntimeException('A rejected call must never write.');
            }
        };
        $breaker = $this->breaker(new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailClosed), $corrupted);

        $rejected = self::rejectionOf(static fn(): CallPermit => $breaker->acquirePermit());

        self::assertSame(CbCode::StateUnavailable->value, $rejected->getCode());
        self::assertSame(CbCode::CorruptedSnapshot->value, $rejected->getPrevious()?->getCode());
    }

    #[Test]
    public function releasingATrialPermitFreesItsSlot(): void
    {
        $breaker = $this->breaker();
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $trial = $breaker->acquirePermit();
        self::assertNull($breaker->tryAcquirePermit());

        $breaker->releasePermit($trial);

        self::assertSame(CircuitState::HalfOpen, $breaker->snapshot()->state);
        self::assertSame(0, $breaker->snapshot()->trialPermits);
        $breaker->recordSuccess($breaker->acquirePermit());
        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
    }

    #[Test]
    public function releasingRecordsNoOutcome(): void
    {
        $breaker = $this->breaker(new CircuitBreakerConfig(failureThreshold: 3));
        self::failTimes($breaker, 2);
        $version = $this->store->load(CircuitName::of(self::CIRCUIT))->version;
        $events = count($this->events->events);

        $breaker->releasePermit($breaker->acquirePermit());

        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
        self::assertSame(2, $breaker->snapshot()->consecutiveFailures);
        self::assertSame($version, $this->store->load(CircuitName::of(self::CIRCUIT))->version);
        self::assertCount($events, $this->events->events);
    }

    #[Test]
    public function releasingAStaleOrLapsedTrialChangesNothing(): void
    {
        $breaker = $this->breaker();
        $stale = $breaker->acquirePermit();
        self::failTimes($breaker, 1);
        $this->clock->advance(30.0);
        $lapsed = $breaker->acquirePermit();
        $this->clock->advance(30.5);
        $version = $this->store->load(CircuitName::of(self::CIRCUIT))->version;

        $breaker->releasePermit($stale);
        $breaker->releasePermit($lapsed);

        self::assertSame($version, $this->store->load(CircuitName::of(self::CIRCUIT))->version);
        self::assertSame(CircuitState::HalfOpen, $breaker->snapshot()->state);
        self::assertSame(1, $breaker->snapshot()->trialPermits);
    }

    #[Test]
    public function releasingFollowsTheSettleOnceProtocol(): void
    {
        $breaker = $this->breaker();
        $permit = $breaker->acquirePermit();
        $foreign = $this->breaker(name: 'geo-lookup')->acquirePermit();
        $breaker->releasePermit($permit);

        $again = self::permitErrorOf(static function () use ($breaker, $permit): void {
            $breaker->releasePermit($permit);
        });
        $recordAfterRelease = self::permitErrorOf(static function () use ($breaker, $permit): void {
            $breaker->recordSuccess($permit);
        });
        $wrongBreaker = self::permitErrorOf(static function () use ($breaker, $foreign): void {
            $breaker->releasePermit($foreign);
        });

        self::assertSame(CbCode::AlreadySettled->value, $again->getCode());
        self::assertSame(CbCode::AlreadySettled->value, $recordAfterRelease->getCode());
        self::assertSame(CbCode::ForeignPermit->value, $wrongBreaker->getCode());
        self::assertFalse($foreign->isSettled);
    }

    #[Test]
    public function canSettleTellsWhetherSettlingWouldSucceed(): void
    {
        $breaker = $this->breaker();
        $permit = $breaker->acquirePermit();

        self::assertTrue($breaker->canSettle($permit));
        self::assertFalse($this->breaker()->canSettle($permit), 'Another instance, even for the same circuit.');
        self::assertFalse($breaker->canSettle(new class implements CallPermitContract {}));

        $breaker->recordSuccess($permit);
        self::assertFalse($breaker->canSettle($permit));
    }

    // ── Epochs and permits ───────────────────────────────────────────────

    #[Test]
    public function outcomeAdmittedUnderAnOlderEpochNeverMovesTheState(): void
    {
        $breaker = $this->breaker();
        $opener = $breaker->acquirePermit();
        $staleFailure = $breaker->acquirePermit();
        $staleSuccess = $breaker->acquirePermit();

        $breaker->recordFailure($opener, new DomainException('down'));
        $breaker->recordFailure($staleFailure, new DomainException('down'));
        self::assertSame(1, $breaker->snapshot()->epoch);
        self::assertCount(1, $this->events->ofType(CircuitOpened::class));

        $this->clock->advance(30.0);
        $breaker->acquirePermit();
        $breaker->recordSuccess($staleSuccess);

        self::assertSame(CircuitState::HalfOpen, $breaker->snapshot()->state);
        self::assertSame(2, $breaker->snapshot()->epoch);
        self::assertSame(0, $breaker->snapshot()->trialSuccesses);
    }

    #[Test]
    public function permitIsSettledOnceAndOnlyByTheBreakerThatIssuedIt(): void
    {
        $breaker = $this->breaker();
        $permit = $breaker->acquirePermit();
        $breaker->recordSuccess($permit);

        try {
            $breaker->recordSuccess($permit);
            self::fail('A settled permit must not count twice.');
        } catch (PermitException $twice) {
            self::assertSame(CbCode::AlreadySettled->value, $twice->getCode());
        }

        foreach ([$this->breaker(name: 'geo-lookup'), $this->breaker()] as $issuer) {
            $foreign = $issuer->acquirePermit();

            try {
                $breaker->recordFailure($foreign, new DomainException('down'));
                self::fail('A permit issued by another breaker must be refused.');
            } catch (PermitException $wrongBreaker) {
                self::assertSame(CbCode::ForeignPermit->value, $wrongBreaker->getCode());
            }

            self::assertFalse($foreign->isSettled);
        }

        try {
            $breaker->recordSuccess(new class implements CallPermitContract {});
            self::fail('A permit of another ManualCircuitBreaker implementation must be refused.');
        } catch (PermitException $alien) {
            self::assertSame(CbCode::ForeignPermit->value, $alien->getCode());
        }

        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
    }

    #[Test]
    public function resetClosesAnOpenCircuitAndLeavesAPristineOneUntouched(): void
    {
        $breaker = $this->breaker();
        $breaker->reset();
        self::assertSame(0, $this->store->load(CircuitName::of(self::CIRCUIT))->version);

        self::failTimes($breaker, 1);
        $breaker->reset();

        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
        self::assertSame(2, $breaker->snapshot()->epoch);
        self::assertSame(CircuitState::Open, $this->events->ofType(CircuitClosed::class)[0]->previous);
        self::assertSame('ok', $breaker->execute(static fn(): string => 'ok'));
    }

    // ── Concurrency ──────────────────────────────────────────────────────

    #[Test]
    public function onlyTheProcessThatWinsTheRacePublishesTheTransition(): void
    {
        $shared = new InMemoryStateStore();
        $racing = new class ($shared) implements StateStore {
            public ?Closure $beforeNextWrite = null;

            public function __construct(
                private readonly StateStore $inner,
            ) {}

            public function load(CircuitName $name): VersionedSnapshot
            {
                return $this->inner->load($name);
            }

            public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
            {
                $competitor = $this->beforeNextWrite;
                $this->beforeNextWrite = null;

                if ($competitor !== null) {
                    $competitor();
                }

                return $this->inner->compareAndSet(name: $name, expectedVersion: $expectedVersion, next: $next);
            }
        };
        $processA = $this->breaker(store: $racing);
        $processB = $this->breaker(store: $shared);
        $permitA = $processA->acquirePermit();
        $permitB = $processB->acquirePermit();

        $racing->beforeNextWrite = static function () use ($processB, $permitB): void {
            $processB->recordFailure($permitB, new DomainException('down'));
        };
        $processA->recordFailure($permitA, new DomainException('down'));

        self::assertCount(1, $this->events->ofType(CircuitOpened::class));
        $stored = $shared->load(CircuitName::of(self::CIRCUIT));
        self::assertSame(1, $stored->version);
        self::assertSame(CircuitState::Open, $stored->snapshot->state);
    }

    #[Test]
    #[Group('fail-closed')]
    public function losingSixteenRacesInARowIsAStoreFailure(): void
    {
        $contended = new class implements StateStore {
            public int $attempts = 0;

            public function load(CircuitName $name): VersionedSnapshot
            {
                return new VersionedSnapshot(CircuitSnapshot::open(epoch: 1, openedAt: 0.0), 1);
            }

            public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
            {
                ++$this->attempts;

                return false;
            }
        };
        $breaker = $this->breaker(
            new CircuitBreakerConfig(failureThreshold: 1, storeFailurePolicy: StoreFailurePolicy::FailClosed),
            $contended,
        );

        $rejected = self::rejectionOf(static fn(): CallPermit => $breaker->acquirePermit());

        self::assertSame(16, $contended->attempts);
        self::assertSame(CbCode::StateUnavailable->value, $rejected->getCode());
        self::assertSame(CbCode::ContentionExceeded->value, $rejected->getPrevious()?->getCode());
    }

    #[Test]
    public function retryAfterRoundsUpAndNeverDropsBelowOneSecond(): void
    {
        $breaker = $this->breaker();
        self::failTimes($breaker, 1);

        $acquire = static fn(): CallPermit => $breaker->acquirePermit();

        $this->clock->advance(10.2);
        $after10s = self::rejectionOf($acquire);
        $this->clock->advance(19.3);
        $after29s = self::rejectionOf($acquire);
        $this->clock->advance(0.499);
        $justBeforeTheTimeout = self::rejectionOf($acquire);

        self::assertSame(20, $after10s->retryAfterSeconds);
        self::assertSame(1, $after29s->retryAfterSeconds);
        self::assertSame(1, $justBeforeTheTimeout->retryAfterSeconds);
    }

    #[Test]
    public function runsWithoutAnEventDispatcher(): void
    {
        $breaker = new CircuitBreaker(
            name: CircuitName::of(self::CIRCUIT),
            config: new CircuitBreakerConfig(failureThreshold: 1),
            infrastructure: new CircuitInfrastructure(store: $this->store, clock: $this->clock, logger: $this->logger),
        );

        self::failTimes($breaker, 1);

        self::assertTrue($breaker->isOpen());
        self::assertNull($breaker->tryAcquirePermit());
        self::assertSame([], $this->events->events);
        self::assertTrue($this->logger->has('warning', '{from} -> {to}'));
    }

    // ── Collaborator failures ────────────────────────────────────────────

    #[Test]
    public function failingListenerIsLoggedAndNeverReplacesTheCallOutcome(): void
    {
        $listenerError = new RuntimeException('listener broke');
        $this->events->failOn(CircuitOpened::class, $listenerError);
        $breaker = $this->breaker();

        try {
            $breaker->execute(self::throwing(new DomainException('upstream down')));
            self::fail('The operation error must be rethrown.');
        } catch (DomainException $error) {
            self::assertSame('upstream down', $error->getMessage());
        }

        self::assertSame(CircuitState::Open, $breaker->snapshot()->state);
        $record = $this->logger->first('error', 'listener');
        self::assertNotNull($record);
        self::assertSame($listenerError, $record['context']['exception']);
        self::assertSame(CircuitOpened::class, $record['context']['event']);
    }

    #[Test]
    public function failOpenRunsTheCallUnprotectedWhileTheStoreIsDown(): void
    {
        $store = new UnavailableStateStore();
        $breaker = $this->breaker(new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailOpen), $store);

        self::assertSame('ok', $breaker->execute(static fn(): string => 'ok'));

        $permit = $breaker->acquirePermit();
        self::assertSame(CircuitBreaker::UNRECORDED_EPOCH, $permit->epoch);
        $refused = $store->refusedCalls;
        $breaker->recordFailure($permit, new DomainException('down'));
        self::assertSame($refused, $store->refusedCalls, 'An unrecorded permit must never reach the store.');
        self::assertTrue($this->logger->has('warning', 'FailOpen'));
        self::assertFalse($breaker->isOpen());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failClosedRejectsWhileTheStoreIsDown(): void
    {
        $breaker = $this->breaker(
            new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailClosed),
            new UnavailableStateStore(),
        );
        $ran = false;

        $rejected = self::rejectionOf(static function () use ($breaker, &$ran): void {
            $breaker->execute(static function () use (&$ran): void {
                $ran = true;
            });
        });

        self::assertFalse($ran);
        self::assertSame(CbCode::StateUnavailable->value, $rejected->getCode());
        self::assertNull($rejected->retryAfterSeconds);
        self::assertInstanceOf(StateStoreException::class, $rejected->getPrevious());
        self::assertSame(CbCode::StoreUnavailable->value, $rejected->getPrevious()->getCode());
        self::assertNull($this->events->ofType(CallRejected::class)[0]->state);
        self::assertTrue($this->logger->has('error', 'FailClosed'));
        self::assertTrue($breaker->isOpen());
    }

    #[Test]
    public function storeFailureWhileRecordingAnOutcomeIsLoggedNeverThrown(): void
    {
        $store = new UnavailableStateStore(isDown: false);
        $breaker = $this->breaker(store: $store);

        try {
            $breaker->execute(self::throwing(new DomainException('upstream down'), before: $store->takeDown(...)));
            self::fail('The operation error must be rethrown.');
        } catch (DomainException $error) {
            self::assertSame('upstream down', $error->getMessage());
        }

        $record = $this->logger->first('warning', 'outcome not recorded');
        self::assertNotNull($record);
        self::assertSame(CbCode::StoreUnavailable->value, $record['context']['code']);
        $store->bringUp();
        self::assertSame(CircuitState::Closed, $breaker->snapshot()->state);
    }

    #[Test]
    public function isOpenTellsWhetherTheNextCallWouldBeRejected(): void
    {
        $breaker = $this->breaker();
        self::assertFalse($breaker->isOpen());

        self::failTimes($breaker, 1);
        self::assertTrue($breaker->isOpen());

        $this->clock->advance(30.0);
        self::assertFalse($breaker->isOpen());
        self::assertSame(CircuitState::Open, $breaker->snapshot()->state, 'isOpen() must not write.');

        $breaker->acquirePermit();
        self::assertTrue($breaker->isOpen(), 'Every trial permit is in flight.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function breaker(
        CircuitBreakerConfig $config = new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 30.0),
        ?StateStore $store = null,
        string $name = self::CIRCUIT,
    ): CircuitBreaker {
        return new CircuitBreaker(
            name: CircuitName::of($name),
            config: $config,
            infrastructure: new CircuitInfrastructure(
                store: $store ?? $this->store,
                clock: $this->clock,
                events: $this->events,
                logger: $this->logger,
            ),
        );
    }

    private static function failTimes(CircuitBreaker $breaker, int $times): void
    {
        for ($attempt = 0; $attempt < $times; ++$attempt) {
            try {
                $breaker->execute(self::throwing(new DomainException('upstream down')));
            } catch (DomainException) {
                // Expected: the breaker rethrows the operation's own error.
            }
        }
    }

    private static function permitErrorOf(callable $call): PermitException
    {
        try {
            $call();
        } catch (PermitException $error) {
            return $error;
        }

        self::fail('Expected the permit to be refused.');
    }

    private static function rejectionOf(callable $call): CircuitOpenException
    {
        try {
            $call();
        } catch (CircuitOpenException $rejected) {
            return $rejected;
        }

        self::fail('Expected the call to be rejected.');
    }

    /**
     * Operation that runs $before, then throws $error. Typed as returning
     * mixed: a `fn(): never` would make static analysis treat execute()
     * itself as never returning.
     *
     * @return Closure(): mixed
     */
    private static function throwing(Throwable $error, ?Closure $before = null): Closure
    {
        return static function () use ($error, $before): mixed {
            if ($before !== null) {
                $before();
            }

            throw $error;
        };
    }
}
