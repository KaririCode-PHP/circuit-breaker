# ADR-003: Contract integration (kariricode/contract 2.11), exception families and events

- **Status:** Accepted (revised 2026-10-01, before the first release, for `kariricode/contract` 2.11.0 and KaririCode Spec V4.3.3); decisions 2 and 3 amended by ADR-006 (2026-11-27)
- **Date:** 2026-09-30
- **Component:** kariricode/circuit-breaker 4.0.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

## Context

Consumers of the ecosystem type against `kariricode/contract`, never against
this package. The first 4.0.0 draft met contract 2.9.0
(`Resilience\CircuitBreaker` and `Resilience\CallNotPermittedException`),
kept the manual permits on `Core\CircuitBreaker` alone, threw exceptions
that only shared a base class, and shipped a service provider for the
framework's own container contract, which made `kariricode/framework` a
suggested dependency.

The contract moved on before 4.0.0 was released:

- **2.10.0** added `Resilience\ManualCircuitBreaker` and
  `Resilience\CallPermit`, so decorators (rate limit between admission and
  call) and asynchronous flows can use a breaker through the contract. The
  contract's SPEC-001 §8.4 lists what this package has to change.
- **2.11.0** added `Exception\ExceptionInterface` with six families
  (Validation, NotFound, Configuration, Protocol, ContainerFailure, Runtime),
  made `CallNotPermittedException` a Runtime exception, and replaced the
  framework contract with `DI\ServiceProvider` and `DI\BindableContainer`.

DataFlow 5.0 (asynchronous stages), Async (`CircuitBreakerBridge`) and the
ProcessorPipeline decorators wait for `ManualCircuitBreaker`; Observability
already types against `Resilience\CircuitBreaker`.

## Decision

1. **Implement `ManualCircuitBreaker`.** `Core\CircuitBreaker` implements
   it, and `Core\CallPermit` implements the contract's `CallPermit`.
   - `tryAcquirePermit()` returns null where `acquirePermit()` throws
     `CircuitOpenException` (7100, 7101, 7102). Both dispatch `CallRejected`.
     A private `admit()` returns the permit or the rejection, built but not
     thrown, so the null path uses no exception as control flow.
   - `recordSuccess()`, `recordFailure()` and `releasePermit()` take the
     contract's `CallPermit`. A permit of another implementation, or of
     another breaker instance, is refused with 7130; a second settlement
     with 7131.
   - `releasePermit()` records nothing and hands a half-open trial of the
     same epoch back (ADR-002, rule 7).
   - `canSettle()` is the query paired with the 7130 and 7131 guards (Spec
     V4.3.3 §8.5). It belongs to this package, not to the contract.
2. **One exception family per exception.**

   | Exception | Codes | Family |
   |---|---|---|
   | `CircuitOpenException` | 7100–7102 | Runtime, through `CallNotPermittedException` |
   | `ConfigurationException` | 7110–7119 | Configuration |
   | `StateStoreException` | 7120–7123 | Runtime |
   | `PermitException` | 7130–7131 | Validation |

   `PermitException` is Validation because the permit is input the caller
   supplies and can correct (settle once, with the issuing breaker), and
   retry policies do not retry validation failures. As Runtime, a retry
   policy wrapping the whole operation could run it again over a
   bookkeeping defect.
3. **Messages.** Every message starts with its code (`[CB_7110] …`), as
   `RL_83xx` and `TM_70xx` do in the sibling packages, quotes identifiers
   with `json_encode()` and never repeats a rejected value (errata E-047).
   Codes are stable API; wording is not.
4. **Container integration through the contract.**
   `CircuitBreakerServiceProvider` implements `DI\ServiceProvider` and binds
   a singleton factory into any `DI\BindableContainer`. The package no
   longer suggests `kariricode/framework` and no longer requires
   `psr/container`.
5. **Telemetry is events and logs, not metrics.** The breaker publishes
   six past-tense, `final readonly` PSR-14 events: `CircuitOpened`,
   `CircuitHalfOpened` and `CircuitClosed` (once per transition, by the
   winning process), plus `CallRejected`, `CallSucceeded` and `CallFailed`.
   Events carry no exception message, so personal data stays out and metric
   labels stay bounded. Listener failures are logged and never change the
   call's outcome. Observability subscribes and turns events into metrics.
6. **Runtime dependencies.** `kariricode/contract` ^2.11, `psr/clock`,
   `psr/event-dispatcher` and `psr/log`. `ext-redis` stays a suggestion.

## Alternatives Considered

- **A separate adapter class for `ManualCircuitBreaker`.** Two objects per
  circuit and two ways to settle a permit. `execute()` is already acquire,
  run and record. Rejected.
- **`tryAcquirePermit()` as try/catch around `acquirePermit()`.** Uses an
  exception for an expected outcome and pays for building a stack trace on
  every rejection. Rejected for `admit()`.
- **`PermitException` as Runtime.** Gives the HTTP 500 that a defect
  deserves at a family-only edge, but invites retries of the whole
  operation. Rejected; the edge cost of Validation is noted below.
- **Keep the framework's provider contract.** It no longer exists in
  contract 2.11. Rejected.
- **Metrics inside the breaker (counters, histograms).** Couples the package
  to one metrics API and to label policy. Rejected; events stay the only
  telemetry output.

## Consequences

### Positive

- DataFlow, Async and ProcessorPipeline can depend on
  `ManualCircuitBreaker` alone.
- Edges map failures by family without importing this package: 503 with
  `Retry-After` for `CallNotPermittedException`, the family default for
  the rest.
- Any container that implements `DI\BindableContainer` can register the
  breaker; the framework is optional.

### Negative

- `kariricode/contract` 2.11.0 is not tagged yet. Until it is, installation
  needs a path repository, and `composer.lock` cannot be committed (ADR-004).
- An edge that maps families to HTTP answers 422 if a `PermitException`
  reaches it. A permit never comes from an HTTP client, so that only happens
  through a defect in server code.
- Message wording changed for every code; anything matching on messages
  instead of codes breaks.

## ARFA 1.3

Conformance level 1 (P1, P4, P5).

- **P1 Immutable State Transformation (claimed):** events, configuration
  and value objects are `final readonly`. The one mutable field is the
  permit's settle-once latch, confined to one call.
- **P4 Protocol Agnosticism (claimed):** exceptions carry codes, a circuit
  name and `retryAfterSeconds`, never an HTTP status; edges map families.
- **P5 Continuous Observability (claimed):** six events and structured
  PSR-3 records cover every decision and every failure path.

## References

- `kariricode/contract` 2.10.0 (`Resilience\ManualCircuitBreaker`,
  `Resilience\CallPermit`) and 2.11.0 (`Exception\ExceptionInterface` and
  families, `DI\ServiceProvider`, `DI\BindableContainer`); its SPEC-001 §2
  and §8.4.
- KaririCode Spec V4.3.3, §8.1 (taxonomy), §8.4 (error codes), §8.5 (`canX()`
  queries) and errata E-047 (no rejected values in messages).
- PHP-FIG PSR-3 (Logger Interface), PSR-14 (Event Dispatcher), PSR-20
  (Clock).
- IETF RFC 9110, *HTTP Semantics* (2022), §10.2.3 (Retry-After) and §15.6.4
  (503 Service Unavailable).
