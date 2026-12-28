# Changelog

All notable changes to `kariricode/circuit-breaker` are documented here.
The format follows Keep a Changelog 1.1.0; versions follow Semantic
Versioning 2.0.0.

## [Unreleased]

### Changed

- Support the released Exception 3.0 family while preserving Exception
  2.1 compatibility. The existing public circuit-breaker API and runtime
  implementation are unchanged.

- Adopt the admitted KaririCode DevKit 1.14.0 and its first-party cognitive
  complexity checks (Specification 4.10.1, E-099), replacing the abandoned
  external rule. CI PHAR pins and the tool lock are updated; the analysis
  scope and complexity limits are unchanged.

- Refresh the instruction baseline exclusively from unchanged main
  `5933d56fa6338153369862c64d23d4a185e1a29e` using the governed
  DevKit command, PHP 8.4.28 and Valgrind 3.24.0. Same-path A/B
  measurements are identical for all four lanes; the original baseline
  no longer reproduces within 1% on this build. The workload, modes,
  runtime lock and tolerance are unchanged.

### Documentation

- The README opens with what the library is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101).
- `Contract\StateStore` and the README say that a store must keep the parameter
  names of the interface, because the breaker calls it with named arguments.
- SPEC-001 and the threat model describe 5.x and the dependency ranges of
  `composer.json`; the threat model gives the security contact of `SECURITY.md`.

## [5.2.1] - 2026-12-20

### Documentation

- Route private vulnerability reports to security@kariricode.org and clarify the
  support boundaries in `SECURITY.md`. No runtime changes.

## [5.2.0] - 2026-12-18

### Added

- `CircuitBreakerServiceProvider` is declared under `extra.kariricode.providers` of composer.json,
  so kariricode/framework 6.1 boots it when the package is installed
  (framework ADR-021); an application that builds it with its own
  configuration passes that instance, which takes the place of the
  declared class.

## [5.1.0] — 2026-12-17

Conformance with KaririCode Specification 4.8.1 (ADR-008). Nothing a 5.0
caller uses is removed.

### Added

- `StateStoreException::snapshotNotJson()`, `snapshotFormatUnsupported()`,
  `snapshotStateUnknown()`, `snapshotCounterInvalid()`,
  `snapshotTimestampInvalid()`, `snapshotContradictory()`,
  `snapshotVersionMalformed()`, `unexpectedReplyTo()` and
  `serializingConnection()`: one named constructor per rule, none taking a
  text.
- Typed failure data: `PermitException::$circuit`;
  `ConfigurationException::$position`, `$capacity`, `$circuit`, `$entryId`,
  `$actualType`, `$minimum` and `$maximum`; `StateStoreException::$circuit`,
  `$operation`, `$field`, `$attempts` and `$reply`.
- Instruction lanes `circuit-breaker-execute` and `circuit-breaker-reject`,
  with their baseline in `tools/quality/devkit-instructions.json` and
  `composer perf-cachegrind` (§13.4). An admitted call counts the same
  instructions as in 5.0.0; a rejection counts 3.1% fewer, 2.7% under the
  JIT.
- `ExceptionShapeTest` and `TestNamesTest` in the conformance suite.

### Changed

- The message of an unexpected reply of the store names the operation and
  no longer repeats the reply, which is `$reply`; a serializing Redis
  connection says what to set. The other messages do not change. Messages
  are not part of the compatibility promise (§32.3).
- A rejection is built where `acquirePermit()` throws it, and a corrupted
  snapshot where it is found, so each reports that line (E-074);
  `tryAcquirePermit()` no longer builds an exception it discards.
- `CircuitBreakerConfig` checks the ignored exceptions without a
  `@psalm-suppress` (E-077).
- One test takes a name without the `test` prefix (§19.8).
- CI runs KaririCode Devkit 1.9.0 from its release PHAR, checked by SHA-256;
  `composer.json` declares Specification 4.8.1.

### Deprecated

- `StateStoreException::corruptedSnapshot()` and `unexpectedReply()`, which
  take their text from the caller: use the named constructor of the rule.
  Both go in 6.0.0.
- The public constructors of `ConfigurationException`, `PermitException`
  and `StateStoreException`, inherited from their `kariricode/exception`
  base: each class now declares it with `@deprecated 5.1.0 Private in
  6.0.0`. Build them through their named constructors.

## [5.0.0] — 2026-12-16

The folders of `src/` follow the project structure of the KaririCode
Specification (§31). No behaviour changes: the moved classes keep their
names and their code, and only their namespaces change.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folder of the domain moves under `Core/`. Update the imports:

  | 4.x | 5.0 |
  |---|---|
  | `KaririCode\CircuitBreaker\Storage\` | `KaririCode\CircuitBreaker\Core\Storage\` |

- The tests mirror the new folders.
- `NamedArgumentsTest` keeps §30 on every run; the two ext-redis calls
  of `RedisStateStore` stay positional, listed in the test with their
  reason: phpredis and the analysers disagree on their parameter names.
- The lock moves to kariricode/contract 2.16.0 and kariricode/exception
  2.1.10.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31, and `NamedArgumentsTest.php` keeps the calls
  to §30, on every run.

## [4.1.0] — 2026-12-12

### Changed

- A fault the caller can act on no longer counts toward opening the
  circuit: `CircuitBreakerConfig::isIgnored()` is also true when
  kariricode/exception classifies the Throwable as Validation, Protocol,
  NotFound, Unauthenticated, PermissionDenied, Conflict or
  ResourceExhausted, as KaririCode Specification ADR-001 asks (decision
  4; ADR-007). Such a failure is neither a failure nor a success, like a
  class in `ignoredExceptions`.
- Requires kariricode/exception `^2.1`.

### Added

- `CircuitBreakerConfig::$ignoreClientFaults` (default `true`);
  `false` keeps counting client faults as failures. `equals()` compares it.

## [4.0.0] — 2026-11-27

Rewrite after a deep review of 3.1, which was never published. 4.0.0 is not
source-compatible with 3.1. This entry was revised before release against
`kariricode/contract` 2.11.0 and KaririCode Spec V4.3.3, and again for
`kariricode/exception` 2.0 and KaririCode Devkit (ADR-005, ADR-006); the
earlier 4.0.0 draft (contract 2.9.0) was never published either.

### Breaking

- The public API is the contract's: `execute(callable)` and `isOpen()` from
  `Resilience\CircuitBreaker`, plus `tryAcquirePermit()`, `acquirePermit()`,
  `recordSuccess()`, `recordFailure()` and `releasePermit()` from
  `Resilience\ManualCircuitBreaker` (`kariricode/contract` ^2.11). 3.1's
  `call($name, $operation, fallback: …)` is gone: one breaker per circuit,
  obtained from `CircuitBreakerRegistry::get()`.
- Rejections throw `CircuitOpenException`, which implements
  `CallNotPermittedException` (family Runtime) and exposes
  `retryAfterSeconds`. `getRetryAfter()`, `toArray()` and the embedded HTTP
  503 status were removed (ARFA 1.3 P4).
- Every exception implements exactly one `kariricode/contract` exception
  family: Runtime (7100–7102, 7120–7123), Configuration (7110–7119),
  Validation (7130–7131). All codes moved into the reserved block 7100–7199.
- The exceptions extend the `kariricode/exception` 2.0 base of their family
  and carry a `CbCode` case in `$e->errorCode`; `getCode()` still returns
  the number. `ConfigurationException` extends `\InvalidArgumentException`
  and `PermitException` `\DomainException` through their bases; the review
  draft had all four under `\RuntimeException` (ADR-006).
- Messages start with the code (`[CB_7110] …`) and no longer repeat the
  rejected value (Spec V4.3.3 errata E-047); factories that used to take the
  rejected value no longer do.
- Storage contract replaced: `StateStorage` (per-field get, set, increment
  and state compare-and-swap) became `StateStore` (`load()` plus
  `compareAndSet()` of one versioned snapshot). The Redis layout changed to
  one hash per circuit; 3.1 keys are not read.
- `CircuitBreakerServiceProvider` implements `Contract\DI\ServiceProvider`
  and registers into any `Contract\DI\BindableContainer`; `kariricode/framework`
  is neither required nor suggested any more.
- Events renamed to the past tense and made `final readonly`
  (`CircuitOpenedEvent` → `CircuitOpened`, and so on).
- `CircuitBreakerConfig` is now `failureThreshold`, `recoveryTimeout`,
  `halfOpenMaxAttempts`, `ignoredExceptions`, `storeFailurePolicy`;
  `successThreshold` was replaced by trial permits that must all succeed.

### Added

- `ManualCircuitBreaker`: `tryAcquirePermit()` returns null where
  `acquirePermit()` throws; `releasePermit()` frees a half-open trial of the
  same epoch when the admitted call never ran; `canSettle()` is the query
  paired with the 7130/7131 guards (Spec V4.3.3 §8.5). `Core\CallPermit`
  implements the contract's `CallPermit`.
- `CircuitStateMachine`: pure transition rules with epochs (ADR-002).
- Versioned snapshots written only by compare-and-set, with a retry loop and
  one event per transition (ADR-001).
- Half-open trial permits and a bounded trial window.
- `StoreFailurePolicy` (`FailOpen`, `FailClosed`).
- `RedisStateStore`: Lua compare-and-set, `EVALSHA` with `EVAL` fallback on
  `NOSCRIPT`, validated TTL, rejection of serializing connections.
- `SnapshotCodec` (JSON format 1) and `InMemoryStateStore`.
- `CircuitBreakerRegistry` (bounded, rejects conflicting configurations).
- `CbCode`, the code enum: prefix CB, block 7100–7199 as registered in
  CODE-BLOCKS.md of `kariricode/exception`, which `CodeBlockRegistryTest`
  reads (ADR-006).
- `ignoredExceptions`, PSR-20 clock (`SystemClock`), events `CallRejected`,
  `CallSucceeded`, `CallFailed`.
- Quality gates of Spec V4.3.3 §29.1 as Composer scripts, run through
  KaririCode Devkit with the committed configs (ADR-005): `test`,
  `test-conformance`, `phpstan` (level max, src, tests and tools), `psalm`
  (level 1), `cs-check` (PER-CS 3.0), `complexity` (the ecosystem's
  `tools/complexity.php` and cognitive complexity through PHPStan),
  `mutation` (MSI ≥ 80), `security` (audit of the runtime and toolchain
  locks, secret scan, fail-closed suite), plus `sbom` (CycloneDX 1.5) and
  `check`.
- CI workflow with actions pinned by commit SHA, kcode by SHA-256 and the
  Redis image by digest; the suites also run on PHP 8.5 with the lowest
  dependencies; `.gitattributes` keeps tests, tools and CI out of dist
  archives.
- Tests: unit, seeded property-based tests of the state machine, circuit
  names and codec, Redis integration, conformance, and the `fail-closed`
  group.
- ADR-001 to ADR-006, SPEC-001, QD-V433-COMPLIANCE, SECURITY and
  CONTRIBUTING.

### Changed

- The failure threshold now counts across every process sharing the store;
  in 3.1 it counted per worker.
- Half-open closes only when every trial succeeds; one failure reopens.
- Telemetry leaves through PSR-14 events and PSR-3 logs; latency covers
  admitted calls only.
- Listener exceptions are logged instead of breaking the protected call.
- Circuit names are validated once, with a `\z` anchor.
- `CircuitBreakerRegistry::names()` reads names from the breakers, so a
  numeric name such as `"123"` stays a string.
- Docblocks meet the five comment criteria (Spec V4.3.3 §17); call sites
  with three or more arguments name them (§30); `composer.json` declares
  `extra.kariricode` with `arfa`, `asvs`, `spec` (errata E-044) and the
  error-code range.
- Runtime dependencies: `kariricode/contract` ^2.11, `kariricode/exception`
  ^2.0.2, `psr/clock`, `psr/event-dispatcher` and `psr/log`. `composer.lock`
  is committed with the runtime only; the toolchain is no longer in
  `require-dev`.

### Fixed

- 3.1 could not load or failed on first use: a `?callable` typed property;
  `Contract\CircuitBreaker` extending `Processor` and `FlowStep` without
  implementing them; `new ReactiveFlow()` on an interface; private methods
  called from `AsyncCircuitBreaker`; `new CircuitMetrics()` without its
  required name; a subscriber typed with the wrong event; `$this->logger`
  missing in `CircuitCacheDecorator`; tests using a missing config key, a
  missing import and `Psr\Log\Test\TestLogger` (absent from psr/log 3).
- 3.1 logic: state classes never used, so half-open admitted every call; the
  shared failure counter was written but never read; `CLOSED` cached forever
  per worker; transitions written last-write-wins, duplicating events; one
  extra success needed to close; `AdaptiveCircuitPolicy` raised the threshold
  as errors grew; rejections diluted the P95; `CircuitFlowStep` protected
  `fn() => $state`; `"api\n"` accepted as a circuit name; the provider fell
  back from Redis to memory silently.
- `recoveryTimeout: NAN` was accepted by the configuration.

### Removed

- `ArfaBridge`, `CircuitFlowStep`, `AsyncCircuitBreaker`, `DpoCircuitAdapter`,
  `CircuitCacheDecorator`: consumers type against the contract (ADR-003).
- `CircuitMetricsCollector` and `CircuitMetrics`: telemetry is event-based.
- `AdaptiveCircuitPolicy` (inverted signal, measured host load instead of the
  dependency).
- `CacheStateStorage`: PSR-16 offers no compare-and-set.
- `ClosedState`, `OpenState`, `HalfOpenState`: replaced by the state machine.
- The `psr/container` requirement and the `kariricode/framework` suggestion.
- `CircuitBreakerException`, the abstract root of the review draft, with its
  code constants: the exceptions extend the `kariricode/exception` bases and
  the codes are `CbCode` cases (ADR-006).
- The `kariricode/contract` 2.9.0 patch that shipped with the draft: the
  contract carries these types since 2.9.0 and `ManualCircuitBreaker` since
  2.10.0.
- Unmeasured claims from 3.x documentation (scores, throughput figures,
  CVE/CVSS labels).
