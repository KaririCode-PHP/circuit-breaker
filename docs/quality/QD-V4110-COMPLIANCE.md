# QD-V4110-COMPLIANCE: kariricode/circuit-breaker

Quality record of version 5.2.2 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`00bf93b99`](https://github.com/KaririCode-PHP/circuit-breaker/commit/00bf93b99d3dbe4cadf9d3e99b4fe5fbd8275f29),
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
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | circuit-breaker-execute: 39,812,085 opcache (-2.88%), 33,089,399 jit (-2.11%); circuit-breaker-reject: 35,642,085 opcache (-3.02%), 30,340,399 jit (-2.32%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 245 tests, 388,772 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 100.00% (629 of 629), domain 100.00% (388 of 388); branches: 96.02% (386 of 402), domain 94.84% (294 of 310) (a lower bound: 2 property tests with thousands of iterations left out of the branch count) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 98%, 519 mutants, 6 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 35 tests, 1,729 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 5 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 29 run, 7 illustrative | pass |

Complexity accepts 1 legacy breach (§13.2), listed in `tools/complexity-baseline.json`:

- `CircuitOpenException::__construct` (parameters): Private constructor behind the three named factories: the code, message and previous exception every exception carries, plus circuit and retryAfterSeconds, the fields kariricode/contract's CallNotPermittedException publishes.

## Reproduction

[CI run 52353993752](https://github.com/KaririCode-PHP/circuit-breaker/actions/runs/52353993752) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`00bf93b99d3dbe4cadf9d3e99b4fe5fbd8275f29`. The reviewer is an AI agent (Claude) that wrote
none of the changes. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | The earlier review read the changed documents against the code and ran 29 examples. This review read every line changed since then, the 5.2.2 CHANGELOG section and the opening and limits of the README; one stale version number in SPEC-001 is corrected. |
| G3: a manual review for P0 issues | Accepted, no P0 | No critical defect was found, and no source file changed since the earlier reviews. Their probes of permits, damaged entries and both store failure policies were run again with the same results. |
| G4: the declared levels have evidence | Accepted | The declared levels, ARFA 1.3 level 1 and ASVS 5.0 level 2, are the same in composer.json, the README and the threat model. The ASVS map was accepted by the earlier review and has not changed; this review checked the remediation targets added for V15.1.1. |

The decision covers the commits after that revision as well: they add one correction of documents in the reviewer's own words and this record,
and change nothing else.

The review did not run the full test suite, and its probes did not use a Redis server; the gates of this record cover both. A damaged entry with an extreme counter makes a transition fail with a TypeError, and one with an infinite time keeps the circuit open while the entry lives. The breaker never writes such values, and deleting the entry repairs the circuit; refusing them is planned for a later release.
