<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core;

use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Core\CircuitStateMachine;
use KaririCode\CircuitBreaker\Core\Storage\SnapshotCodec;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\ValueObject\Admission;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Property-based tests of the transition rules (Spec V4.3.3 §19). Random
 * configurations drive random call sequences that follow the permit
 * protocol: permits come from admit(), and each is settled once, possibly
 * after the circuit moved to another epoch. Fixed seeds make every failure
 * replay exactly; the message names the seed, sequence and step.
 *
 * Properties: every reachable snapshot satisfies the invariants of SPEC-001
 * §3; the epoch moves by exactly one per state change; a stale outcome
 * returns the same instance; a rejection asks for 1 to ceil(recoveryTimeout)
 * seconds; every snapshot survives the wire format unchanged.
 */
#[CoversClass(CircuitStateMachine::class)]
#[CoversClass(SnapshotCodec::class)]
#[CoversClass(CircuitSnapshot::class)]
#[CoversClass(Admission::class)]
final class CircuitStateMachinePropertyTest extends TestCase
{
    private const int SEQUENCES = 60;

    private const int STEPS = 150;

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach ([1, 7, 42, 2026, 7100] as $seed) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    #[Test]
    #[DataProvider('seeds')]
    public function everyReachableSnapshotKeepsTheInvariants(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $codec = new SnapshotCodec();
        $name = CircuitName::of('property');

        for ($sequence = 0; $sequence < self::SEQUENCES; ++$sequence) {
            $config = new CircuitBreakerConfig(
                failureThreshold: $random->getInt(1, 5),
                recoveryTimeout: (float) $random->getInt(1, 60),
                halfOpenMaxAttempts: $random->getInt(1, 4),
            );
            $machine = new CircuitStateMachine($config);
            $snapshot = CircuitSnapshot::initial();
            $now = 1_767_225_600.0;
            /** @var list<int> $outstanding epochs of permits granted and not yet settled */
            $outstanding = [];

            for ($step = 0; $step < self::STEPS; ++$step) {
                $context = sprintf('seed %d, sequence %d, step %d', $seed, $sequence, $step);
                $now += $random->getFloat(0.0, 0.6) * $config->recoveryTimeout;
                $next = self::applyRandomOperation($machine, $config, $snapshot, $now, $random, $outstanding, $context);

                self::assertInvariants($next, $config, $context);
                self::assertSame(
                    $snapshot->epoch + ($next->state === $snapshot->state ? 0 : 1),
                    $next->epoch,
                    $context . ': the epoch moves by one per state change',
                );
                self::assertEquals($next, $codec->decode($codec->encode($next), $name), $context . ': wire round trip');
                $snapshot = $next;
            }
        }
    }

    /**
     * One random operation: an admission (more likely), a reset, or the
     * outcome of an outstanding permit, which leaves the list.
     *
     * @param list<int> $outstanding
     */
    private static function applyRandomOperation(
        CircuitStateMachine $machine,
        CircuitBreakerConfig $config,
        CircuitSnapshot $snapshot,
        float $now,
        Randomizer $random,
        array &$outstanding,
        string $context,
    ): CircuitSnapshot {
        $operation = $outstanding === [] ? 0 : $random->getInt(0, 9);

        if ($operation <= 3) {
            $admission = $machine->admit($snapshot, $now);
            self::assertAdmission($admission, $config, $context);

            if ($admission->isGranted) {
                $outstanding[] = $admission->next->epoch;
            }

            return $admission->next;
        }

        if ($operation === 9) {
            return $machine->reset($snapshot, $now);
        }

        $index = $random->getInt(0, count($outstanding) - 1);
        $permitEpoch = $outstanding[$index];
        array_splice($outstanding, $index, 1);
        $next = match ($operation) {
            4, 5 => $machine->afterSuccess(current: $snapshot, permitEpoch: $permitEpoch, now: $now),
            6 => $machine->afterFailure(current: $snapshot, permitEpoch: $permitEpoch, now: $now),
            7 => $machine->afterIgnoredFailure(current: $snapshot, permitEpoch: $permitEpoch, now: $now),
            default => $machine->release(current: $snapshot, permitEpoch: $permitEpoch, now: $now),
        };

        if ($permitEpoch !== $snapshot->epoch) {
            self::assertSame($snapshot, $next, $context . ': a stale outcome must change nothing');
        }

        return $next;
    }

    private static function assertAdmission(Admission $admission, CircuitBreakerConfig $config, string $context): void
    {
        if ($admission->isGranted) {
            self::assertNull($admission->retryAfterSeconds, $context);
            self::assertNotSame(CircuitState::Open, $admission->next->state, $context . ': granted while Open');

            return;
        }

        self::assertNotNull($admission->retryAfterSeconds, $context);
        self::assertGreaterThanOrEqual(1, $admission->retryAfterSeconds, $context);
        self::assertLessThanOrEqual((int) ceil($config->recoveryTimeout), $admission->retryAfterSeconds, $context);
    }

    private static function assertInvariants(CircuitSnapshot $snapshot, CircuitBreakerConfig $config, string $context): void
    {
        self::assertGreaterThanOrEqual(0, $snapshot->epoch, $context);

        if ($snapshot->state === CircuitState::Closed) {
            self::assertSame(0, $snapshot->trialPermits, $context . ': Closed holds no trial permits');
            self::assertSame(0, $snapshot->trialSuccesses, $context . ': Closed holds no trial successes');
            self::assertLessThan($config->failureThreshold, $snapshot->consecutiveFailures, $context . ': Closed below the threshold');
        } elseif ($snapshot->state === CircuitState::Open) {
            self::assertSame([0, 0, 0], [$snapshot->consecutiveFailures, $snapshot->trialPermits, $snapshot->trialSuccesses], $context . ': Open holds no counters');
        } else {
            self::assertSame(0, $snapshot->consecutiveFailures, $context . ': HalfOpen counts no failures');
            self::assertLessThanOrEqual($snapshot->trialPermits, $snapshot->trialSuccesses, $context . ': successes ≤ permits');
            self::assertLessThanOrEqual($config->halfOpenMaxAttempts, $snapshot->trialPermits, $context . ': permits ≤ halfOpenMaxAttempts');
            self::assertLessThan($config->halfOpenMaxAttempts, $snapshot->trialSuccesses, $context . ': enough successes close the circuit');
        }
    }
}
