<?php

declare(strict_types=1);

/*
 * The workload of the lane circuit-breaker-execute, for kcode perf:cachegrind
 * (Specification 4.8.1 §13.4, E-078): a service calls its dependencies
 * through breakers on the requests it serves, so admitting a call and
 * recording its outcome are on the request path. Devkit passes the number of
 * passes in $argv[1] and counts the instructions of one steady pass. A pass
 * makes 1,000 calls through four closed circuits of a registry, with the
 * in-memory store and a clock that stands still; it reads every result
 * (E-094), and a run whose total differs from the expected one fails
 * (ADR-008).
 */

use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/lane-support.php';

// The cycle collector runs when its root buffer fills, at sizes unrelated to the
// breaker, and would move a count from one run to the next (§13.4).
gc_disable();

const LANE_CALLS = 1_000;

$passes = (int) ($argv[1] ?? 1);

$registry = new CircuitBreakerRegistry(new CircuitInfrastructure(clock: new LaneClock()));
$circuits = ['payments', 'inventory', 'search', 'email'];
$operation = static fn(): int => 1;

$total = 0;
for ($pass = 0; $pass < $passes; ++$pass) {
    for ($call = 0; $call < LANE_CALLS; ++$call) {
        $total += $registry->get($circuits[$call % 4])->execute($operation);
    }
}

if ($total !== $passes * LANE_CALLS) {
    fwrite(STDERR, sprintf("The lane completed %d of %d calls.\n", $total, $passes * LANE_CALLS));
    exit(1);
}
