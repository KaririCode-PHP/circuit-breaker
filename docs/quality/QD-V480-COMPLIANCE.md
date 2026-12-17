# QD-V480-COMPLIANCE: kariricode/circuit-breaker

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: a local run of the pull request at `367453a76b1f74290e042857cd3f4fd8fc63cea9`
(2026-12-17), on PHP 8.4.28 with KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`; the CI run of `main` replaces it before
the release.

**Status: PASS** — every §29.1 check that applies ran and passed here or, where marked CI, runs in CI.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 56 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | not run locally: the Redis extension, which Psalm reads the Redis classes from, is missing here | CI |
| Complexity | `composer complexity` | §13 budgets | 132 methods within the §13 budgets of the Specification 4.8.0; 1 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 29 file(s) in 35 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | circuit-breaker-execute 40,013,092 (opcache) and 33,235,407 (jit), circuit-breaker-reject 36,003,092 (opcache) and 30,615,407 (jit) instructions per steady pass, PHP 8.4.28, +0.00% of the baseline in three runs with `opcache.file_update_protection=0` (local run; ADR-008) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 245 tests, 388693 assertions, 20 skipped | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 99%, mutation code coverage 100%, 1 escaped | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory in the runtime lock; the audit of the toolchain lock needs the `.kcode/` that `kcode init` writes | CI |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 6 examples: 0 passed, 0 failed, 6 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty. Complexity accepts 1 legacy breach(es) of the §13 budgets, listed in `tools/complexity-baseline.json` (§13.2).
The 20 skipped tests of the local run need Redis; CI runs them.

The warning of `kcode spec:check` says that kcode 1.9.0 checks against the
4.8.0 manifest it bundles while the component declares 4.8.1, a patch that
changes no rule (E-093).

## Reproduction

CI repeats every row above but the instruction counts on each push to `main`
and on each pull request. CI does not install Valgrind: `composer
perf-cachegrind` runs where it is installed, against the baseline in
`tools/quality/devkit-instructions.json` (PHP 8.4.28, OPcache with and
without the JIT; ADR-008).

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.
- The coverage floors of §19.5: CI does not publish a coverage report.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |
| Dependency review in CI needs the repository's dependency graph | author |
