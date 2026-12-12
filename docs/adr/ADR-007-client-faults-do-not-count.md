# ADR-007: A fault the caller can act on does not count

- **Status:** Accepted; amends ADR-002 (what counts as a failure)
- **Date:** 2026-12-12
- **Component:** kariricode/circuit-breaker 4.1.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

## Context

[KaririCode Specification ADR-001](https://github.com/KaririCode-PHP/specification/blob/main/adr/ADR-001-protocol-agnostic-error-model.md)
classifies a failure once and, in its decision 4, asks the circuit breaker
to decide by category, not by class name. Until 4.0 every Throwable counted
toward opening the circuit unless its class was listed in
`ignoredExceptions`. A dependency that answered "not found" or "invalid
argument" for a run of bad requests opened the circuit, and the next good
requests were rejected although the dependency was healthy.

A circuit breaker guards against a dependency that fails or does not
answer. A fault the caller can act on is an answer: the dependency worked
and refused the request. Resilience4j's documentation gives the same
example for its `ignoreExceptions`: business exceptions count neither as
failure nor as success.

## Decision

- `CircuitBreakerConfig::isIgnored()` is also true for a Throwable whose
  category, as kariricode/exception's `Category::of()` reads it, is a
  client fault: Validation, Protocol, NotFound, Unauthenticated,
  PermissionDenied, Conflict, ResourceExhausted. Such a failure takes the
  path of an ignored one (ADR-002): it changes nothing while Closed, and
  hands the trial permit back while HalfOpen.
- DeadlineExceeded, Runtime, Configuration, ContainerFailure and a
  Throwable without a family keep counting, as every Throwable did.
- `ignoreClientFaults: false` restores the previous rule for a circuit that
  needs it; `equals()` compares the new field, so the registry keeps
  refusing a second, different configuration for one name.
- `CallFailed::$isIgnored` reports both reasons.
- kariricode/exception `^2.1`.

## Alternatives Considered

- **Count a client fault as a success.** Rejected: the fault may come from
  the caller's own code before the dependency is reached, so it proves
  nothing about the dependency's health.
- **Keep the class list as the only rule.** Rejected: every application
  would list the same families, and a list misses the exceptions it does
  not name.
- **No switch.** Rejected: the change is visible in production metrics, so
  a circuit can keep the previous rule while its owner reviews it.

## Consequences

- A burst of rejected requests no longer opens the circuit for the requests
  that would succeed.
- A rate limit from the dependency (ResourceExhausted) does not open the
  circuit either: the caller's retry waits the delay the limiter gave.
- Metrics read from `CallFailed` show more ignored failures and fewer
  counted ones for the same traffic.

## ARFA 1.3

The level 1 claims do not change. P4 still holds: the breaker reads the
category of a Throwable and never a transport's status number.

## References

- KaririCode Specification ADR-001, decision 4; kariricode/exception
  ADR-005 (`Category`).
- Resilience4j, "CircuitBreaker": `ignoreExceptions`,
  `recordExceptions`.
- ADR-002 (consecutive failures and trial permits).
