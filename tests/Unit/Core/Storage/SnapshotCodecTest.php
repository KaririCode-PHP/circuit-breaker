<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core\Storage;

use KaririCode\CircuitBreaker\Core\Storage\SnapshotCodec;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

#[CoversClass(SnapshotCodec::class)]
#[CoversClass(CircuitSnapshot::class)]
#[CoversClass(StateStoreException::class)]
final class SnapshotCodecTest extends TestCase
{
    private SnapshotCodec $codec;

    private CircuitName $circuit;

    protected function setUp(): void
    {
        $this->codec = new SnapshotCodec();
        $this->circuit = CircuitName::of('payment-api');
    }

    /** @return iterable<string, array{CircuitSnapshot}> */
    public static function snapshots(): iterable
    {
        yield 'initial' => [CircuitSnapshot::initial()];
        yield 'closed with failures' => [CircuitSnapshot::closed(epoch: 3, changedAt: 1_767_225_600.25, consecutiveFailures: 2)];
        yield 'open' => [CircuitSnapshot::open(epoch: 4, openedAt: 1_767_225_601.5)];
        yield 'half-open' => [CircuitSnapshot::halfOpen(epoch: 5, changedAt: 1_767_225_700.125, trialPermits: 3, trialSuccesses: 1)];
    }

    #[Test]
    #[DataProvider('snapshots')]
    public function roundTripsEverySnapshot(CircuitSnapshot $snapshot): void
    {
        self::assertEquals($snapshot, $this->codec->decode($this->codec->encode($snapshot), $this->circuit));
    }

    #[Test]
    public function writesFormatOneWithShortKeys(): void
    {
        $json = $this->codec->encode(CircuitSnapshot::initial());

        self::assertSame('{"fmt":1,"s":"closed","e":0,"t":0.0,"f":0,"p":0,"k":0}', $json);
        self::assertSame(0.0, $this->codec->decode($json, $this->circuit)->changedAt);
    }

    /** @return iterable<string, array{string}> */
    public static function corruptedPayloads(): iterable
    {
        yield 'not JSON' => ['garbage'];
        yield 'JSON list' => ['[]'];
        yield 'JSON string' => ['"closed"'];
        yield 'unknown format' => ['{"fmt":2,"s":"closed","e":0,"t":0.0,"f":0,"p":0,"k":0}'];
        yield 'missing epoch' => ['{"fmt":1,"s":"closed","t":0.0,"f":0,"p":0,"k":0}'];
        yield 'negative failures' => ['{"fmt":1,"s":"closed","e":0,"t":0.0,"f":-1,"p":0,"k":0}'];
        yield 'fractional epoch' => ['{"fmt":1,"s":"closed","e":1.5,"t":0.0,"f":0,"p":0,"k":0}'];
        yield 'textual timestamp' => ['{"fmt":1,"s":"closed","e":0,"t":"now","f":0,"p":0,"k":0}'];
        yield 'unknown state' => ['{"fmt":1,"s":"ajar","e":0,"t":0.0,"f":0,"p":0,"k":0}'];
        yield 'closed with trial permits' => ['{"fmt":1,"s":"closed","e":0,"t":0.0,"f":0,"p":1,"k":0}'];
        yield 'open with failures' => ['{"fmt":1,"s":"open","e":1,"t":0.0,"f":2,"p":0,"k":0}'];
        yield 'half-open with more successes than permits' => ['{"fmt":1,"s":"half_open","e":2,"t":0.0,"f":0,"p":1,"k":2}'];
        yield 'closed with as many trial successes as permits' => ['{"fmt":1,"s":"closed","e":0,"t":0.0,"f":0,"p":1,"k":1}'];
        yield 'open with as many failures as permits' => ['{"fmt":1,"s":"open","e":1,"t":0.0,"f":1,"p":1,"k":0}'];
        yield 'open with as many permits as successes' => ['{"fmt":1,"s":"open","e":1,"t":0.0,"f":0,"p":1,"k":1}'];
        yield 'nested object' => ['{"fmt":1,"s":{"x":1},"e":0,"t":0.0,"f":0,"p":0,"k":0}'];
    }

    #[Test]
    #[DataProvider('corruptedPayloads')]
    public function rejectsCorruptedPayloads(string $payload): void
    {
        $this->expectException(StateStoreException::class);
        $this->expectExceptionCode(CbCode::CorruptedSnapshot->value);

        $this->codec->decode($payload, $this->circuit);
    }

    /** @return iterable<string, array{string}> */
    public static function valuesNoBreakerWrites(): iterable
    {
        yield 'epoch above the bound' => ['{"fmt":1,"s":"closed","e":1000000000000001,"t":0.0,"f":0,"p":0,"k":0}'];
        yield 'epoch at the last integer' => ['{"fmt":1,"s":"open","e":9223372036854775807,"t":0.0,"f":0,"p":0,"k":0}'];
        yield 'failures above the bound' => ['{"fmt":1,"s":"closed","e":0,"t":0.0,"f":1000000000000001,"p":0,"k":0}'];
        yield 'time past the year 9999' => ['{"fmt":1,"s":"open","e":1,"t":253402300800,"f":0,"p":0,"k":0}'];
        yield 'time too large for a float' => ['{"fmt":1,"s":"open","e":1,"t":1e400,"f":0,"p":0,"k":0}'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('valuesNoBreakerWrites')]
    public function rejectsCountersAndTimesOutOfRange(string $payload): void
    {
        $this->expectException(StateStoreException::class);
        $this->expectExceptionCode(CbCode::CorruptedSnapshot->value);

        $this->codec->decode($payload, $this->circuit);
    }

    #[Test]
    public function acceptsCountersAndTimesOnTheirBounds(): void
    {
        $snapshot = $this->codec->decode('{"fmt":1,"s":"open","e":1000000000000000,"t":253402300799,"f":0,"p":0,"k":0}', $this->circuit);

        self::assertEquals(CircuitSnapshot::open(epoch: 1_000_000_000_000_000, openedAt: 253_402_300_799.0), $snapshot);
    }

    #[Test]
    public function arbitraryPayloadsDecodeToAConsistentSnapshotOrFailWith7121(): void
    {
        $random = new Randomizer(new Mt19937(7121));
        $states = ['closed', 'open', 'half_open', 'HALF_OPEN', '', 1];
        $values = [0, 0, 1, 2, 3, -1, 2.5, -0.5, '1', null, true, []];
        $decoded = 0;
        $rejected = 0;

        for ($sample = 0; $sample < 4_000; ++$sample) {
            $fields = self::validFields($random);

            for ($mutation = $random->getInt(0, 2); $mutation > 0; --$mutation) {
                $key = ['fmt', 's', 'e', 't', 'f', 'p', 'k'][$random->getInt(0, 6)];
                $pool = match ($key) {
                    'fmt' => [2, '1', 0],
                    's' => $states,
                    default => $values,
                };

                if ($random->getInt(0, 3) === 0) {
                    unset($fields[$key]);
                } else {
                    $fields[$key] = $pool[$random->getInt(0, count($pool) - 1)];
                }
            }

            $payload = json_encode($fields, JSON_THROW_ON_ERROR);

            try {
                $snapshot = $this->codec->decode($payload, $this->circuit);
            } catch (StateStoreException $error) {
                self::assertSame(CbCode::CorruptedSnapshot->value, $error->getCode(), $payload);
                ++$rejected;

                continue;
            }

            ++$decoded;
            self::assertSame($snapshot->epoch, $fields['e'] ?? null, $payload);
            self::assertGreaterThanOrEqual(0.0, $snapshot->changedAt, $payload);
            self::assertEquals($snapshot, $this->codec->decode($this->codec->encode($snapshot), $this->circuit), $payload);

            self::assertConsistentState($snapshot, $payload);
        }

        self::assertGreaterThan(50, $decoded, 'The generator must also produce valid payloads.');
        self::assertGreaterThan(50, $rejected);
    }

    private static function assertConsistentState(CircuitSnapshot $snapshot, string $payload): void
    {
        if ($snapshot->state === CircuitState::Closed) {
            self::assertSame(0, $snapshot->trialPermits + $snapshot->trialSuccesses, $payload);
        } elseif ($snapshot->state === CircuitState::Open) {
            self::assertSame(0, $snapshot->consecutiveFailures + $snapshot->trialPermits + $snapshot->trialSuccesses, $payload);
        } else {
            self::assertSame(0, $snapshot->consecutiveFailures, $payload);
            self::assertLessThanOrEqual($snapshot->trialPermits, $snapshot->trialSuccesses, $payload);
        }
    }

    /** @return array<string, mixed> fields of a random snapshot that follows every rule */
    private static function validFields(Randomizer $random): array
    {
        $state = ['closed', 'open', 'half_open'][$random->getInt(0, 2)];
        $permits = $state === 'half_open' ? $random->getInt(0, 4) : 0;

        return [
            'fmt' => 1,
            's' => $state,
            'e' => $random->getInt(0, 1_000),
            't' => $random->getInt(0, 1) === 0 ? $random->getInt(0, 2_000_000_000) : 1_767_225_600.0 + $random->getFloat(0.0, 1000.0),
            'f' => $state === 'closed' ? $random->getInt(0, 5) : 0,
            'p' => $permits,
            'k' => $random->getInt(0, $permits),
        ];
    }
}
