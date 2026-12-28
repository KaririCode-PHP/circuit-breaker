# Security

What `kariricode/circuit-breaker` 5.x protects, what it does not, how that
is verified, and how to report a vulnerability.

- **Target:** OWASP ASVS 5.0 Level 2 (`composer.json`, `extra.kariricode.asvs`)
- **Spec V4.11.0:** §8.3 (fail closed on security paths), §12 (one
  connection per coroutine), §32 (supply chain), errata E-047 (no rejected
  values in messages)

## Scope

A circuit breaker protects the availability of the calling application: it
stops sending calls to a dependency that keeps failing. It is not an access
control. It authenticates no one, authorizes nothing and stores no user
data; its state is a handful of counters per circuit. The security
questions are therefore about what a caller or an attacker can make the
breaker do with names, stored state, errors and logs, and about the code
that ships.

## Threat Model

| # | Threat | Mitigation | Verified by |
|---|---|---|---|
| T1 | Request data used as circuit names exhausts memory, Redis keys and metric series | `CircuitBreakerRegistry` holds 256 circuits by default and 4096 at most (7115); names are 1–64 characters from `[A-Za-z0-9._-]` | `CircuitBreakerRegistryTest`, `CircuitNameTest` |
| T2 | A name carries control characters into logs, keys or labels | the alphabet excludes them and the pattern ends in `\z`, so a trailing newline is rejected (7110); identifiers in messages are JSON-quoted, with control characters escaped, by the `kariricode/exception` base | `CircuitNameTest` (seeded property test included) |
| T3 | Errors or telemetry leak personal data | exception messages state the rule, never the rejected value (E-047); `CallFailed` carries the error class, never its message | `ExceptionFamiliesTest`, `ArfaConformanceTest` |
| T4 | A tampered or foreign Redis entry steers the breaker | `SnapshotCodec` accepts only a flat format-1 object (depth 2) with typed, non-negative fields consistent with the state; anything else is 7121 | `SnapshotCodecTest`, `RedisStateStoreTest` |
| T5 | A store outage turns protection off | the policy is explicit: `FailClosed` rejects with 7102; under `FailOpen` the call runs, the outcome is never written and a warning is logged | fail-closed suite |
| T6 | Hot circuits under contention stall callers | at most 16 compare-and-set attempts, then 7122 and the store failure policy | `losingSixteenRacesInARowIsAStoreFailure` |
| T7 | A connection shared by coroutines interleaves replies | documented: one connection per coroutine or a pool (§12, E-029) | documentation only |
| T8 | A serializing or compressing connection corrupts values | the constructor rejects `OPT_SERIALIZER` (7123); `OPT_COMPRESSION` is documented as unsupported | `RedisStateStoreTest` |
| T9 | The circuit key collides with other data | keys live under `kariricode:circuit-breaker:`; a key of another type is reported (7123) and never overwritten | `keyOfAnotherTypeIsAnUnexpectedReply`, `onlyNoscriptMakesTheStoreResendTheScript` |
| T10 | A dependency or a CI action is compromised | see Supply Chain | `composer security`, CI |

Out of scope: availability of Redis itself, network encryption to Redis
(TLS is configured on the `Redis` connection the application passes in) and
the authorization of whoever calls `reset()`, which is an operator action
the application must guard.

## ASVS 5.0

Mapped by requirement (refined from the section map on 2026-12-07), for the
requirements that apply to a library without HTTP, sessions or user data.
ASVS verifies applications, so each row names what the package does and
what stays with the application. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V1.5.2 safe deserialization | 2 | `SnapshotCodec` accepts only a flat format-1 JSON object (depth 2) with typed, non-negative fields consistent with the state; anything else is 7121; a connection that serializes values is refused (7123) | — | `SnapshotCodecTest`, `RedisStateStoreTest` |
| V2.2.1 input validation | 1 | circuit names are 1–64 characters from `[A-Za-z0-9._-]`, anchored with `\z` (7110) | — | `CircuitNameTest` (seeded property test included) |
| V13.3.1 secrets management | 2 | ships no credentials: the Redis connection and its credentials come from the application | keep the Redis credentials in a secret store | `kcode secret:scan` in `composer security` |
| V15.1.2 SBOM | 2 | `composer.lock` committed; `composer sbom` writes CycloneDX 1.5; both locks audited | keep the application's own inventory | `composer audit --locked`, `composer sbom` |
| V15.2.2 resource-demanding functionality | 2 | `CircuitBreakerRegistry` holds 256 circuits by default and 4096 at most (7115), so request data used as names cannot exhaust memory, Redis keys or metric series; compare-and-set gives up after 16 attempts (7122) | never derive circuit names from unbounded request data | `CircuitBreakerRegistryTest`, `losingSixteenRacesInARowIsAStoreFailure` |
| V15.4.2, V15.4.3 atomic checks, bounded retries | 3 | state changes are one versioned compare-and-set in an atomic Lua script, retried a bounded number of times; beyond the level 2 target | use one Redis connection per coroutine, or a pool | `CircuitBreakerTest`, Redis integration tests |
| V16.2.1, V16.2.4 log metadata and format | 2 | PSR-3 records with structured context: `circuit`, `code`, `exception`, and `from`, `to`, `epoch` for transitions | — | `CircuitBreakerTest`, `CircuitBreakerServiceProviderTest` |
| V16.3.4 security control failures logged | 2 | a store failure is logged as an error under `FailClosed` and as a warning under `FailOpen`; listener failures are contained and logged | — | fail-closed suite, `CircuitBreakerTest` |
| V16.4.1 log injection | 2 | names cannot carry control characters, and identifiers in messages are JSON-quoted with control characters escaped (`quote()` of the `kariricode/exception` base) | — | `CircuitNameTest` |
| V16.5.1 generic error messages | 2 | messages state the rule, never the rejected value (E-047); `CallFailed` carries the error class, never its message | — | `ExceptionFamiliesTest`, `ArfaConformanceTest` |
| V16.5.2 external resource failures | 2 | the package itself: calls to a dependency that keeps failing are rejected until it recovers | wrap calls to external resources | `CircuitBreakerTest` |
| V16.5.3 fail securely | 2 | the store failure policy is explicit; under `FailClosed` a store outage, a corrupted entry or endless contention rejects the call; a store failure while an outcome is recorded is logged and never thrown | choose `FailClosed` where the protected call must not run unprotected | fail-closed suite (below) |

## Fail-Closed Suite

`composer security` runs `phpunit --group=fail-closed`. Each test proves
that a failure of the store, or of the decision itself, ends in a rejection
and never in an unprotected call:

| Test | Proves |
|---|---|
| `failClosedRejectsWhileTheStoreIsDown` | `execute()` rejects with 7102 without running the operation; `CallRejected` has state null; an error is logged; `isOpen()` answers true |
| `tryAcquirePermitReturnsNullWhileTheStoreIsDownUnderFailClosed` | the manual protocol rejects the same way, returning null instead of throwing |
| `corruptedStateRejectsTheCallUnderFailClosed` | a corrupted entry (7121) is a store failure, not a Closed circuit |
| `losingSixteenRacesInARowIsAStoreFailure` | endless contention ends in 7122 and a rejection, not in a call |
| `failClosedBreakerRejectsWhileRedisIsUnreachable` | the same against a real phpredis connection to an unreachable server |

The Redis test needs `REDIS_HOST`; CI sets it and fails on skipped tests.

## Supply Chain

| Control | Status |
|---|---|
| `composer.lock` committed (not ignored) | in place: runtime only, resolved from Packagist (ADR-005) |
| `composer audit --locked` in `composer security` | in place, for the runtime lock and the toolchain lock in `.kcode/` |
| Toolchain pinned: kcode by version and SHA-256 in CI, the tools in `devkit.php` | in place (version and digest in `ci.yml`) |
| CycloneDX 1.5 SBOM (`composer sbom`), uploaded by CI | in place |
| GitHub Actions pinned by commit SHA | in place (`checkout` v7.0.1, `setup-php` 2.37.2, `upload-artifact` v7.0.1, `dependency-review-action` v5.0.0) |
| Redis service image pinned by digest | in place (`redis:7.4-alpine`) |
| Dependency review on pull requests | in place |
| Secret scan with a self-test | in place (`kcode secret:scan --self-test`) |
| Dist archives without tests, tools or CI (`.gitattributes`) | in place |
| Signed release tags | in place: annotated tags signed by the maintainer |

## Reporting a Vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/circuit-breaker/security/advisories/new)
or by e-mail to [security@kariricode.org](mailto:security@kariricode.org), with the
version, a description and, if possible, a reproduction. Do not open a
public issue for a vulnerability before a fix is released.

## References

- OWASP, *Application Security Verification Standard 5.0.0* (May 2025),
  chapters V13, V15 and V16:
  https://github.com/OWASP/ASVS/tree/v5.0.0/5.0/en
- OWASP Cheat Sheet Series, *ASVS Index* (section names of ASVS 5.0.x):
  https://cheatsheetseries.owasp.org/IndexASVS.html
- KaririCode Spec V4.3.3, §8.3, §12, §29.1, §32 and errata E-029, E-047.
