# QD-V433-COMPLIANCE: kariricode/circuit-breaker 4.0.0

- **Status: PENDING**
- **Date:** 2026-10-01
- **Component:** kariricode/circuit-breaker 4.0.0 (unreleased); kariricode/contract 2.11.0
- **Standards:** KaririCode Spec V4.3.3 §29.1 (gates) and §32 (supply chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every gate of §29.1 passes on a local run. The status stays PENDING until
the open items of §5 are closed: a committed lock file, which needs the
`kariricode/contract` 2.11.0 tag, a green CI run on GitHub and a signed
release tag. It turns PASS when §5 is empty, and FAIL if a gate fails.

## 1. Gates (Spec V4.3.3 §29.1)

All numbers come from one local run on 2026-10-01 (§2), not from CI.

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Tests | `composer test` | all pass; a skipped test fails CI | 186 tests (166 unit, 20 Redis integration), 386,911 assertions; run with `--fail-on-skipped` against a real Redis | pass |
| Conformance | `composer test-conformance` | all pass | 20 tests, 1,534 assertions | pass |
| PHPStan | `composer phpstan` | level max on `src` and `tests`, no baseline | 0 errors | pass |
| Psalm | `composer psalm` | level 1 on `src`, no baseline | 0 errors | pass |
| Coding standard | `composer cs-check` | PER-CS (see §5, E-045) | 0 of 52 files to fix with `@PER-CS3x0` | pass |
| Complexity | `composer complexity` | cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 per method (§13) | 120 methods; 4 parameter breaches accepted in the baseline (§3); highest cognitive complexity 6 (`CircuitBreakerConfig::__construct`) | pass |
| Mutation | `composer infection` | MSI ≥ 80 and covered-code MSI ≥ 80 | 499 mutants: 493 killed, 6 escaped (all equivalent, §4); MSI 98.8 %; mutation code coverage 100 % | pass |
| Security | `composer security` | no secret, no advisory, fail-closed suite green | secret scan 0 findings (self-test 1 of 1); `composer audit --locked`: no advisories; fail-closed group 5 tests, 21 assertions | pass |

The gates were run again on the release tarball, extracted into a clean
directory with a fresh `composer install`; all passed with the same numbers.
There, the first `composer phpstan` run reported one error whose detail was
not captured; five reruns, with cold and warm result caches and in the
original order, reported none. CI will show whether it recurs.

Coverage with PCOV, suites `unit` and `integration`: lines 100 % (541/541),
methods 100 % (118/118), classes 100 % (26/26).

`composer sbom` wrote a CycloneDX 1.5 document with 4 runtime components
(`kariricode/contract` 2.11.0, `psr/clock` 1.0.0, `psr/event-dispatcher`
1.0.0, `psr/log` 3.0.2) and 108 development components marked `excluded`.

## 2. Environment and Metadata

| Item | Value |
|---|---|
| Gates | PHP 8.4.23 CLI, phpredis 6.3.0 |
| Coverage and mutation | PHP 8.4.26, PCOV 1.0.12, phpredis 6.3.0 |
| Redis | 7.0.15 locally; CI pins `redis:7.4-alpine` by digest |
| Tools | PHPUnit 11.5.56, PHPStan 2.2.16, Psalm 6.19.1, PHP-CS-Fixer v3.95.27, Infection 0.35.5, nikic/php-parser v5.9.0, tomasvotruba/cognitive-complexity 1.2.0 |
| `kariricode/contract` | 2.11.0 has no tag yet. The run used a fixture with the exact 2.11.0 signatures of the `Resilience`, `Exception` and `DI` namespaces, installed from a path repository |
| `extra.kariricode` (gate G4, errata E-044) | `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3 |

ARFA 1.3 level 1 covers P1, P4 and P5. P2 and P3 belong to level 2 and are
not claimed; the ADRs say where the design leans on them.

## 3. Complexity Baseline

`tools/complexity-baseline.json` accepts four breaches of the parameter
budget. The baseline can only shrink: the tool fails on a new breach, on a
changed value and on an entry that no longer breaches.

| Method | Parameters | Why it stays |
|---|---|---|
| `CircuitBreakerConfig::__construct` | 5 | the class is the parameter object of a circuit; five named, defaulted rules |
| `CallFailed::__construct` | 5 | event record; one published field per parameter, built with named arguments |
| `CircuitOpenException::__construct` | 5 | private, behind three named factories; message, code and previous go to `RuntimeException` |
| `CircuitSnapshot::__construct` | 6 | private; callers use `initial()`, `closed()`, `open()`, `halfOpen()`, none with more than four parameters |

## 4. Escaped Mutants

The six survivors change nothing a caller can observe.

| Location | Mutation | Why it is equivalent |
|---|---|---|
| `RedisStateStore.php:113` | `?? false` becomes `?? true` | `HMGET` returns every requested field, with `false` for a missing one, so the default is never used |
| `RedisStateStore.php:114` | the same, for the data field | the same |
| `RedisStateStore.php:121` | `(string)` removed from the expected version | phpredis sends script arguments as strings either way |
| `RedisStateStore.php:121` | `(string)` removed from the TTL | the same |
| `RedisStateStore.php:144` | `clearLastError()` before `EVALSHA` removed | the `NOSCRIPT` path clears the error before `EVAL`, so no stale `NOSCRIPT` can remain to mislead the check |
| `SnapshotCodec.php:112` | `(float)` cast removed | a function declared `?float` turns a returned `int` into a `float`, also under `strict_types` |

## 5. Open Items

These block PASS:

| # | Item | Closes when |
|---|---|---|
| 1 | `composer.lock` is not committed. It cannot be: the only lock today resolves `kariricode/contract` from a local path repository. `.gitignore` no longer ignores it (§32) | `kariricode/contract` 2.11.0 is tagged; then `composer update`, commit the lock, rerun `composer security` and `composer sbom` |
| 2 | No CI run yet; every number in §1 is local | the workflow passes on GitHub, including `--fail-on-skipped` with the Redis service and the mutation job |
| 3 | No signed release tag | `v4.0.0` is tagged and signed after items 1 and 2 |

These do not block the release and are tracked here:

| # | Item | Note |
|---|---|---|
| 4 | Errata E-045 names PER-CS 3.1; PHP-CS-Fixer v3.95.27 ships rule sets up to PER-CS 3.0 | switch `@PER-CS3x0` to the 3.1 set when the fixer ships it |
| 5 | `docs/security/SECURITY.md` maps ASVS 5.0 by section (V13.3, V13.4, V15.2–V15.4, V16.2, V16.4, V16.5), not by requirement | refine to requirement identifiers |
| 6 | Consumers still to migrate to `ManualCircuitBreaker` | DataFlow 5.0 (asynchronous stages), Async (`CircuitBreakerBridge`), ProcessorPipeline (decorators); Observability already types against `Resilience\CircuitBreaker` (SPEC-001 §8) |

## 6. Reproduce

```bash
composer install
REDIS_HOST=127.0.0.1 composer test -- --fail-on-skipped
composer test-conformance
composer phpstan
composer psalm
composer cs-check
composer complexity
REDIS_HOST=127.0.0.1 composer security
REDIS_HOST=127.0.0.1 php -d pcov.enabled=1 vendor/bin/infection --threads=max
COMPOSER_ROOT_VERSION=4.0.0 composer sbom
```

Until the contract tag exists, add a path repository that points at the
`kariricode/contract` 2.11.0 release before `composer install` (README,
Installation).
