<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Integration;

use Closure;
use DomainException;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Core\CallPermit;
use KaririCode\CircuitBreaker\Core\CircuitBreaker;
use KaririCode\CircuitBreaker\Core\Storage\RedisStateStore;
use KaririCode\CircuitBreaker\Core\Storage\SnapshotCodec;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\Enum\StoreFailurePolicy;
use KaririCode\CircuitBreaker\Event\CircuitOpened;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\CircuitOpenException;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\Tests\Support\FrozenClock;
use KaririCode\CircuitBreaker\Tests\Support\RecordingDispatcher;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use ReflectionClassConstant;
use Throwable;

/**
 * Runs against a real Redis: set REDIS_HOST (and optionally REDIS_PORT).
 * Uses database 15, flushed together with the script cache before each test.
 */
#[CoversClass(RedisStateStore::class)]
#[CoversClass(SnapshotCodec::class)]
#[CoversClass(StateStoreException::class)]
#[CoversClass(ConfigurationException::class)]
final class RedisStateStoreTest extends TestCase
{
    private const int DATABASE = 15;

    private const string KEY = 'kariricode:circuit-breaker:payment-api';

    private Redis $redis;

    private CircuitName $circuit;

    protected function setUp(): void
    {
        $this->redis = self::connect();
        $this->redis->flushDB();
        $this->redis->script('flush');
        $this->circuit = CircuitName::of('payment-api');
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            $this->redis->flushDB();
            $this->redis->close();
        }
    }

    // ── Store protocol ───────────────────────────────────────────────────

    #[Test]
    public function unknownCircuitLoadsTheInitialSnapshotAtVersionZero(): void
    {
        $loaded = (new RedisStateStore($this->redis))->load($this->circuit);

        self::assertSame(0, $loaded->version);
        self::assertEquals(CircuitSnapshot::initial(), $loaded->snapshot);
    }

    #[Test]
    public function compareAndSetFallsBackToEvalWhenTheScriptCacheIsEmpty(): void
    {
        $store = new RedisStateStore($this->redis);
        $open = CircuitSnapshot::open(epoch: 1, openedAt: 1_767_225_600.5);

        self::assertTrue($store->compareAndSet(name: $this->circuit, expectedVersion: 0, next: $open));
        self::assertSame([1], $this->redis->script('exists', self::scriptSha()), 'EVAL must leave the script cached.');

        $this->redis->script('flush');
        self::assertTrue($store->compareAndSet(name: $this->circuit, expectedVersion: 1, next: CircuitSnapshot::closed(epoch: 2, changedAt: 1_767_225_630.0, consecutiveFailures: 0)));
        self::assertNull($this->redis->getLastError(), 'The connection is shared: no stale NOSCRIPT error may remain on it.');

        $loaded = $store->load($this->circuit);
        self::assertSame(2, $loaded->version);
        self::assertEquals(CircuitSnapshot::closed(epoch: 2, changedAt: 1_767_225_630.0, consecutiveFailures: 0), $loaded->snapshot);
    }

    #[Test]
    public function staleVersionIsRejectedWithoutWriting(): void
    {
        $store = new RedisStateStore($this->redis);
        $store->compareAndSet(name: $this->circuit, expectedVersion: 0, next: CircuitSnapshot::open(epoch: 1, openedAt: 1_767_225_600.0));

        self::assertFalse($store->compareAndSet(name: $this->circuit, expectedVersion: 0, next: CircuitSnapshot::closed(epoch: 2, changedAt: 1_767_225_630.0, consecutiveFailures: 0)));
        self::assertSame(1, $store->load($this->circuit)->version);
        self::assertSame(CircuitState::Open, $store->load($this->circuit)->snapshot->state);
    }

    #[Test]
    public function keepsOneExpiringHashPerCircuit(): void
    {
        (new RedisStateStore($this->redis))->compareAndSet(name: $this->circuit, expectedVersion: 0, next: CircuitSnapshot::open(epoch: 1, openedAt: 1_767_225_600.0));

        $hash = $this->redis->hGetAll(self::KEY);
        self::assertIsArray($hash);
        self::assertEqualsCanonicalizing(['v', 'd'], array_keys($hash));
        self::assertSame('1', $hash['v']);
        self::assertSame(['kariricode:circuit-breaker:payment-api'], $this->redis->keys('kariricode:circuit-breaker:*'));
        $ttl = $this->redis->ttl(self::KEY);
        self::assertIsInt($ttl);
        self::assertGreaterThan(86_300, $ttl);
        self::assertLessThanOrEqual(RedisStateStore::DEFAULT_TTL_SECONDS, $ttl);
    }

    // ── Failures ─────────────────────────────────────────────────────────

    /** @return iterable<string, array{array<string, string>}> */
    public static function corruptedEntries(): iterable
    {
        yield 'textual version' => [['v' => 'abc', 'd' => '{}']];
        yield 'zero version' => [['v' => '0', 'd' => '{}']];
        yield 'undecodable payload' => [['v' => '1', 'd' => 'garbage']];
        yield 'payload missing' => [['v' => '1']];
        yield 'version missing' => [['d' => '{"fmt":1,"s":"closed","e":0,"t":0.0,"f":0,"p":0,"k":0}']];
    }

    /** @param array<string, string> $fields */
    #[Test]
    #[DataProvider('corruptedEntries')]
    public function corruptedEntryFailsWith7121(array $fields): void
    {
        $this->redis->hMSet(self::KEY, $fields);

        $this->expectException(StateStoreException::class);
        $this->expectExceptionCode(CbCode::CorruptedSnapshot->value);

        (new RedisStateStore($this->redis))->load($this->circuit);
    }

    #[Test]
    public function keyOfAnotherTypeIsAnUnexpectedReply(): void
    {
        $this->redis->set(self::KEY, 'not a hash');

        $this->expectException(StateStoreException::class);
        $this->expectExceptionCode(CbCode::UnexpectedReply->value);

        (new RedisStateStore($this->redis))->load($this->circuit);
    }

    #[Test]
    public function onlyNoscriptMakesTheStoreResendTheScript(): void
    {
        $store = new RedisStateStore($this->redis);
        $store->compareAndSet(name: CircuitName::of('warm-up'), expectedVersion: 0, next: CircuitSnapshot::initial());
        $this->redis->set(self::KEY, 'not a hash');
        $evalCalls = self::callsOf('eval');

        try {
            $store->compareAndSet(name: $this->circuit, expectedVersion: 0, next: CircuitSnapshot::initial());
            self::fail('A compare-and-set on a key of another type must fail.');
        } catch (StateStoreException $error) {
            self::assertSame(CbCode::UnexpectedReply->value, $error->getCode());
            self::assertStringNotContainsString('NOSCRIPT', (string) $error->reply);
        }

        self::assertSame($evalCalls, self::callsOf('eval'), 'A script error other than NOSCRIPT must not be resent with EVAL.');
    }

    #[Test]
    public function unreachableServerIsReportedAsUnavailable(): void
    {
        // phpredis connects lazily and reconnects after close(); only a dead endpoint fails.
        $store = new RedisStateStore(new Redis(['host' => '127.0.0.1', 'port' => 1, 'connectTimeout' => 0.2]));
        $attempts = [
            'load' => static fn(): mixed => $store->load(CircuitName::of('payment-api')),
            'compare-and-set' => static fn(): mixed => $store->compareAndSet(name: CircuitName::of('payment-api'), expectedVersion: 0, next: CircuitSnapshot::initial()),
        ];

        foreach ($attempts as $operation => $attempt) {
            try {
                $attempt();
                self::fail($operation . ' must fail against a dead endpoint.');
            } catch (StateStoreException $unavailable) {
                self::assertSame(CbCode::StoreUnavailable->value, $unavailable->getCode(), $operation);
                self::assertInstanceOf(RedisException::class, $unavailable->getPrevious(), $operation);
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function failClosedBreakerRejectsWhileRedisIsUnreachable(): void
    {
        $breaker = new CircuitBreaker(
            name: $this->circuit,
            config: new CircuitBreakerConfig(storeFailurePolicy: StoreFailurePolicy::FailClosed),
            infrastructure: new CircuitInfrastructure(
                store: new RedisStateStore(new Redis(['host' => '127.0.0.1', 'port' => 1, 'connectTimeout' => 0.2])),
            ),
        );
        $ran = false;

        $rejected = self::rejectionOf(static function () use ($breaker, &$ran): void {
            $breaker->execute(static function () use (&$ran): void {
                $ran = true;
            });
        });

        self::assertFalse($ran, 'An unprotected call must never run under FailClosed.');
        self::assertSame(CbCode::StateUnavailable->value, $rejected->getCode());
        self::assertSame(CbCode::StoreUnavailable->value, $rejected->getPrevious()?->getCode());
        self::assertNull($breaker->tryAcquirePermit());
        self::assertTrue($breaker->isOpen());
    }

    /** @return iterable<string, array{int}> */
    public static function invalidTtls(): iterable
    {
        yield 'one hour' => [3_600];
        yield 'one second short of a day' => [86_399];
        yield 'beyond thirty days' => [2_592_001];
    }

    #[Test]
    #[DataProvider('invalidTtls')]
    public function refusesATtlOutsideOneToThirtyDays(int $ttl): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(CbCode::InvalidStoreTtl->value);

        new RedisStateStore($this->redis, $ttl);
    }

    #[Test]
    public function refusesAConnectionThatSerializesValues(): void
    {
        $serializing = self::connect();
        $serializing->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);

        try {
            new RedisStateStore($serializing);
            self::fail('A serializing connection would corrupt the Lua arguments.');
        } catch (StateStoreException $refused) {
            self::assertSame(CbCode::UnexpectedReply->value, $refused->getCode());
            self::assertSame('connection setup', $refused->operation);
        } finally {
            $serializing->close();
        }
    }

    // ── Two processes, one circuit ───────────────────────────────────────

    #[Test]
    public function twoBreakersOnOneRedisShareTheCircuit(): void
    {
        $clock = new FrozenClock();
        $config = new CircuitBreakerConfig(failureThreshold: 2, recoveryTimeout: 30.0);
        $eventsA = new RecordingDispatcher();
        $eventsB = new RecordingDispatcher();
        $connectionB = self::connect();
        $processA = new CircuitBreaker(name: $this->circuit, config: $config, infrastructure: new CircuitInfrastructure(store: new RedisStateStore($this->redis), clock: $clock, events: $eventsA));
        $processB = new CircuitBreaker(name: $this->circuit, config: $config, infrastructure: new CircuitInfrastructure(store: new RedisStateStore($connectionB), clock: $clock, events: $eventsB));

        self::failOnce($processA);
        self::failOnce($processB);

        self::assertTrue($processA->isOpen());
        self::assertTrue($processB->isOpen());
        self::assertCount(0, $eventsA->ofType(CircuitOpened::class));
        self::assertCount(1, $eventsB->ofType(CircuitOpened::class));
        self::assertSame(CbCode::CircuitOpen->value, self::rejectionOf(static fn(): CallPermit => $processA->acquirePermit())->getCode());

        $clock->advance(30.0);
        $trial = $processA->acquirePermit();
        self::assertSame(CbCode::TrialsExhausted->value, self::rejectionOf(static fn(): CallPermit => $processB->acquirePermit())->getCode());

        $processA->recordSuccess($trial);
        self::assertSame(CircuitState::Closed, $processB->snapshot()->state);
        self::assertSame('ok', $processB->execute(static fn(): string => 'ok'));
        $connectionB->close();
    }

    #[Test]
    public function acceptsTheTtlBoundsThemselves(): void
    {
        foreach ([86_400, 2_592_000] as $ttl) {
            $store = new RedisStateStore($this->redis, $ttl);
            $current = $store->load($this->circuit);

            self::assertTrue($store->compareAndSet(name: $this->circuit, expectedVersion: $current->version, next: CircuitSnapshot::open(epoch: 1, openedAt: 0.0)));
            self::assertLessThanOrEqual($ttl, $this->redis->ttl(self::KEY));
            self::assertGreaterThan($ttl - 100, $this->redis->ttl(self::KEY));
        }
    }

    #[Test]
    public function compareAndSetOnAKeyOfAnotherTypeIsAnUnexpectedReply(): void
    {
        $this->redis->set(self::KEY, 'not a hash');
        $store = new RedisStateStore($this->redis);

        try {
            $store->compareAndSet(name: $this->circuit, expectedVersion: 0, next: CircuitSnapshot::initial());
            self::fail('A key of another type must be reported, never overwritten.');
        } catch (StateStoreException $unexpected) {
            self::assertSame(CbCode::UnexpectedReply->value, $unexpected->getCode());
            self::assertSame('compare-and-set', $unexpected->operation);
            self::assertStringContainsString('WRONGTYPE', (string) $unexpected->reply);
            self::assertStringNotContainsString('WRONGTYPE', $unexpected->getMessage(), 'the reply is data, not text');
        }

        self::assertSame('not a hash', $this->redis->get(self::KEY));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** Calls of $command so far, from INFO commandstats (0 when never called). */
    private static function callsOf(string $command): int
    {
        $stats = self::connect()->info('commandstats');
        $line = is_array($stats) && is_string($stats['cmdstat_' . $command] ?? null) ? $stats['cmdstat_' . $command] : '';

        return preg_match('/(?:^|,)calls=(\d+)/', $line, $match) === 1 ? (int) $match[1] : 0;
    }

    private static function connect(): Redis
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not installed.');
        }

        $host = getenv('REDIS_HOST');

        if ($host === false || $host === '') {
            self::markTestSkipped('Set REDIS_HOST to run the Redis integration suite.');
        }

        $redis = new Redis();

        try {
            $redis->connect($host, (int) (getenv('REDIS_PORT') ?: 6379), 1.0);
        } catch (RedisException $unreachable) {
            self::markTestSkipped(sprintf('Redis at %s is unreachable: %s', $host, $unreachable->getMessage()));
        }

        $redis->select(self::DATABASE);

        return $redis;
    }

    private static function scriptSha(): string
    {
        $script = (new ReflectionClassConstant(RedisStateStore::class, 'COMPARE_AND_SET'))->getValue();
        self::assertIsString($script);

        return sha1($script);
    }

    private static function failOnce(CircuitBreaker $breaker): void
    {
        try {
            $breaker->execute(self::throwing(new DomainException('upstream down')));
        } catch (DomainException) {
            // Expected: the breaker rethrows the operation's own error.
        }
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
