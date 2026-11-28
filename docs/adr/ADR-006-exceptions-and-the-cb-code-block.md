# ADR-006: Exceptions on the kariricode/exception bases, codes in CbCode

- **Status:** Accepted; amends ADR-003, decisions 2 and 3 (the family of each exception stays)
- **Date:** 2026-11-27
- **Component:** kariricode/circuit-breaker 4.0.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

## Context

ADR-003 gave each exception one `kariricode/contract` family and a code in
7100–7199. The implementation had an abstract `CircuitBreakerException`
root that held the codes as class constants, a local `tagged()` that put
`[CB_71xx]` in front of each message and a local `quote()` built on
`json_encode()`.

kariricode/exception 2.0 now provides all of that for the ecosystem:

- abstract bases for the six families (`ConfigurationException`,
  `RuntimeException`, `ValidationException` and the others), each
  implementing its contract family and extending the matching SPL
  exception;
- the `ErrorCode` interface for a code enum, with `prefix()` and `block()`,
  and `ErrorCodeTable`, which checks that every case sits in the block;
- the `[PREFIX_code]` message prefix and `quote()`, which escapes control
  characters and truncates at 128 characters;
- CODE-BLOCKS.md, the registry of record for code blocks (Spec V4.3.3
  §8.4). Since 2.0.2 it lists 7100–7199 for kariricode/circuit-breaker under
  the prefix CB, status claimed.

kariricode/async-primitives made the same move with its AP block
(ADR-007 there).

## Decision

1. **`CbCode` holds the codes.** An int-backed enum implementing
   `ErrorCode`, `prefix()` CB, `block()` 7100–7199, one case per outcome:

   | Range | Area | Cases |
   |---|---|---|
   | 7100–7109 | rejections | `CircuitOpen` 7100, `TrialsExhausted` 7101, `StateUnavailable` 7102 |
   | 7110–7119 | configuration | `InvalidCircuitName` 7110, `InvalidFailureThreshold` 7111, `InvalidRecoveryTimeout` 7112, `InvalidHalfOpenMaxAttempts` 7113, `InvalidIgnoredException` 7114, `RegistryCapacityExceeded` 7115, `ConflictingConfiguration` 7116, `InvalidBinding` 7117, `InvalidRegistryCapacity` 7118, `InvalidStoreTtl` 7119 |
   | 7120–7129 | state store | `StoreUnavailable` 7120, `CorruptedSnapshot` 7121, `ContentionExceeded` 7122, `UnexpectedReply` 7123 |
   | 7130–7139 | permits | `ForeignPermit` 7130, `AlreadySettled` 7131 |

   7103–7109, 7124–7129, 7132–7139 and 7140–7199 stay free.
2. **The exceptions extend the family bases.** Each keeps the family
   ADR-003 chose:

   | Exception | Base (kariricode/exception) | Family |
   |---|---|---|
   | `CircuitOpenException` | `RuntimeException`, plus the contract's `CallNotPermittedException` | Runtime |
   | `ConfigurationException` | `ConfigurationException` | Configuration |
   | `StateStoreException` | `RuntimeException` | Runtime |
   | `PermitException` | `ValidationException` | Validation |

   `CircuitBreakerException`, the code constants, `tagged()` and the local
   `quote()` are removed.
3. **Named constructors only.** Callers build each exception through its
   factories; the conformance suite rejects `new` outside the class.
   `CircuitOpenException` keeps a private constructor with five
   parameters: the code, message and previous exception every exception
   carries, plus `circuit` and `retryAfterSeconds`, the fields the
   contract's `CallNotPermittedException` publishes. The complexity
   baseline lists it with that reason.
4. **Handlers branch on the code or the family.** `$e->errorCode` is a
   `CbCode`; `getCode()` still returns the number. Messages keep the form
   `[CB_7110] …` and never repeat a rejected value (errata E-047).
5. **The registry is checked.** `CodeBlockRegistryTest` reads
   `vendor/kariricode/exception/CODE-BLOCKS.md` and checks the CB row, the
   block and that every case sits in one documented range. The row moves
   from claimed to released, in kariricode/exception, when 4.0.0 is tagged.

## Alternatives Considered

- **Keep the package root with constants.** Two places would define the
  codes, and the registry check would read constants by reflection.
  Rejected.
- **A parameter object for `CircuitOpenException`.** It would keep the
  constructor within four parameters at the cost of one more type for one
  private call site. Rejected in favour of a baseline entry.
- **Readonly properties set after `parent::__construct()`.** Psalm at
  level 1 rejects readonly properties initialised outside the constructor
  that declares them. Rejected.

## Consequences

### Positive

- One exception model across the components; edges and logs read the same
  `errorCode`, prefix and family everywhere.
- The codes and their layout are one enum, and CI checks them against the
  registry.

### Negative

- `kariricode/exception` ^2.0.2 is a new runtime dependency.
- The SPL parent follows the family: `ConfigurationException` now extends
  `\InvalidArgumentException` and `PermitException` `\DomainException`,
  where both extended `\RuntimeException`. A handler that caught
  `\RuntimeException` for them catches the family instead.
- An identifier longer than 128 characters is truncated in messages; names
  are limited to 64, so only container ids and Redis error details can
  reach that length.
- 4.0.0 was never released with the constants, so no consumer breaks; a
  consumer of the review tarball that read `CircuitBreakerException::*`
  constants has to read `CbCode` instead.

## ARFA 1.3

The level 1 claims do not change. P4 still holds: exceptions carry a code, a
circuit name and `retryAfterSeconds`, never an HTTP status, and edges map
them by family.

## References

- KaririCode Spec V4.3.3, §8.1 (taxonomy), §8.4 (error codes) and errata
  E-047.
- kariricode/exception 2.0.2: `ErrorCode`, `ErrorCodeTable`, the family
  bases and CODE-BLOCKS.md:
  https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
- ADR-003; kariricode/async-primitives ADR-007.
