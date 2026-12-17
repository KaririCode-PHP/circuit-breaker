# ADR-008: Specification 4.8.1: one rule per named constructor, typed failure data, rejections built where they are thrown, instruction lanes

- **Status:** Accepted; amends ADR-006 (the shape of the exceptions)
- **Date:** 2026-12-17
- **Component:** kariricode/circuit-breaker 5.1.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>
- **Standards:** KaririCode Specification 4.8.1 §8.4, §13.4, §19.8, §29.2, §32.3, §33; errata E-047, E-073, E-074, E-077, E-078, E-091, E-093, E-094
- **Related:** ADR-001; ADR-006

## Context

KaririCode Specification 4.8.1 gives a failure class its shape (§8.4,
E-073, E-074): a `final` class on the base of its family, whose constructor
is private and fixes one code; one named constructor per rule, which takes
no part of its text from the caller; what a handler needs in typed
properties; and the exception built at the line that throws it, which
`kariricode/exception` 2.0.6 and later then reports. An inline override of
an analyser is fixed at its source or names the tool limitation beside it
(E-077), and a component on the request path declares instruction lanes
(§13.4, E-078). `kariricode/exception`, whose bases this package extends,
quotes the identifiers that help an operator, such as a circuit, with
`quote()`, and asks a class that inherited the public constructor of its
base to declare it deprecated in its next minor release and make it private
in its next major (its SPEC-001 §2.3 and §4, ADR-006).

5.0.0 met most of it. Two named constructors took a text, and the survey of
the specification counted them (proof checklist E23):
`StateStoreException::corruptedSnapshot($reason)`, called with seven
different reasons, and `unexpectedReply($detail)`, which wrote the store's
reply into the message. The breaker built its rejections in the private
methods `reject()` and `admitWithoutStore()`, and `SnapshotCodec` built its
failures in `corrupted()`, so each reported the line of the helper, not the
line that threw it. `ConfigurationException`, `PermitException` and
`StateStoreException` inherited the public constructor of their base, and
only `CircuitOpenException` gave a handler typed data. One
`@psalm-suppress` gave a reason that is not a limitation of the tool, and
`execute()`, which a service calls on every request it serves, had no lane.

## Decision

1. **One rule per named constructor.** `corruptedSnapshot($reason)` gives
   way to `snapshotNotJson()`, `snapshotFormatUnsupported()`,
   `snapshotStateUnknown()`, `snapshotCounterInvalid()`,
   `snapshotTimestampInvalid()`, `snapshotContradictory()` and
   `snapshotVersionMalformed()`, each writing the message the matching
   reason wrote in 5.0.0. `unexpectedReply($detail)` gives way to
   `unexpectedReplyTo($operation, $reply)`, whose message names the
   operation and leaves the reply out, and `serializingConnection()`. The
   two that take a text are deprecated until 6.0.0 and keep their messages.
   The other messages do not change: they quote the circuit, as
   `kariricode/exception` teaches, and never repeat a rejected value
   (E-047).
2. **Typed failure data.** What a handler reads is a property:

   | Exception | Typed data |
   |---|---|
   | `CircuitOpenException` | `$circuit`, `$retryAfterSeconds` (since 4.0.0) |
   | `PermitException` | `$circuit` |
   | `ConfigurationException` | `$position`, `$capacity`, `$circuit`, `$entryId`, `$actualType`, `$minimum`, `$maximum` |
   | `StateStoreException` | `$circuit`, `$operation`, `$field`, `$attempts`, `$reply` |

   The properties are `public private(set)`: the classes keep the public
   constructor of their base, so a named constructor sets them after
   `new self`.
3. **Constructors.** `ConfigurationException`, `PermitException` and
   `StateStoreException` declare the constructor they inherited, with
   `@deprecated 5.1.0 Private in 6.0.0`, as `kariricode/exception` 2.2.0
   does with its own; 6.0.0 makes it private. `ExceptionShapeTest` lists
   the three.
4. **Built where it is thrown.** `admit()` returns the permit, the refused
   admission or the store failure; `acquirePermit()` builds the
   `CircuitOpenException` in its `throw`, and `tryAcquirePermit()` returns
   null without building one. `SnapshotCodec` and `RedisStateStore` call the
   named constructor of each rule at the line that finds the fault. Every
   named constructor runs `new self` itself, which `kariricode/exception`
   needs to report the caller's line; `ExceptionShapeTest` builds each one
   from the test and requires the test's line.
5. **Inline overrides.** `CircuitBreakerConfig` checks an entry of
   `ignoredExceptions` with `isThrowableClass(mixed $class)`: `list<string>`
   is a docblock type that PHP does not enforce, and a check that declares
   it reads anything contradicts no type, so the
   `@psalm-suppress DocblockTypeContradiction` goes.
6. **What waits for 6.0.0.** A class for each failure:
   `CircuitOpenException` carries three codes, `ConfigurationException` ten,
   `StateStoreException` four and `PermitException` two
   (`ExceptionShapeTest` lists them exactly); the private constructors; the
   removal of the two deprecated named constructors.
7. **Instruction lanes.** `circuit-breaker-execute` makes 1,000 calls per
   pass through four closed circuits of a registry;
   `circuit-breaker-reject` makes 1,000 calls per pass through an open
   circuit and catches each `CircuitOpenException`. Both use the in-memory
   store and a clock that stands still (`tools/quality/lane-support.php`),
   read every result (E-094) and fail when a count differs from the
   expected one. `tools/quality/devkit-instructions.json` holds the
   baseline, instructions per steady pass on PHP 8.4.28:

   | Lane / mode | 5.1.0 (baseline) | 5.0.0, same lanes |
   |---|---|---|
   | circuit-breaker-execute / opcache | 40,013,092 | 40,023,092 |
   | circuit-breaker-execute / jit | 33,235,407 | 33,239,407 |
   | circuit-breaker-reject / opcache | 36,003,092 | 37,164,092 |
   | circuit-breaker-reject / jit | 30,615,407 | 31,454,407 |

   A rejection costs 3.1% fewer instructions than in 5.0.0, 2.7% under the
   JIT, now that `acquirePermit()` builds it with a shorter stack. The runs
   set `opcache.file_update_protection=0` through `PHP_INI_SCAN_DIR`: with
   its default of 2 seconds, Devkit 1.9.0 can count about 240,000 more
   instructions in the first lane of a run.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Messages with no data at all, the circuit and the wait included | an operator who reads a log line could no longer tell which circuit rejected the call, which `kariricode/exception` quotes the circuit for; a rejection would cost 18% fewer instructions, a saving of microseconds on a call that runs no operation |
| Private constructors in 5.1.0 | `new` on the three classes would break inside 5.x (§32.3), which `kariricode/exception` ADR-006 rejects for its own classes |
| Build the rejection in `admit()` and throw it in `acquirePermit()` | the exception would report the line of the helper (E-074), and `tryAcquirePermit()` would build an exception only to discard it |
| The system clock in the lanes | formatting a new microsecond on each read moved the counts by up to 0.4% between runs |

## Consequences

- A handler reads the typed data; messages are not part of the
  compatibility promise (§32.3), and only the two about the store's reply
  change.
- A rejection reports the line of `acquirePermit()` that threw it, and a
  corrupted snapshot the line of `SnapshotCodec` that found it.
- `composer perf-cachegrind` gates the cost of an admitted call and of a
  rejection, where Valgrind is installed.
- The system clock, which the lanes leave out, costs about 19,000
  instructions per admitted call on PHP 8.4.28, a third of the call: the
  breaker reads it four times, and each read builds a `DateTimeImmutable`
  and a `DateTimeZone`. A later release can read it twice, once at
  admission and once at the outcome.

## ARFA 1.3

The level 1 claims do not change. P4 still holds: an edge maps a rejection
by its family and reads `$retryAfterSeconds` for `Retry-After`; nothing it
needs is parsed out of a message.

## References

- KaririCode Specification 4.8.1 §8.4, §13.4, §29.2, §32.3, §33; errata
  E-047, E-073, E-074, E-077, E-078, E-094; proof checklist E23.
- `kariricode/exception` SPEC-001 §2.1, §2.3 and §4; its ADR-006, the shape
  of a failure class.
- ADR-001, ADR-006.
