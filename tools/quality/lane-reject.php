<?php

declare(strict_types=1);

/*
 * The workload of the lane circuit-breaker-reject, for kcode perf:cachegrind
 * (Specification 4.8.1 §13.4, E-078): while a dependency is down, every
 * request that needs it is rejected by its open circuit, so the rejection is
 * on the request path, and it is what an outage multiplies. Devkit passes the
 * number of passes in $argv[1] and counts the instructions of one steady
 * pass. A pass makes 1,000 calls through an open circuit, with the in-memory
 * store and a clock that stands still, and catches each CircuitOpenException;
 * it reads
 * the wait of every rejection (E-094), and a run whose count differs from the
 * expected one fails (ADR-008).
 */

use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Core\CircuitBreaker;
use KaririCode\CircuitBreaker\Exception\CircuitOpenException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/lane-support.php';

// The cycle collector runs when its root buffer fills, at sizes unrelated to the
// breaker, and would move a count from one run to the next (§13.4).
gc_disable();

const LANE_CALLS = 1_000;

$passes = (int) ($argv[1] ?? 1);

// One failure opens the circuit, and the clock never reaches the end of its hour.
$breaker = new CircuitBreaker(
    name: CircuitName::of('payments'),
    config: new CircuitBreakerConfig(failureThreshold: 1, recoveryTimeout: 3_600.0),
    infrastructure: new CircuitInfrastructure(clock: new LaneClock()),
);
try {
    $breaker->execute(static fn(): never => throw new RuntimeException('dependency down'));
} catch (RuntimeException) {
}
$operation = static fn(): int => 1;

$rejected = 0;
for ($pass = 0; $pass < $passes; ++$pass) {
    for ($call = 0; $call < LANE_CALLS; ++$call) {
        try {
            $breaker->execute($operation);
        } catch (CircuitOpenException $rejection) {
            $rejected += $rejection->retryAfterSeconds > 0 ? 1 : 0;
        }
    }
}

if ($rejected !== $passes * LANE_CALLS) {
    fwrite(STDERR, sprintf("The lane rejected %d of %d calls.\n", $rejected, $passes * LANE_CALLS));
    exit(1);
}
