# QD-V4110-COMPLIANCE: kariricode/circuit-breaker

Quality record of version 5.3.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`45c49668b`](https://github.com/KaririCode-PHP/circuit-breaker/commit/45c49668bef2a72f0e30d7dfa11a1c6d00f54c45),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 56 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 132 methods within the budgets, 1 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 29 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | circuit-breaker-execute: 39,812,085 opcache (-2.88%), 33,089,399 jit (-2.11%); circuit-breaker-reject: 35,642,085 opcache (-3.02%), 30,345,399 jit (-2.30%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 245 tests, 388,772 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 100.00% (629 of 629), domain 100.00% (388 of 388); branches: 96.27% (387 of 402), domain 95.16% (295 of 310) (a lower bound: 1 test that Xdebug cannot follow in a useful time left out of the branch count) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 98%, 519 mutants, 6 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 35 tests, 1,729 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 5 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 29 run, 7 illustrative | pass |

Complexity accepts 1 legacy breach (§13.2), listed in `tools/complexity-baseline.json`:

- `CircuitOpenException::__construct` (parameters): Private constructor behind the three named factories: the code, message and previous exception every exception carries, plus circuit and retryAfterSeconds, the fields kariricode/contract's CallNotPermittedException publishes.

## Reproduction

[CI run 52392882760](https://github.com/KaririCode-PHP/circuit-breaker/actions/runs/52392882760) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`45c49668bef2a72f0e30d7dfa11a1c6d00f54c45`. The reviewer is an AI agent (Claude) that wrote
none of the changes. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | An earlier review accepted the documentation of 5.2.2. This review read every line that changed since then, compared the version and the required kariricode/exception ^3.0 in all documents, and completed the changelog: it now says what an application does that still needs 2.x, and that an error of two families can count differently. |
| G3: a manual review for P0 issues | Accepted, no P0 | An earlier manual review of 5.2.2 found no critical defect, and no file under src/ has changed since then. This review found no use of the exception classes that Exception 3.0 replaced, built the exceptions of all 28 named constructors of the package with kariricode/exception 2.2.2 and 3.0.1, and tried an open circuit, a failing store under both policies and a permit settled twice: the results are the same with both, except that an error that is DeadlineExceeded and also Conflict or ResourceExhausted now counts as a failure, as the changelog says. |
| G4: the declared levels have evidence | Accepted | ARFA 1.3 level 1 and ASVS 5.0 level 2 are the same in composer.json, the README and the threat model. An earlier review accepted the evidence for 5.2.2, and it has not changed since: no test changed either. |

The decision covers the commits after that revision as well: they add one correction of documents in the reviewer's own words and this record,
and change nothing else.

The review did not repeat the full test suite, the static analysis or the mutation testing; the gates of this record cover them. Its probes did not use a Redis server. The limits of 5.2.2 remain: a damaged entry with an extreme counter makes a transition fail with a TypeError, and one with an infinite time keeps the circuit open while the entry lives. The breaker never writes such values, and deleting the entry repairs the circuit.
