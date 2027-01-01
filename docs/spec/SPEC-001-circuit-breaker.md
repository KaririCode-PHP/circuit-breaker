# SPEC-001: kariricode/circuit-breaker 5.x

| Field | Value |
|---|---|
| Status | Accepted |
| Date | 2026-11-27 (revised before the first release) |
| Component | kariricode/circuit-breaker 5.x; kariricode/contract `^2.11`; kariricode/exception `^3.0` |
| Authors | Walmir Silva <walmir.silva@kariricode.org> |
| Standards | ARFA 1.3 level 1 (P1, P4, P5); KaririCode Specification 4.11.0; OWASP ASVS 5.0 level 2 |
| Error codes | 7100–7199, prefix CB (`Exception\CbCode`) |
| PHP | ^8.4 |

## 1. Scope

The package protects calls to one dependency per circuit: it rejects calls
while the dependency is considered unhealthy, probes recovery with a bounded
number of trial calls, and shares that decision across processes through a
state store. It does not time out operations, retry them, limit their
concurrency or provide fallbacks; those belong to the caller.

## 2. Public API

Contract (`kariricode/contract`, namespace `KaririCode\Contract\Resilience`):

| Type | Since | Members |
|---|---|---|
| `CircuitBreaker` | 2.9.0 | `execute(callable $operation): mixed` (`@template T`), `isOpen(): bool` |
| `ManualCircuitBreaker` | 2.10.0 | extends `CircuitBreaker`; `tryAcquirePermit(): ?CallPermit`, `acquirePermit(): CallPermit`, `recordSuccess(CallPermit $permit)`, `recordFailure(CallPermit $permit, Throwable $error)`, `releasePermit(CallPermit $permit)` |
| `CallPermit` | 2.10.0 | marker interface |
| `CallNotPermittedException` | 2.9.0 | `?int $retryAfterSeconds { get; }`; extends `Exception\Runtime` since 2.11.0 |

The package also implements `Exception\Configuration`, `Exception\Runtime`
and `Exception\Validation` (2.11.0), through the bases of
`kariricode/exception`, and `DI\ServiceProvider` (2.11.0).

Package (namespace `KaririCode\CircuitBreaker`):

| Type | Members |
|---|---|
| `Core\CircuitBreaker` | the `ManualCircuitBreaker` methods; `canSettle(CallPermit): bool`; `snapshot(): CircuitSnapshot`; `reset(): void`; `UNRECORDED_EPOCH = -1` |
| `Core\CallPermit` | implements the contract's `CallPermit`; `circuit`, `epoch`, `issuedAt`, `isSettled`; `isIssuedBy()`; `settle()` (internal to the protocol) |
| `Core\CircuitBreakerRegistry` | `get(name, ?config)`, `has()`, `names()`, `count()`; `DEFAULT_CAPACITY = 256` |
| `Core\CircuitStateMachine` | `admit()`, `afterSuccess()`, `afterFailure()`, `afterIgnoredFailure()`, `release()`, `reset()` |
| `Contract\StateStore` | `load(CircuitName): VersionedSnapshot`, `compareAndSet(CircuitName, int, CircuitSnapshot): bool` |
| `Configuration\CircuitBreakerConfig` | `failureThreshold`, `recoveryTimeout`, `halfOpenMaxAttempts`, `ignoredExceptions`, `storeFailurePolicy`, `ignoreClientFaults` (ADR-007); `isIgnored()`, `equals()` |
| `Configuration\CircuitInfrastructure` | `store`, `clock`, `events`, `logger` |
| `Provider\CircuitBreakerServiceProvider` | `register(BindableContainer)`, `boot()` |

Behaviour that the signatures do not show:

- `execute()` is `acquirePermit()`, the operation, then `recordSuccess()` or
  `recordFailure()`; the operation's exception is rethrown unchanged.
- `tryAcquirePermit()` returns null exactly where `acquirePermit()` throws
  (7100, 7101, 7102); both dispatch `CallRejected`.
- `releasePermit()` records nothing; it only hands back a half-open trial
  (§3, rule 17).
- Every permit is settled once, by the instance that issued it; 7130 and
  7131 otherwise. `canSettle()` answers without throwing.
- `isOpen()` never writes; it answers whether the next call would be
  rejected.

## 3. State Machine

State of one circuit: `(state, epoch, changedAt, f, p, k)` with `f`
consecutive failures, `p` trial permits issued, `k` trial successes.
Configuration: threshold `N`, timeout `T`, trial permits `M`. Time `t`.

| # | State | Input | Guard | Next state | Output |
|---|---|---|---|---|---|
| 1 | Closed | admit | — | unchanged | granted |
| 2 | Closed | success | `f = 0` | unchanged | — |
| 3 | Closed | success | `f > 0` | Closed, `f = 0` | — |
| 4 | Closed | failure | `f + 1 < N` | Closed, `f + 1` | — |
| 5 | Closed | failure | `f + 1 ≥ N` | Open, epoch + 1 | CircuitOpened |
| 6 | Open | admit | `t < changedAt + T` | unchanged | rejected 7100 |
| 7 | Open | admit | `t ≥ changedAt + T` | HalfOpen, epoch + 1, `p = 1` | granted, CircuitHalfOpened |
| 7a | HalfOpen | admit | all issued trials returned, `p = k < M` | HalfOpen, `p + 1`, `changedAt = t`, same epoch and successes | granted |
| 8 | HalfOpen | admit | window lapsed with outstanding trials | Open, epoch + 1 | rejected 7100, CircuitOpened |
| 9 | HalfOpen | admit | `p ≥ M` | unchanged | rejected 7101 |
| 10 | HalfOpen | admit | `p < M` | HalfOpen, `p + 1` | granted |
| 11 | HalfOpen | success | window lapsed | Open, epoch + 1 | CircuitOpened |
| 12 | HalfOpen | success | `k + 1 ≥ M` | Closed, epoch + 1 | CircuitClosed |
| 13 | HalfOpen | success | `k + 1 < M` | HalfOpen, `k + 1` | — |
| 14 | HalfOpen | failure | — | Open, epoch + 1 | CircuitOpened |
| 15 | HalfOpen | ignored failure | window lapsed | Open, epoch + 1 | CircuitOpened |
| 16 | HalfOpen | ignored failure | — | HalfOpen, `p = max(k, p − 1)` | — |
| 17 | HalfOpen | release | window open | HalfOpen, `p = max(k, p − 1)` | — |
| 18 | Closed, Open, or HalfOpen with the window lapsed | release | — | unchanged | — |
| 19 | any | outcome or release with permit epoch ≠ epoch | — | unchanged | — |
| 20 | Closed | reset | `f > 0` | Closed, `f = 0` | — |
| 21 | Open / HalfOpen | reset | — | Closed, epoch + 1 | CircuitClosed |

"Window lapsed" means `t − changedAt > T`. Outcomes while Open are ignored;
ignored failures while Closed change nothing. A failure is ignored when its
class is in `ignoredExceptions` or, while `ignoreClientFaults` holds, when
kariricode/exception classifies it as a fault the caller can act on
(ADR-007). Invariants: Closed has
`p = k = 0` and `f < N`; Open has `f = p = k = 0`; HalfOpen has `f = 0`,
`k ≤ p ≤ M` and `k < M`; the epoch grows by exactly one per state change; a
rejection asks for 1 to `ceil(T)` seconds. `CircuitStateMachinePropertyTest`
checks all of them on every snapshot reached by seeded random call
sequences that follow the permit protocol, together with the wire round
trip.

## 4. Storage Protocol

- `load()` returns the snapshot and its version; an unknown or expired
  circuit is `CircuitSnapshot::initial()` at version 0.
- `compareAndSet()` is atomic among all processes sharing the store; it
  writes at `expectedVersion + 1` or returns false without writing.
- `InMemoryStateStore`: array per process; atomic because it has no
  suspension point.
- `RedisStateStore`: hash `kariricode:circuit-breaker:{name}`, fields
  `v` = version (decimal, 1 to 18 digits) and `d` = snapshot JSON. Lua
  compare-and-set with one key (Cluster-safe), `EVALSHA` then `EVAL` only on
  `NOSCRIPT`, `EXPIRE` on each write, TTL in [86 400, 2 592 000] s. A
  connection with `OPT_SERIALIZER` is refused (7123). One connection serves
  one request at a time: under coroutine runtimes, one connection and store
  per coroutine, or one from a pool per call (Spec V4.3.3 §12, E-029).
- Snapshot JSON format 1: `{"fmt":1,"s":state,"e":epoch,"t":changedAt,
  "f":failures,"p":permits,"k":successes}`. Decoding rejects other formats,
  negative or non-integer counters, unknown states, nesting deeper than one
  object and field combinations that break the invariants (7121).

## 5. Failure Semantics

| Failure | Behaviour |
|---|---|
| Store unreachable at admission, `FailOpen` | call runs; permit epoch -1, never recorded; warning log |
| Store unreachable at admission, `FailClosed` | 7102 from `acquirePermit()`, null from `tryAcquirePermit()`; `CallRejected` with null state; error log |
| Store failure while recording or releasing | warning log; the caller sees the operation's own result or exception |
| 16 lost compare-and-set races | 7122, treated as a store failure |
| Corrupted entry, also one with a counter above 10^15 or a time after the year 9999 | 7121, treated as a store failure |
| Listener exception | error log; state already written; call unaffected |
| Permit settled twice / by another instance or implementation | 7131 / 7130 thrown (defects in the calling code) |

`FailOpen` is the default because admission is an availability path, not a
security decision (Spec V4.3.3 §8.3; ADR-001, decision 7). Circuits whose
dependency must not receive unprotected calls use `FailClosed`.

## 6. Events and Logs

Events (all `final readonly`, namespace `Event`): `CircuitOpened(circuit,
previous, epoch, occurredAt)`, `CircuitHalfOpened(circuit, epoch,
occurredAt)`, `CircuitClosed(circuit, previous, epoch, occurredAt)`,
`CallRejected(circuit, ?state, ?retryAfterSeconds, occurredAt)`,
`CallSucceeded(circuit, durationSeconds, occurredAt)`, `CallFailed(circuit,
errorClass, isIgnored, durationSeconds, occurredAt)`. Transition events are
published only by the process whose compare-and-set won. `occurredAt` is
Unix time in seconds from the injected PSR-20 clock. A released permit
publishes nothing.

Logs (PSR-3): transitions at `warning` (to Open) or `info` (others) with
`circuit`, `from`, `to`, `epoch`; store failures at `warning` or `error` with
`circuit`, `code`, `exception`; listener failures at `error` with `circuit`,
`event`, `exception`; the provider's missing-store fallback at `warning`.

## 7. Error Codes

| Code | `CbCode` case | Class | Factory | Family |
|---|---|---|---|---|
| 7100 | CircuitOpen | CircuitOpenException | circuitOpen | Runtime |
| 7101 | TrialsExhausted | CircuitOpenException | trialsExhausted | Runtime |
| 7102 | StateUnavailable | CircuitOpenException | stateUnavailable | Runtime |
| 7110 | InvalidCircuitName | ConfigurationException | invalidCircuitName | Configuration |
| 7111 | InvalidFailureThreshold | ConfigurationException | invalidFailureThreshold | Configuration |
| 7112 | InvalidRecoveryTimeout | ConfigurationException | invalidRecoveryTimeout | Configuration |
| 7113 | InvalidHalfOpenMaxAttempts | ConfigurationException | invalidHalfOpenMaxAttempts | Configuration |
| 7114 | InvalidIgnoredException | ConfigurationException | invalidIgnoredException | Configuration |
| 7115 | RegistryCapacityExceeded | ConfigurationException | registryCapacityExceeded | Configuration |
| 7116 | ConflictingConfiguration | ConfigurationException | conflictingConfiguration | Configuration |
| 7117 | InvalidBinding | ConfigurationException | invalidBinding | Configuration |
| 7118 | InvalidRegistryCapacity | ConfigurationException | invalidRegistryCapacity | Configuration |
| 7119 | InvalidStoreTtl | ConfigurationException | invalidStoreTtl | Configuration |
| 7120 | StoreUnavailable | StateStoreException | unavailable | Runtime |
| 7121 | CorruptedSnapshot | StateStoreException | snapshotNotJson, snapshotFormatUnsupported, snapshotStateUnknown, snapshotCounterInvalid, snapshotTimestampInvalid, snapshotContradictory, snapshotVersionMalformed | Runtime |
| 7122 | ContentionExceeded | StateStoreException | contentionExceeded | Runtime |
| 7123 | UnexpectedReply | StateStoreException | unexpectedReplyTo, serializingConnection | Runtime |
| 7130 | ForeignPermit | PermitException | foreignPermit | Validation |
| 7131 | AlreadySettled | PermitException | alreadySettled | Validation |

7103–7109, 7124–7129 and 7132–7199 are reserved; `CodeBlockRegistryTest`
checks the block against CODE-BLOCKS.md of `kariricode/exception` (ADR-006).
The exceptions extend the `kariricode/exception` bases of their family and
are built only by their factories, one per rule, none taking a text;
`CircuitOpenException` has a private constructor, and the public
constructors the other three inherited from their base are deprecated
until 6.0.0. A factory runs `new self` itself, so the exception reports the
line that threw it (Specification 4.8.1 §8.4, E-074). `$e->errorCode` is the
`CbCode` case and `getCode()` its number. Messages start with the code
(`[CB_7110] …`), quote identifiers with the base's `quote()` (JSON, control
characters escaped, truncated at 128 characters) and never repeat a rejected
value (errata E-047): invalid names, timeouts or classes are described by
the rule they broke, a rejected ignored-exception entry by its position.
The store's reply is never part of a message. What a handler reads is
typed data: the circuit and the wait of a rejection, the circuit of a
permit failure, the position, the capacity, the circuit, the container
entry, the type and the bounds of a configuration failure, and the
circuit, the operation, the field, the attempts and the reply of a store
failure (ADR-008). Codes are stable API; message wording is not.

## 8. Consumer Integration

All consumers depend on `kariricode/contract` ^2.11 only.

**Observability — `CircuitBreakingExporter`.** Already typed as
`?Resilience\CircuitBreaker`; nothing changes. Metrics come from the events:

```php
// illustrative — $listeners and $transitions are your application's
use KaririCode\CircuitBreaker\Event\CallRejected;
use KaririCode\CircuitBreaker\Event\CallSucceeded;
use KaririCode\CircuitBreaker\Event\CircuitOpened;

$listeners->on(CircuitOpened::class, fn(CircuitOpened $e) => $transitions->inc(['circuit' => $e->circuit->value, 'to' => 'open']));
$listeners->on(CallSucceeded::class, fn(CallSucceeded $e) => $latency->observe($e->durationSeconds, ['circuit' => $e->circuit->value]));
$listeners->on(CallRejected::class, fn(CallRejected $e) => $rejected->inc(['circuit' => $e->circuit->value]));
```

Labels are circuit names and error classes, both bounded (registry capacity,
class list); never exception messages.

**DataFlow 5.0 — asynchronous stages.** Type the bridge as
`ManualCircuitBreaker`. A stage takes a permit when it is scheduled
(`tryAcquirePermit()` to skip, `acquirePermit()` to fail with 7100–7102),
then settles it when the stage completes: `recordSuccess()`,
`recordFailure()` with the stage's Throwable, or `releasePermit()` when the
stage is cancelled before it runs. The codes stay inside the 7100–7199 block
DataFlow's error map reserves for this package.

**Async — `CircuitBreakerBridge`.** Replace the `object` parameter with
`Resilience\CircuitBreaker`; `execute()` stays synchronous inside the task.
Work that completes later (a promise) uses `ManualCircuitBreaker` and
settles the permit in the completion callbacks.

**ProcessorPipeline — resilience decorators.** A decorator typed against
`ManualCircuitBreaker` (and optionally `RateLimiter`) follows the contract's
example:

```php
// illustrative — a stage of your pipeline
$permit = $breaker->tryAcquirePermit();
if ($permit === null) {
    return $this->skip($stage);
}
if (!$limiter->attempt($key)->allowed) {
    $breaker->releasePermit($permit);
    return $this->throttle($stage);
}
try {
    $output = $processor->process($input);
} catch (Throwable $error) {
    $breaker->recordFailure($permit, $error);
    throw $error;
}
$breaker->recordSuccess($permit);
```

**HTTP edge.** Map `CallNotPermittedException` to `503 Service Unavailable`
with a `Retry-After` header in delay-seconds:

```php
// illustrative — the catch branch of the stage above
catch (CallNotPermittedException $rejected) {
    return $responses->createResponse(503)
        ->withHeader('Retry-After', (string) ($rejected->retryAfterSeconds ?? 1));
}
```

RFC 9110 §15.6.4 defines 503 for temporary overload or maintenance and lets
the server indicate the delay through `Retry-After`; §10.2.3 defines the
delay-seconds form. `retryAfterSeconds` is null only for 7102 (state
unknown); `1` is then a conservative hint. Other exceptions follow the edge's
family mapping (§7).

## 9. Property Hooks (E-040)

Spec V4.3.3 errata E-040 keeps property hooks out of readonly classes. PHP
rejects them at compile time; measured on PHP 8.4.23 (CLI, static build):

| Declaration | Result |
|---|---|
| `final readonly class` with a virtual `get`-hooked property | `Fatal error: Hooked properties cannot be readonly` |
| `final readonly class` with a promoted `get`-hooked property | `Fatal error: Hooked properties cannot be readonly` |
| `final class` (not readonly) with a virtual `get` hook | runs |

Readonly types in this package (configuration, value objects, events, the
state machine, the stores and the provider) expose derived values through
methods. `ArfaConformanceTest::readonlyClassesDeclareNoPropertyHooksPerErrataE040`
checks every readonly class with `ReflectionProperty::hasHooks()`.

An interface property declared `{ get; }` is satisfied by a `readonly`
property (`CallNotPermittedException::$retryAfterSeconds`, implemented by
`CircuitOpenException`), so contracts may keep property requirements.

## 10. ARFA 1.3 and Spec V4.3.3 Mapping

Level 1 requires P1, P4 and P5; P2 and P3 are not claimed (ADR-001,
ADR-002).

| Rule | How this package meets it | Verified by |
|---|---|---|
| P1 Immutable State Transformation | immutable snapshots; pure `CircuitStateMachine`; final readonly data types | property-based test; conformance |
| P4 Protocol Agnosticism | no transport data in exceptions; edges map families | conformance; §8 |
| P5 Continuous Observability | one event per transition; call events; structured logs | `CircuitBreakerTest` |
| §8.1, §8.4 exceptions | one contract family per exception, through the `kariricode/exception` bases; codes in `CbCode`, block 7100–7199 as registered; named constructors only | `ExceptionFamiliesTest`; `CodeBlockRegistryTest`; conformance |
| §8.3 fail closed on security paths | admission is an availability path; `FailClosed` available per circuit | fail-closed suite; ADR-001 |
| §8.5 `canX()` queries | `canSettle()` for 7130/7131 | `CircuitBreakerTest` |
| §10 enums | `CircuitState` backed (persisted); `StoreFailurePolicy` pure | code review |
| §12, E-029 concurrency | compare-and-set; one Redis connection per coroutine | `CircuitBreakerTest`; Redis tests; documentation |
| §13 complexity | cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 (1 baselined) | `composer complexity`; `composer phpstan` |
| §17 comments C1–C5 | every type documents role, preconditions or thread-safety, side effects, example, references | conformance |
| §19 testing | unit, Redis integration, seeded property-based tests, mutation testing | `composer test`, `composer mutation` |
| §29.1 gates | eight Composer scripts | QD-V433-COMPLIANCE |
| §30 named arguments | every call in `src` with three or more arguments names them, except `sprintf` and ext-redis | conformance (php-parser) |
| §31 layout | `Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`, `Event`, `Provider`, plus `Enum` and `Storage` | code review |
| §32 supply chain | committed lock, SBOM, actions pinned by SHA, kcode by SHA-256, audit of both locks, secret scan | conformance; `composer security` |
| E-040 | no property hooks in readonly classes | conformance |
| E-044 | `extra.kariricode`: arfa 1.3 level 1, asvs 5.0 level 2, spec 4.11.0 | conformance |
| E-045 | PER-CS 3.0 rule set (no 3.1 set in PHP-CS-Fixer v3.95.27) | `composer cs-check`; gap in QD |
| E-047 | messages state the rule, never the rejected value | `ExceptionFamiliesTest`, `CircuitNameTest`, `CircuitBreakerConfigTest` |

## 11. Limitations

- Only consecutive failures trip the circuit; failure-rate and slow-call
  triggers are deferred (ADR-002).
- Every counted failure is a store write; a healthy call is one read.
- Clock skew between hosts shifts timeouts by the skew.
- An entry that expires while a process holds its version could suffer ABA
  (ADR-001); the one-day minimum TTL makes it practically unreachable.
- The breaker does not bound call duration or concurrency; pair it with
  client timeouts and a bulkhead.
- `FailOpen`, the default, gives no protection while the store is down.
- `InMemoryStateStore` under PHP-FPM never accumulates failures.

## 12. File Inventory

| Path | Contents |
|---|---|
| `src/Contract/` | `StateStore` |
| `src/Core/` | `CircuitBreaker`, `CircuitStateMachine`, `CallPermit`, `CircuitBreakerRegistry`, `SystemClock` |
| `src/Configuration/` | `CircuitBreakerConfig`, `CircuitInfrastructure` |
| `src/ValueObject/` | `CircuitName`, `CircuitSnapshot`, `VersionedSnapshot`, `Admission` |
| `src/Enum/` | `CircuitState`, `StoreFailurePolicy` |
| `src/Event/` | `CircuitOpened`, `CircuitHalfOpened`, `CircuitClosed`, `CallRejected`, `CallSucceeded`, `CallFailed` |
| `src/Exception/` | `CbCode`, `CircuitOpenException`, `ConfigurationException`, `StateStoreException`, `PermitException` |
| `src/Core/Storage/` | `InMemoryStateStore`, `RedisStateStore`, `SnapshotCodec` |
| `src/Provider/` | `CircuitBreakerServiceProvider` |
| `tests/Unit/` | breaker (manual permits, fail-closed group), state machine (property-based), registry, configuration, name, exceptions, codec, in-memory store, clock, provider |
| `tests/Integration/` | `RedisStateStoreTest` (needs `REDIS_HOST`) |
| `tests/Conformance/` | `ArfaConformanceTest`, `CodeBlockRegistryTest`, `ExceptionShapeTest`, `NamedArgumentsTest`, `ProjectStructureTest`, `TestNamesTest` |
| `tests/Support/` | test doubles; a `Contract\DI\BindableContainer` for the provider tests |
| `tools/` | the complexity baseline, the instruction lanes and their baseline |
| `.github/workflows/ci.yml` | gates with mutation testing (PHP 8.4), the suites on the lowest dependencies (PHP 8.5), dependency review; pinned by SHA |
| `docs/` | this specification, ADR-001–008, the quality records, security |

## 13. References

- Fowler, M. (2014). *CircuitBreaker*. martinfowler.com.
- Nygard, M. T. (2018). *Release It!* (2nd ed.). Pragmatic Bookshelf.
- Resilience4j documentation, "CircuitBreaker".
- Redis documentation, "Scripting with Lua" and "EVALSHA".
- Kleppmann, M. (2017). *Designing Data-Intensive Applications*. O'Reilly.
- Herlihy, M. (1991). Wait-free synchronization. *ACM TOPLAS* 13(1).
- IETF RFC 9110, *HTTP Semantics* (2022), §10.2.3 and §15.6.4.
- PHP-FIG PSR-3, PSR-14, PSR-20.
- PHP manual, "Property Hooks"; PHP RFC "Property Hooks".
- `kariricode/contract` 2.11.0, SPEC-001 §2 and §8.4.
- `kariricode/exception`, CODE-BLOCKS.md.
- KaririCode Spec V4.3.3 and errata E-029, E-040, E-044, E-045, E-047.
