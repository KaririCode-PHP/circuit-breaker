# ADR-001: Versioned snapshot and compare-and-set as the only store primitive

- **Status:** Accepted (revised 2026-10-01, before the first release, for `kariricode/contract` 2.11.0 and KaririCode Spec V4.3.3)
- **Date:** 2026-09-30
- **Component:** kariricode/circuit-breaker 4.0.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>
- **Supersedes:** the 3.1 `StateStorage` contract

## Context

A circuit breaker is only useful when every process protecting a dependency
agrees on the dependency's health. Under PHP-FPM that means the state must
live outside the process, and several processes will read and write it at
the same time.

Version 3.1 spread one circuit over independent keys (state, failure count,
last failure time), each written on its own. The deep review found the
consequences: the failure threshold was effectively counted per worker
(the shared counter was written but never read), the state was cached as
`CLOSED` forever in each worker, and two processes could both move the
circuit and both publish the transition. PSR-16 was offered as a backend
although it has no atomic conditional write.

The decision that needs atomicity is not "increment a counter" but "read the
whole circuit, apply a rule, write the result". Its inputs and outputs span
several fields.

## Decision

1. **One snapshot per circuit.** `CircuitSnapshot` holds state, epoch,
   `changedAt`, consecutive failures, trial permits and trial successes. It
   is immutable and built only through named constructors that keep the
   fields consistent with the state.
2. **Two store operations.** `StateStore::load()` returns the snapshot with
   its version (version 0 and the initial snapshot for an unknown circuit).
   `StateStore::compareAndSet(name, expectedVersion, next)` writes `next` at
   `expectedVersion + 1` only if the stored version still equals
   `expectedVersion`. Stores never interpret snapshots.
3. **Load → decide → compare-and-set.** Every admission and every outcome
   runs the pure `CircuitStateMachine` on a fresh load and tries to write
   the result. A lost race reloads and recomputes, at most 16 times; then the
   decision is abandoned with 7122 and the store failure policy applies.
4. **No write when nothing changes.** The state machine returns the input
   instance when the decision changes nothing, and the breaker skips the
   write. A success on a healthy circuit costs one read.
5. **One event per transition.** Only the process whose compare-and-set
   succeeded publishes the transition event and logs it.
6. **Redis layout.** One hash per circuit, `kariricode:circuit-breaker:{name}`,
   fields `v` (version) and `d` (JSON, format 1). The compare-and-set is a Lua
   script sent with `EVALSHA`, re-sent with `EVAL` on `NOSCRIPT`. Each write
   refreshes a TTL between 1 and 30 days, never shorter than the longest
   recovery timeout.
7. **Store failure policy.** At admission, an unreachable store means an
   unprotected call (`FailOpen`, default, logged at warning; its permit has
   epoch -1 and is never recorded) or a rejection with 7102 (`FailClosed`,
   logged at error). Recording an outcome never throws: a failed write is
   logged at warning, because the caller must receive the operation's own
   result or exception.

   Spec V4.3.3 §8.3 requires failing closed where a failure would weaken a
   security decision. Admission through a breaker is not one: the breaker
   protects the dependency and the caller's availability, and an
   unprotected call is what the application does without a breaker. That
   makes `FailOpen` an acceptable default. A circuit whose dependency must
   not receive unprotected traffic (a paid API with hard quotas, a fragile
   legacy system), or whose call takes part in a security decision,
   configures `FailClosed`; `tryAcquirePermit()` then returns null instead
   of throwing.
8. **One connection per coroutine.** `RedisStateStore` wraps one phpredis
   connection, which serves one request at a time. Processes and hosts share
   the Redis, not the connection: under coroutine runtimes (Swoole,
   RoadRunner) each coroutine gets its own connection and store, or takes
   one from a pool per call (Spec V4.3.3 §12, errata E-029).

## Alternatives Considered

- **Independent keys with atomic increments (3.1).** Each counter is atomic,
  but the decision reads several of them; interleavings produce the races
  listed above. Rejected.
- **`WATCH`/`MULTI`/`EXEC` optimistic transactions.** Same guarantee as the
  Lua script, but at least three round trips, connection-scoped `WATCH`
  state, and a retry loop in PHP around a transaction that can be discarded.
  The script does the check and the write in one round trip. Rejected.
- **Distributed lock (`SET NX PX`) around each decision.** Adds two round
  trips per call, and a lock that expires while its holder is paused lets two
  writers in anyway. Compare-and-set needs no lock and never blocks a
  process on another one. Rejected.
- **PSR-16 cache as a backend.** No conditional write, so no correct
  implementation of the contract. Removed.
- **Local cache of the state.** Saves reads but is stale by construction;
  3.1's version never expired. A future cache must be bounded in time and
  documented as eventual; not included.

## Consequences

### Positive

- The threshold counts failures from every process sharing the store.
- Each transition produces exactly one event, from the winning process.
- Transition rules are a pure function, tested without I/O or sleeping.
- A new backend implements two methods; a SQL table with a version column
  fits the contract as well as Redis does.

### Negative

- Every counted failure is a write, and so is the first success after
  failures. A healthy circuit still costs one read per call.
- Under heavy contention, lost races cost round trips; after 16 in a row the
  decision falls back to the store failure policy.
- Timeouts use each host's clock. Clock skew between hosts shifts when a
  circuit leaves Open by the size of the skew.
- If an entry expires (TTL) while a process still holds its old version, a
  later write at version 0 could succeed against a recreated entry (ABA).
  The TTL of at least one day makes this require a process that holds a
  version for a day; it is accepted, not prevented.
- `FailOpen` trades protection for availability during store outages.

## ARFA 1.3

Conformance level 1, which requires P1, P4 and P5; P2 and P3 are described
where the design touches them but not claimed (P3 starts at level 2).

- **P1 Immutable State Transformation (claimed):** snapshots are immutable;
  transitions are pure functions from snapshot to snapshot.
- **P4 Protocol Agnosticism (claimed):** the store contract knows nothing
  about HTTP, queues or Redis; transport concerns stay in adapters.
- **P5 Continuous Observability (claimed):** each transition yields exactly
  one event and one log line, emitted by the process that made it.
- **P2 Reactive Flow Composition (not claimed):** the same
  load/decide/write step serves `execute()` and the manual permits that
  asynchronous flows use.
- **P3 Adaptive Context Awareness (not claimed):** the store failure policy
  is chosen per circuit, not adapted at runtime.

## References

- Herlihy, M. (1991). Wait-free synchronization. *ACM Transactions on
  Programming Languages and Systems*, 13(1), 124–149 — compare-and-swap as a
  universal synchronization primitive.
- Redis documentation, "Scripting with Lua" — atomic script execution, the
  script cache, `EVALSHA` and the `NOSCRIPT` error, key declaration for
  Cluster.
- Redis documentation, "Transactions" — `WATCH`, `MULTI`, `EXEC`.
- Nygard, M. T. (2018). *Release It! Design and Deploy Production-Ready
  Software* (2nd ed.). Pragmatic Bookshelf — Circuit Breaker stability pattern.
- Fowler, M. (2014). *CircuitBreaker*. martinfowler.com/bliki/CircuitBreaker.html
- KaririCode deep review of circuit-breaker 3.1 (§1–9), 2026.
- KaririCode Spec V4.3.3, §8.3 (fail closed on security paths), §12 and
  errata E-029 (one connection per coroutine).
