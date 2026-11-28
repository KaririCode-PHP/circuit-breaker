# ADR-004: Quality gates and supply chain

- **Status:** Accepted; superseded by ADR-005 (2026-11-27) in how the tools are installed and run, and in the lock file, which is committed
- **Date:** 2026-10-01
- **Component:** kariricode/circuit-breaker 4.0.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

## Context

KaririCode Spec V4.3.3 §29.1 defines eight gates that must pass before a
release, gate G4 requires `extra.kariricode` to declare the ARFA and ASVS
levels (errata E-044), §13 sets complexity budgets, §19 asks for
property-based tests and mutation testing, and §32 asks for a committed lock
file, an SBOM and CI actions pinned by commit SHA.

The first 4.0.0 draft measured less: PHPStan on `src` only, Psalm at
level 2, PER-CS 2.0, no complexity, mutation or security gate, and a
`.gitignore` that excluded `composer.lock`.

## Decision

1. **Eight gates as Composer scripts.**

   | Script | Tool | Budget |
   |---|---|---|
   | `test` | PHPUnit 11, suites `unit` and `integration` | all pass; CI runs Redis and fails on skipped tests |
   | `test-conformance` | `ArfaConformanceTest` | all pass |
   | `phpstan` | PHPStan, `src` and `tests` | level max, no baseline |
   | `psalm` | Psalm, `src` | level 1, no baseline |
   | `cs-check` | PHP-CS-Fixer | `@PER-CS3x0` |
   | `complexity` | `tools/complexity.php` and PHPStan with `tomasvotruba/cognitive-complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4, cognitive ≤ 15; public methods ≤ 10 reported |
   | `infection` | Infection with PCOV, suites `unit` and `integration` | MSI ≥ 80 and covered-code MSI ≥ 80 |
   | `security` | `tools/secret-scan.php`, `composer audit --locked`, `phpunit --group=fail-closed` | no finding, no advisory, suite green |

   `composer check` runs all but `infection`, which needs a coverage driver;
   CI runs it as its own job.
2. **Complexity baseline that only shrinks.** A breach is accepted only when
   `tools/complexity-baseline.json` lists it at its exact value with a
   reason. A listed entry that improves or disappears fails the gate until
   the file is updated. Four constructors are listed: the configuration
   object itself, two private constructors reached through factories of at
   most four parameters, and one event record.
3. **Supply chain.**
   - `composer.lock` is committed. It is generated once
     `kariricode/contract` 2.11.0 is tagged, because a lock that points at a
     path repository installs nowhere else.
   - `composer sbom` writes a CycloneDX 1.5 SBOM: runtime packages as
     `required`, the development toolchain as `excluded`. CI uploads it.
   - Every GitHub Action is pinned by full commit SHA, with the release in a
     comment. The Redis service image is pinned by digest. `checkout` does
     not persist credentials; the workflow token is read-only.
   - Pull requests run `dependency-review-action`.
   - Dist archives leave out tests, tools, CI and tool configuration
     (`.gitattributes`).
   - Release tags are signed.
4. **Coding standard.** Errata E-045 names PER-CS 3.1. PHP-CS-Fixer
   v3.95.27 ships rule sets up to PER-CS 3.0, so the gate uses `@PER-CS3x0`
   and the QD records the gap.

## Alternatives Considered

- **Mutation testing only on a schedule.** Cheaper per pull request, but a
  surviving mutant would land before anyone sees it. Rejected; the job takes
  minutes.
- **Baselines for PHPStan and Psalm.** Hide findings that should be fixed.
  Rejected: both run without a baseline.
- **Pinning actions by tag.** Tags can be moved to other commits. Rejected
  in favour of full SHAs.
- **A third-party secret scanner in CI.** More patterns, but one more
  dependency to trust and pin. Deferred; the local scanner has a self-test
  so a broken pattern cannot pass silently.

## Consequences

### Positive

- Every claim in the README and the QD is backed by a command that anyone
  can rerun.
- A regression in complexity, types, style, mutation score or the
  fail-closed behaviour fails the build.
- Consumers can audit the dependency tree from the SBOM.

### Negative

- The lock file, and with it a reproducible CI install, waits for the
  contract tag.
- Infection and the property-based tests lengthen CI.
- The complexity baseline must be edited whenever a listed constructor
  changes.

## ARFA 1.3

This ADR decides no runtime behaviour. Its gates verify the level 1 claims:
P1 through the conformance checks (final readonly types, no property hooks
in readonly classes) and the property-based tests, P4 through the absence of
transport data in exceptions, P5 through the event and logging tests.

## References

- KaririCode Spec V4.3.3, §13 (complexity budgets), §19 (testing), §29.1
  (gates), §32 (supply chain) and errata E-044, E-045.
- Infection documentation, "Mutation Score Indicator" and "minMsi".
- OWASP CycloneDX Specification 1.5.
- GitHub Docs, "Security hardening for GitHub Actions": pin actions to a
  full-length commit SHA.
- OWASP ASVS 5.0.0, V15.2 Security Architecture and Dependencies.
