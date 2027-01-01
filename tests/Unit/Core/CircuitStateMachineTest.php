<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Core;

use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Core\CircuitStateMachine;
use KaririCode\CircuitBreaker\Enum\CircuitState;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Boundary rules of the transition table (SPEC-001 §3) that the property
 * test reaches only by chance: the last instant of a window, rounding of
 * Retry-After, and outcomes arriving while the circuit is Open.
 */
#[CoversClass(CircuitStateMachine::class)]
final class CircuitStateMachineTest extends TestCase
{
    private const float NOW = 1_767_225_600.0;

    #[Test]
    public function idleTimeBetweenSuccessfulTrialsDoesNotConsumeTheNextTrialsWindow(): void
    {
        $machine = new CircuitStateMachine(new CircuitBreakerConfig(recoveryTimeout: 30.0, halfOpenMaxAttempts: 3));
        $current = CircuitSnapshot::open(epoch: 1, openedAt: self::NOW);
        foreach ([30.0, 59.0, 180.0] as $delay) {
            $admission = $machine->admit($current, self::NOW + $delay);
            self::assertTrue($admission->isGranted);
            self::assertSame(2, $admission->next->epoch);
            self::assertSame(self::NOW + $delay, $admission->next->changedAt);
            $current = $machine->afterSuccess(current: $admission->next, permitEpoch: 2, now: self::NOW + $delay + 2.0);
        }

        self::assertSame(CircuitState::Closed, $current->state);
        self::assertSame(3, $current->epoch);
    }

    #[Test]
    public function outcomesNeverMoveAnOpenCircuit(): void
    {
        $machine = self::machine();
        $open = CircuitSnapshot::open(epoch: 3, openedAt: self::NOW);
        $later = self::NOW + 1.0;

        self::assertSame($open, $machine->afterSuccess(current: $open, permitEpoch: 3, now: $later));
        self::assertSame($open, $machine->afterFailure(current: $open, permitEpoch: 3, now: $later));
        self::assertSame($open, $machine->afterIgnoredFailure(current: $open, permitEpoch: 3, now: $later));
        self::assertSame($open, $machine->release(current: $open, permitEpoch: 3, now: $later));
    }

    #[Test]
    public function theTrialWindowIncludesItsLastInstant(): void
    {
        $machine = self::machine();
        $halfOpen = CircuitSnapshot::halfOpen(epoch: 2, changedAt: self::NOW, trialPermits: 1, trialSuccesses: 0);
        $edge = self::NOW + 30.0;

        $atTheEdge = $machine->admit($halfOpen, $edge);
        self::assertFalse($atTheEdge->isGranted);
        self::assertSame($halfOpen, $atTheEdge->next, 'Still half-open at exactly recoveryTimeout.');
        self::assertSame(1, $atTheEdge->retryAfterSeconds, 'A rejected caller never gets "retry in 0 s".');

        self::assertSame(CircuitState::Closed, $machine->afterSuccess(current: $halfOpen, permitEpoch: 2, now: $edge)->state);
        self::assertSame(CircuitState::Open, $machine->admit($halfOpen, $edge + 0.001)->next->state);
    }

    #[Test]
    public function retryAfterRoundsAPartialSecondUp(): void
    {
        $machine = self::machine();
        $open = CircuitSnapshot::open(epoch: 1, openedAt: self::NOW);

        self::assertSame(21, $machine->admit($open, self::NOW + 9.8)->retryAfterSeconds, '20.2 s left');
        self::assertSame(20, $machine->admit($open, self::NOW + 10.0)->retryAfterSeconds, 'exactly 20 s left');
        self::assertSame(1, $machine->admit($open, self::NOW + 29.5)->retryAfterSeconds, 'half a second left');
    }

    #[Test]
    public function anIgnoredFailureAfterTheWindowLapsedReopensTheCircuit(): void
    {
        $machine = self::machine();
        $halfOpen = CircuitSnapshot::halfOpen(epoch: 2, changedAt: self::NOW, trialPermits: 1, trialSuccesses: 0);

        $reopened = $machine->afterIgnoredFailure(current: $halfOpen, permitEpoch: 2, now: self::NOW + 31.0);
        self::assertSame(CircuitState::Open, $reopened->state);
        self::assertSame(3, $reopened->epoch);

        $handedBack = $machine->afterIgnoredFailure(current: $halfOpen, permitEpoch: 2, now: self::NOW + 29.0);
        self::assertSame(CircuitState::HalfOpen, $handedBack->state);
        self::assertSame(0, $handedBack->trialPermits);
    }

    private static function machine(): CircuitStateMachine
    {
        return new CircuitStateMachine(new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 30.0, halfOpenMaxAttempts: 1));
    }
}
