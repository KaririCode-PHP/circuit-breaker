# QD-V433-COMPLIANCE: kariricode/circuit-breaker 4.0.0

- **Status: PASS**
- **Date:** 2026-11-27
- **Component:** kariricode/circuit-breaker 4.0.0; kariricode/contract ^2.11 (2.12.1 locked, 2.11.0 lowest); kariricode/exception 2.0.2
- **Standards:** KaririCode Spec V4.3.3 §29.1 (gates) and §32 (supply chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every gate of §29.1 passes, locally and in CI: run
[46086280525](https://github.com/KaririCode-PHP/circuit-breaker/actions/runs/46086280525)
passed the gates on PHP 8.4 and the suites on PHP 8.5 with the lowest
dependencies, at `b649591`. The status turns FAIL if a gate fails.

Toolchain amended 2026-12-02: the complexity check, the secret scan and
the SBOM run from KaririCode Devkit 1.3.1 (`kcode complexity`,
`kcode secret:scan` with its self-test, `kcode sbom`), and CI pins kcode
1.3.1 by version and SHA-256. The copies in `tools/` are gone; the tool
versions pinned in `devkit.php` do not change.

## 1. Gates (Spec V4.3.3 §29.1)

The numbers come from local runs on 2026-11-27 (§2). CI reported the same
test, analysis, complexity, security and SBOM results. Its mutation step
ran three threads and reported 490 of 492 mutants killed: the Redis
integration tests of parallel runs flushed each other's database, which
killed four equivalent mutants. `composer mutation` now runs one thread
(ADR-005), and the figures below are one-thread figures.

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Tests | `composer test` | all pass; a skipped test fails CI | 211 tests (167 unit, 20 Redis integration, 24 conformance), 388,549 assertions; run with `--fail-on-skipped` against a real Redis | pass |
| Conformance | `composer test-conformance` | all pass | 24 tests (`ArfaConformanceTest` 21, `CodeBlockRegistryTest` 3), 1,598 assertions | pass |
| PHPStan | `composer phpstan` | level max on `src`, `tests` and `tools`, no baseline | 0 errors | pass |
| Psalm | `composer psalm` | level 1, no baseline | 0 errors | pass |
| Coding standard | `composer cs-check` | PER-CS (see §5, E-045) | 0 of 55 files to fix with `@PER-CS3x0` | pass |
| Complexity | `composer complexity`, `composer phpstan` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 per method of `src`; cognitive ≤ 15 per method of `src`, `tests` and `tools` (§13) | 120 methods; 1 parameter breach accepted in the baseline (§3); 0 cognitive findings; soft budget: `CircuitBreaker` has 11 public methods (10), reported only | pass |
| Mutation | `composer mutation` | MSI ≥ 80 and covered-code MSI ≥ 80 | 492 mutants: 486 killed, 6 escaped (all equivalent, §4), 0 not covered; MSI 98.78 %, covered-code MSI 98.78 %; mutation code coverage 100 % | pass |
| Security | `composer security` | no advisory, no secret, fail-closed suite green | `composer audit --locked`: no advisories in the runtime lock or in `.kcode/composer.lock`; secret scan 0 findings (self-test 1 of 1); fail-closed group 5 tests, 21 assertions | pass |

The suites also pass against the lowest versions the constraints allow
(`composer update --prefer-lowest`: `kariricode/contract` 2.11.0,
`psr/log` 3.0.0), on PHP 8.4 locally; CI runs them on PHP 8.5.

Coverage with PCOV, suites `unit` and `integration`: lines 100 % (533/533),
methods 100 % (118/118), classes 100 % (26/26).

`composer sbom` wrote a CycloneDX 1.5 document with 5 runtime components
(`kariricode/contract` 2.12.1, `kariricode/exception` 2.0.2, `psr/clock`
1.0.0, `psr/event-dispatcher` 1.0.0, `psr/log` 3.0.2) and 112 development
components marked `excluded`.

## 2. Environment and Metadata

| Item | Value |
|---|---|
| Runtime | PHP 8.4.28 CLI, PCOV 1.0.12, phpredis 6.3.0 |
| Redis | 7.0.15 locally; CI pins `redis:7.4-alpine` by digest |
| Toolchain | KaririCode Devkit 1.2.2 with the root configs (ADR-005): PHPUnit 11.5.56, PHPStan 2.3.7, Psalm 6.19.1, PHP-CS-Fixer v3.95.27, Infection 0.35.5, nikic/php-parser v5.9.0, tomasvotruba/cognitive-complexity 1.2.0 |
| Lock | `composer.lock` with the runtime only, resolved from Packagist with a clean Composer home |
| `extra.kariricode` (gate G4, errata E-044) | `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3, `error-code-range` CB 7100–7199 |

ARFA 1.3 level 1 covers P1, P4 and P5. P2 and P3 belong to level 2 and are
not claimed; the ADRs say where the design leans on them.

## 3. Complexity Baseline

`tools/complexity-baseline.json` accepts one breach of the parameter
budget. The baseline can only shrink: the tool fails on a breach it does
not list and on an entry that no longer breaches.

| Method | Parameters | Why it stays |
|---|---|---|
| `CircuitOpenException::__construct` | 5 | private, behind three named factories; the code, message and previous exception every exception carries, plus `circuit` and `retryAfterSeconds`, the fields the contract's `CallNotPermittedException` publishes (ADR-006) |

The other three constructors ADR-004 listed (`CircuitBreakerConfig`,
`CallFailed`, `CircuitSnapshot`) belong to readonly classes whose parameters
are all promoted; the shared checker exempts them as parameter objects
(ADR-005).

## 4. Escaped Mutants

The six survivors change nothing a caller can observe.

| Location | Mutation | Why it is equivalent |
|---|---|---|
| `RedisStateStore.php:113` | `?? false` becomes `?? true` | `HMGET` returns every requested field, with `false` for a missing one, so the default is never used |
| `RedisStateStore.php:114` | the same, for the data field | the same |
| `RedisStateStore.php:121` | `(string)` removed from the expected version | phpredis sends script arguments as strings either way |
| `RedisStateStore.php:121` | `(string)` removed from the TTL | the same |
| `RedisStateStore.php:144` | `clearLastError()` before `EVALSHA` removed | a failed `EVALSHA` sets a new last error, and the `NOSCRIPT` path clears it before `EVAL`, so no stale `NOSCRIPT` can remain to mislead the check |
| `SnapshotCodec.php:131` | `(float)` cast removed | a function declared `?float` turns a returned `int` into a `float`, also under `strict_types` |

## 5. Open Items

Nothing blocks PASS. These are tracked here:

| # | Item | Note |
|---|---|---|
| 1 | Release tag `v4.0.0` | a release created from the GitHub UI is not signed, so the tag is unsigned until it is made with `git tag -s` |
| 2 | The CB row of CODE-BLOCKS.md in `kariricode/exception` says claimed | moves to released, in that package, once `v4.0.0` is tagged |
| 3 | Errata E-045 names PER-CS 3.1; PHP-CS-Fixer v3.95.27 ships rule sets up to PER-CS 3.0 | switch `@PER-CS3x0` to the 3.1 set when the fixer ships it |
| 4 | `docs/security/SECURITY.md` maps ASVS 5.0 by section (V13.3, V13.4, V15.2–V15.4, V16.2, V16.4, V16.5), not by requirement; resolved on 2026-12-07: the map lists requirement identifiers | — |
| 5 | Consumers still to migrate to `ManualCircuitBreaker` | DataFlow (asynchronous stages), Async (`CircuitBreakerBridge`), ProcessorPipeline (decorators); Observability already types against `Resilience\CircuitBreaker` (SPEC-001 §8) |

## 6. Reproduce

```bash
composer install
kcode init                      # KaririCode Devkit 1.2.2, checked against its SHA-256
export REDIS_HOST=127.0.0.1
composer test -- --fail-on-skipped
composer test-conformance
composer phpstan
composer psalm
composer cs-check
composer complexity
composer mutation               # needs PCOV or Xdebug
composer security
COMPOSER_ROOT_VERSION=4.0.0 composer sbom
```
