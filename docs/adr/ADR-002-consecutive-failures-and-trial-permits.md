# ADR-002: Consecutive failures, half-open trial permits and epochs

- **Status:** Accepted (revised 2026-10-01, before the first release, for `kariricode/contract` 2.11.0 and KaririCode Spec V4.3.3)
- **Date:** 2026-09-30
- **Component:** kariricode/circuit-breaker 4.0.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

## Context

The transition rules decide how fast a failing dependency is isolated and
how carefully it is let back in. 3.1 got both wrong: the state classes that
limited half-open calls were never wired, so half-open admitted every call;
closing needed one success more than configured; `AdaptiveCircuitPolicy`
raised the threshold as errors grew, the opposite of its intent.

With shared state (ADR-001), outcomes also arrive late and out of order: a
call admitted before the circuit opened can finish after it reopened, and a
trial call can outlive its half-open window. Those outcomes must not steer
the circuit.

## Decision

1. **Trigger: consecutive failures.** Closed opens after `failureThreshold`
   failures in a row; any success resets the count.
2. **Open lasts `recoveryTimeout`.** Calls are rejected with 7100 and
   `retryAfterSeconds = max(1, ceil(deadline − now))`. The transition to
   HalfOpen is lazy: the first call after the timeout performs it and takes
   the first trial permit.
3. **Trial permits.** HalfOpen hands out at most `halfOpenMaxAttempts`
   permits (7101 beyond that). All of them must succeed to close; one failure
   reopens. `halfOpenMaxAttempts = 1` is the classic single probe.
4. **Bounded trial window.** A half-open period longer than
   `recoveryTimeout` reopens the circuit, whether the next event is a call or
   a late outcome. A trial lost to a crashed worker therefore cannot hold the
   circuit half-open forever.
5. **Epochs.** Every transition increments the snapshot epoch; each permit
   carries the epoch that admitted it. An outcome with a different epoch is
   stale and changes nothing. The epoch works as a fencing token for
   outcomes.
6. **Ignored exceptions.** Classes listed in `ignoredExceptions` (matched by
   subtype) count as neither failure nor success; while half-open the permit
   is handed back.
7. **Released permits.** A permit whose call never ran
   (`releasePermit()`, `kariricode/contract` 2.10.0) records nothing. While
   half-open, a permit of the current epoch hands its trial back
   (`p = max(k, p − 1)`) as long as the trial window is open. A stale permit,
   a lapsed window or any other state leaves the snapshot untouched; the
   next admission applies rule 4.

## Alternatives Considered

- **Failure rate over a sliding window** (count- or time-based, with a
  minimum number of calls, as in Resilience4j). Detects intermittent
  failures that consecutive counting misses, e.g. alternating success and
  failure. It needs a window in the shared snapshot and a write per call, or
  approximate counters. Deferred: it can be added as a second trigger with
  snapshot format 2, without changing the contract.
- **Slow-call rate as a trigger.** Useful, but it needs a duration threshold
  per circuit and the same window machinery. Deferred with the previous one.
- **Unbounded half-open.** One lost trial permit would block the circuit
  until an operator reset. Rejected.
- **Closing on the first trial success with several permits.** Lets a
  flapping dependency close the circuit on a lucky call. Rejected: all
  permits of the window must succeed.
- **Treat a released permit like an ignored failure** (reopen when the
  window has lapsed). The contract defines a release as "nothing is
  recorded", so the transition is left to the next admission, which applies
  the same window rule. Rejected.
- **No epochs, compare by state only.** A stale failure from before the
  circuit reopened would count against the new half-open window, and a
  stale success could close it. Rejected.

## Consequences

### Positive

- Rules are few, deterministic and cheap: one counter while Closed.
- Recovery is bounded in both directions: at most `halfOpenMaxAttempts`
  calls reach a dependency that may still be down, and a lost trial expires.
- Late and out-of-order outcomes are harmless.

### Negative

- Consecutive counting misses intermittent failure patterns; a dependency
  failing every other call never trips the circuit.
- `recoveryTimeout` doubles as the trial window, so it must be longer than
  the protected operation's own timeout or slow trials are discarded.
- A call admitted just before a transition has its outcome ignored; a real
  failure in that gap is not counted.

## ARFA 1.3

Conformance level 1, which requires P1, P4 and P5; P2 and P3 are described
where the design touches them but not claimed (P3 starts at level 2).

- **P1 Immutable State Transformation (claimed):** the rules are a pure
  function over immutable snapshots; time is an argument, not a side
  effect. A seeded property-based test checks the invariants of every
  reachable snapshot (`CircuitStateMachinePropertyTest`).
- **P4 Protocol Agnosticism (claimed):** rejections carry
  `retryAfterSeconds`, not an HTTP status; mapping belongs to the edge.
- **P5 Continuous Observability (claimed):** every rule outcome is visible as
  an event (`CallRejected`, transitions) with the epoch that produced it.
- **P2 Reactive Flow Composition (not claimed):** permits decouple admission
  from outcome, so asynchronous flows use the same rules.
- **P3 Adaptive Context Awareness (not claimed):** admission follows the
  observed health of the dependency, with fixed, configured thresholds.

## References

- Resilience4j documentation, "CircuitBreaker" — `failureRateThreshold`,
  `minimumNumberOfCalls`, `permittedNumberOfCallsInHalfOpenState`,
  `maxWaitDurationInHalfOpenState`, `ignoreExceptions`.
- Kleppmann, M. (2017). *Designing Data-Intensive Applications*. O'Reilly,
  ch. 8 — fencing tokens against stale writers.
- Nygard, M. T. (2018). *Release It!* (2nd ed.). Pragmatic Bookshelf —
  Circuit Breaker and half-open probing.
- Microsoft Azure Architecture Center, "Circuit Breaker pattern".
- `kariricode/contract` 2.10.0, `Resilience\ManualCircuitBreaker` —
  `releasePermit()`: nothing is recorded and a half-open trial slot becomes
  free again.
