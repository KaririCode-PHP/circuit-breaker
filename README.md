# KaririCode Circuit Breaker

[![CI](https://github.com/KaririCode-PHP/circuit-breaker/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/circuit-breaker/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/circuit-breaker)](https://packagist.org/packages/kariricode/circuit-breaker)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.8.1-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.8.1)

Circuit breaker with atomic shared state in memory or Redis, manual permits, PSR-14 events and a PSR-20 clock.

Every process that shares a state store (in-memory or Redis) sees one decision
per circuit. The breaker implements `ManualCircuitBreaker` from
`kariricode/contract`, publishes PSR-14 events, logs through PSR-3 and reads
time from a PSR-20 clock.

## Contents

- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [State machine](#state-machine)
- [Shared state and concurrency](#shared-state-and-concurrency)
- [Manual permits](#manual-permits)
- [Events and observability](#events-and-observability)
- [Store failure policy](#store-failure-policy)
- [Configuration](#configuration)
- [Limits](#limits)
- [Architecture](#architecture)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

A dependency that is failing slowly does more damage than one that is down:
callers pile up waiting for it. A circuit breaker stops calling it after a
run of failures, rejects calls immediately for a while, then lets a few
trial calls probe whether it recovered.

- **One decision per circuit.** Every admission and every outcome is load →
  pure decision → compare-and-set on one versioned snapshot, so the failure
  threshold counts across all PHP-FPM workers and hosts that share Redis.
- **One event per transition.** Only the process whose write won publishes
  `CircuitOpened`, `CircuitHalfOpened` or `CircuitClosed`.
- **Bounded recovery.** Half-open hands out `halfOpenMaxAttempts` trial
  permits; all must succeed. A failure, or a trial window longer than
  `recoveryTimeout`, opens the circuit again.
- **A manual protocol.** Decorators and asynchronous flows take a permit,
  run the call later or not at all, and settle the permit exactly once.
- **Defined behaviour when the store fails.** `FailOpen` (default) runs the
  call unprotected and logs a warning; `FailClosed` rejects it with 7102.

## Requirements

- PHP ^8.4
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.11
- [kariricode/exception](https://github.com/KaririCode-PHP/exception) `^2.1 || ^3.0`
- [psr/clock](https://packagist.org/packages/psr/clock) ^1.0
- [psr/event-dispatcher](https://packagist.org/packages/psr/event-dispatcher)
  ^1.0
- [psr/log](https://packagist.org/packages/psr/log) ^3.0

## Installation

```bash
composer require kariricode/circuit-breaker
```

`RedisStateStore` needs `ext-redis` (phpredis 6.x). The package depends on
`kariricode/contract` ^2.11, `kariricode/exception` `^2.1 || ^3.0` and the PSR
interfaces only.

## Usage

For a standalone CLI application, start with the in-memory registry. No
framework or Redis connection is required:

```php
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;

$registry = new CircuitBreakerRegistry();
$breaker = $registry->get('catalog-api');

echo $breaker->execute(static fn(): string => 'catalog available');
// catalog available
```

The in-memory registry retains state only within the current PHP process.
For a web application with multiple workers, use a shared store:

```php
// illustrative — needs a Redis server and ext-redis
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
use KaririCode\CircuitBreaker\Core\Storage\RedisStateStore;
use KaririCode\Contract\Resilience\CallNotPermittedException;

$redis = new Redis();
$redis->connect('redis', 6379);

$registry = new CircuitBreakerRegistry(
    infrastructure: new CircuitInfrastructure(store: new RedisStateStore($redis)),
);
$payments = $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 5, recoveryTimeout: 30));

try {
    $receipt = $payments->execute(fn(): Receipt => $gateway->charge($order));
} catch (CallNotPermittedException $rejected) {
    // Fail fast: the dependency is unhealthy, or its state is unknown under FailClosed.
    return $this->retryLater($rejected->retryAfterSeconds);
}
```

`execute()` rethrows the operation's own exception unchanged after recording
it. Catch the contract type, `CallNotPermittedException`, so the calling
code does not depend on this package.

## State machine

```text
CLOSED ────(failureThreshold consecutive failures)────▶ OPEN
OPEN ──────(recoveryTimeout elapsed; first call)──────▶ HALF_OPEN
HALF_OPEN ─(every trial permit succeeded)─────────────▶ CLOSED
HALF_OPEN ─(one failure, or window > recoveryTimeout)─▶ OPEN
```

- Closed counts consecutive failures; a success resets the count.
- Open rejects with 7100 and `retryAfterSeconds` (whole seconds, at least 1).
  The first call after `recoveryTimeout` becomes the first trial.
- Half-open admits up to `halfOpenMaxAttempts` calls per trial window and
  rejects the rest with 7101.
- A fault the caller can act on (Validation, Protocol, NotFound,
  Unauthenticated, PermissionDenied, Conflict, ResourceExhausted, as
  kariricode/exception classifies it) is neither a failure nor a success:
  the dependency answered (ADR-007). `ignoreClientFaults: false` counts it.
- Exceptions listed in `ignoredExceptions` are neither failures nor
  successes; while half-open they hand the trial permit back.
- `releasePermit()` hands a half-open trial back when the admitted call
  never ran.
- Every state change bumps the circuit's epoch. An outcome admitted under
  another epoch is stale and changes nothing, so a slow call that started
  before the circuit opened cannot close it.

SPEC-001 §3 has the full transition table.

## Shared state and concurrency

`StateStore` has two operations: `load()` returns the snapshot and its
version, `compareAndSet(name, expectedVersion, next)` writes only while the
version is unchanged. A lost race reloads and decides again, up to 16 times;
after that the decision is abandoned with 7122 and the store failure policy
applies.

| Store | Shared by | Use for |
|---|---|---|
| `InMemoryStateStore` | one PHP process | CLI tools, tests, one long-running worker |
| `RedisStateStore` | every process and host reaching one Redis | PHP-FPM and anything with several workers |

Under PHP-FPM, `InMemoryStateStore` starts empty on every request, so the
circuit never opens. `RedisStateStore` keeps one hash per circuit
(`kariricode:circuit-breaker:{name}`, fields `v` and `d`) and writes it with
one Lua script, which Redis runs atomically. Under coroutine runtimes
(Swoole, RoadRunner) give each coroutine its own connection and store
(Spec V4.3.3 §12, errata E-029). Hosts that share a store compare times
taken on different clocks; keep them synchronized (NTP).

## Manual permits

`execute()` is the whole protocol in one call. Callers that cannot hand the
call to `execute()` (a decorator that puts a rate limit between admission
and the call, an asynchronous flow that finishes later) use the
`ManualCircuitBreaker` methods and settle each permit exactly once.

```php
// illustrative — a stage of your pipeline; $breaker, $stage and $next are its
$permit = $breaker->tryAcquirePermit();          // null instead of an exception

if ($permit === null) {
    return $this->skip($stage);                  // open, or every trial in flight
}

if (!$limiter->attempt($key)->allowed) {
    $breaker->releasePermit($permit);            // admitted, but the call will not run
    return $this->throttle($stage);
}

try {
    $output = $processor->process($input);
} catch (Throwable $error) {
    $breaker->recordFailure($permit, $error);    // the configuration decides whether it counts
    throw $error;
}

$breaker->recordSuccess($permit);
```

`acquirePermit()` throws `CircuitOpenException` where `tryAcquirePermit()`
returns null. Settling a permit twice fails with 7131, settling it with
another breaker with 7130; `canSettle($permit)` answers the same question
without throwing (Spec V4.3.3 §8.5).

## Events and observability

| Event | Fields | Published when |
|---|---|---|
| `CircuitOpened` | circuit, previous, epoch, occurredAt | the circuit trips |
| `CircuitHalfOpened` | circuit, epoch, occurredAt | the first trial is admitted |
| `CircuitClosed` | circuit, previous, epoch, occurredAt | every trial succeeded, or `reset()` |
| `CallRejected` | circuit, state (null if unknown), retryAfterSeconds, occurredAt | a call is short-circuited |
| `CallSucceeded` | circuit, durationSeconds, occurredAt | an admitted call returned |
| `CallFailed` | circuit, errorClass, isIgnored, durationSeconds, occurredAt | an admitted call threw |

Durations run from permit to outcome, so rejected calls never dilute latency
percentiles. `CallFailed` carries the error class, never its message. A
listener that throws is logged at error and never changes the call's
outcome. Transitions are logged at warning (to Open) or info, with the
context `circuit`, `from`, `to` and `epoch`.

## Store failure policy

| Policy | Store unreachable at admission | Outcome of that call |
|---|---|---|
| `FailOpen` (default) | the call runs unprotected; warning logged | not recorded (permit epoch -1) |
| `FailClosed` | rejected with 7102; `CallRejected` with state null; error logged | not applicable |

Recording an outcome never throws: a failed write is logged at warning so the
caller always receives the operation's own result or exception. `FailOpen`
is the default because the breaker protects the availability of a
dependency; it is not an access control. When the protected call is itself
a security decision, choose `FailClosed` (Spec V4.3.3 §8.3; ADR-001).

## Configuration

| Option | Default | Range | Meaning |
|---|---|---|---|
| `failureThreshold` | 5 | ≥ 1 | consecutive failures that open the circuit |
| `recoveryTimeout` | 30.0 | (0, 86400] s | Open duration; also the half-open window |
| `halfOpenMaxAttempts` | 1 | [1, 1000] | trial permits; all must succeed |
| `ignoredExceptions` | `[]` | Throwable classes | neither failure nor success |
| `ignoreClientFaults` | `true` | bool | a fault the caller can act on is neither failure nor success (ADR-007) |
| `storeFailurePolicy` | `FailOpen` | `FailOpen`, `FailClosed` | behaviour when the store is down |

`recoveryTimeout` must exceed the operation's own timeout, because a trial
that outlives the window no longer counts. `CircuitInfrastructure` holds
the shared collaborators: `store` (default `InMemoryStateStore`), `clock`
(`SystemClock`), `events` (null) and `logger` (`NullLogger`).
`CircuitBreakerRegistry` holds 256 circuits by default and 4096 at most;
names belong in configuration, never in request data. `RedisStateStore`
takes a TTL in [86400, 2592000] seconds, default 86400.

With a container that implements `KaririCode\Contract\DI\BindableContainer`:

```php
// illustrative — needs your container and a Redis server
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
use KaririCode\CircuitBreaker\Core\Storage\RedisStateStore;
use KaririCode\CircuitBreaker\Provider\CircuitBreakerServiceProvider;

$container->instance(StateStore::class, new RedisStateStore($redis));

$provider = new CircuitBreakerServiceProvider(
    defaults: new CircuitBreakerConfig(failureThreshold: 5),
    capacity: 256,
);
$provider->register($container);

$payments = $container->get(CircuitBreakerRegistry::class)->get('payment-api');
```

The provider reads `StateStore`, `ClockInterface`, `EventDispatcherInterface`
and `LoggerInterface` from the container when bound; a missing `StateStore`
falls back to `InMemoryStateStore` with a warning, and a wrong type fails
with 7117.

kariricode/framework 6.1 boots `CircuitBreakerServiceProvider` without being told: the
package declares it under `extra.kariricode.providers` of its
composer.json, and `PackageManifest` reads it from the installed
packages. An application that needs another configuration passes its own
instance to `PackageManifest::providers()`, which takes the place of the
declared one.

## Limits

- Under heavy contention lost compare-and-set races cost round trips; after 16 in a row the decision falls back to the store failure policy ([ADR-001](docs/adr/ADR-001-versioned-snapshot-and-cas.md)).
- Timeouts use each host's clock: clock skew between hosts shifts when a circuit half-opens ([ADR-001](docs/adr/ADR-001-versioned-snapshot-and-cas.md)).
- `recoveryTimeout` is also the trial window: it must be longer than the protected operation's own timeout, or slow trials are discarded ([ADR-002](docs/adr/ADR-002-consecutive-failures-and-trial-permits.md)).
- A call admitted just before a transition has its outcome ignored ([ADR-002](docs/adr/ADR-002-consecutive-failures-and-trial-permits.md)).

## Architecture

```text
src/
├── Configuration/  CircuitBreakerConfig, CircuitInfrastructure
├── Contract/       StateStore (versioned compare-and-set)
├── Core/           CircuitBreaker, CircuitStateMachine, CallPermit, CircuitBreakerRegistry, SystemClock
│   └── Storage/    InMemoryStateStore, RedisStateStore, SnapshotCodec
├── Enum/           CircuitState, StoreFailurePolicy
├── Event/          six final readonly events
├── Exception/      CbCode and four exceptions on the kariricode/exception bases
├── Provider/       CircuitBreakerServiceProvider (kariricode/contract DI)
└── ValueObject/    CircuitName, CircuitSnapshot, VersionedSnapshot, Admission
```

The package depends on `kariricode/contract` and PSR interfaces, never on
the framework. Consumers type against the contract: Observability against
`Resilience\CircuitBreaker`; DataFlow (asynchronous stages), Async and
ProcessorPipeline (decorators) against `Resilience\ManualCircuitBreaker`.
SPEC-001 §8 lists what each one changes.

## Errors

| Code | `CbCode` case | Exception and factory | Family | Meaning |
|---|---|---|---|---|
| 7100 | `CircuitOpen` | `CircuitOpenException::circuitOpen` | Runtime | circuit Open |
| 7101 | `TrialsExhausted` | `CircuitOpenException::trialsExhausted` | Runtime | half-open, every trial in flight |
| 7102 | `StateUnavailable` | `CircuitOpenException::stateUnavailable` | Runtime | store unreachable under `FailClosed` |
| 7110 | `InvalidCircuitName` | `ConfigurationException::invalidCircuitName` | Configuration | name outside `[A-Za-z0-9._-]{1,64}` |
| 7111 | `InvalidFailureThreshold` | `ConfigurationException::invalidFailureThreshold` | Configuration | threshold below 1 |
| 7112 | `InvalidRecoveryTimeout` | `ConfigurationException::invalidRecoveryTimeout` | Configuration | outside (0, 86400] s, or NaN |
| 7113 | `InvalidHalfOpenMaxAttempts` | `ConfigurationException::invalidHalfOpenMaxAttempts` | Configuration | outside [1, 1000] |
| 7114 | `InvalidIgnoredException` | `ConfigurationException::invalidIgnoredException` | Configuration | not a Throwable class name |
| 7115 | `RegistryCapacityExceeded` | `ConfigurationException::registryCapacityExceeded` | Configuration | registry full |
| 7116 | `ConflictingConfiguration` | `ConfigurationException::conflictingConfiguration` | Configuration | circuit exists with other rules |
| 7117 | `InvalidBinding` | `ConfigurationException::invalidBinding` | Configuration | container entry of the wrong type |
| 7118 | `InvalidRegistryCapacity` | `ConfigurationException::invalidRegistryCapacity` | Configuration | outside [1, 4096] |
| 7119 | `InvalidStoreTtl` | `ConfigurationException::invalidStoreTtl` | Configuration | outside [86400, 2592000] s |
| 7120 | `StoreUnavailable` | `StateStoreException::unavailable` | Runtime | store unreachable |
| 7121 | `CorruptedSnapshot` | `StateStoreException::snapshotNotJson`, `snapshotFormatUnsupported`, `snapshotStateUnknown`, `snapshotCounterInvalid`, `snapshotTimestampInvalid`, `snapshotContradictory`, `snapshotVersionMalformed` | Runtime | entry does not decode |
| 7122 | `ContentionExceeded` | `StateStoreException::contentionExceeded` | Runtime | 16 compare-and-set races lost |
| 7123 | `UnexpectedReply` | `StateStoreException::unexpectedReplyTo`, `serializingConnection` | Runtime | unknown reply or serializing connection |
| 7130 | `ForeignPermit` | `PermitException::foreignPermit` | Validation | permit of another breaker |
| 7131 | `AlreadySettled` | `PermitException::alreadySettled` | Validation | permit settled twice |

Families are the `kariricode/contract` 2.11 exception families; an edge maps
them without knowing this package. The exceptions extend the
`kariricode/exception` base of their family, and `$e->errorCode` is the
`CbCode` case (ADR-006). Messages start with the code (`[CB_7110] …`) and
never repeat a rejected value (errata E-047) nor the store's reply; what a
handler reads, such as the circuit, the wait, a bound or the reply, is a
typed property of the exception (ADR-008). Codes are stable API; message
wording is not.

## Conformance

This revision declares KaririCode Specification 4.8.1, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record, measured on the CI run of the revision, is [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md); the records of earlier versions stay in [docs/quality](docs/quality).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.8.1 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 |
| Error codes | CB 7100–7199 |

## Compatibility

The 29 public types tagged `@api` are covered: within 5.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.8.1 §32.3). A member to be removed is deprecated first, in a minor release, with its replacement named in its `@deprecated` tag, and goes in the next major. Message texts, performance and cache or serialized formats are not part of the promise.

## Development

| Gate (Spec 4.8.1 §29.1) | Command | Budget |
|---|---|---|
| Tests (unit, Redis integration, conformance) | `composer test` | all pass; skipped tests fail CI |
| Conformance alone | `composer test-conformance` | all pass |
| Static analysis | `composer phpstan` | level max, src and tests |
| Static analysis | `composer psalm` | level 1 |
| Coding standard | `composer cs-check` | PER-CS 3.0 |
| Complexity | `composer complexity` | cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 |
| Mutation testing | `composer mutation` | MSI ≥ 80 |
| Security | `composer security` | audit of the runtime and toolchain locks, secret scan, fail-closed suite |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) |

CI also runs `kcode spec:check` and `kcode docs:examples:run`, the checks of
§29.1 that have no Composer script here. `composer perf-cachegrind` counts
the instructions of an admitted call and of a rejection with Valgrind, which
CI does not install, against `tools/quality/devkit-instructions.json`
(ADR-008).

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit):
`kcode init` installs the versions pinned in `devkit.php` into `.kcode/`,
and the scripts run the configs committed at the root (ADR-005).
`composer check` runs style, PHPStan, Psalm, complexity, the three suites
and mutation testing, which needs PCOV or Xdebug; `composer sbom` writes a
CycloneDX 1.5 SBOM. [CONTRIBUTING.md](CONTRIBUTING.md) has the setup;
measured results and open items are in
[docs/quality/QD-V480-COMPLIANCE.md](docs/quality/QD-V480-COMPLIANCE.md).

## Documentation

- [SPEC-001: kariricode/circuit-breaker 4.0.0](docs/spec/SPEC-001-circuit-breaker.md)
- [Architecture decision records](docs/adr) (8)
- [QD-V480-COMPLIANCE: kariricode/circuit-breaker](docs/quality/QD-V480-COMPLIANCE.md)
- [QD-V460-COMPLIANCE: kariricode/circuit-breaker](docs/quality/QD-V460-COMPLIANCE.md)
- [QD-V433-COMPLIANCE: kariricode/circuit-breaker 4.0.0](docs/quality/QD-V433-COMPLIANCE.md)
- [Documentation](docs/README.md)

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/circuit-breaker/issues); pull
requests must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
