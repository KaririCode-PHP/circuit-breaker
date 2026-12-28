# Contributing

## Gates

```bash
composer install     # from composer.lock: kariricode/contract, kariricode/exception, psr/clock, psr/event-dispatcher, psr/log
kcode init           # install the toolchain pinned in devkit.php into .kcode/
export REDIS_HOST=127.0.0.1
composer check       # cs-check, phpstan (max), psalm (1), complexity, the three suites, mutation
composer security    # audit of the runtime and toolchain locks, secret scan, fail-closed suite
composer sbom        # CycloneDX 1.5 SBOM
```

[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`)
installs the tools and runs this repository's configs (ADR-005). Install once
the release that `.github/workflows/ci.yml` pins by version and SHA-256. Mutation testing needs
PCOV or Xdebug. The Redis integration tests need `ext-redis` and a server
at `REDIS_HOST`; without one they are skipped locally, and CI fails on a
skipped test.

## Code rules (KaririCode Spec V4.3.3)

- **Files.** `declare(strict_types=1)`, one type per file, PSR-4, PER Coding
  Style.
- **Type docblocks.** A summary sentence, then preconditions, thread-safety,
  side effects, an example and references (§17); the conformance suite
  checks the markers.
- **Types.** Concrete classes are final; value objects, events and the
  configuration are `final readonly`; no property hooks in readonly classes
  (E-040); no mutable static state.
- **Calls.** A call with three or more arguments names them (§30), except
  `sprintf` and ext-redis.
- **Time.** "Now" comes from the injected PSR-20 clock.
- **Complexity.** Cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3,
  parameters ≤ 4 (§13). `tools/complexity-baseline.json` lists the accepted
  breaches with their reasons; it may only shrink.
- **Exceptions.** A failure is one of the four exceptions, built by a named
  constructor with a `CbCode` case (ADR-006). Messages state the rule, never
  the rejected value (E-047); identifiers go through `quote()`. A new code
  takes the next free number in its range and is never reused.
- **Tests.** Every bug fix ships with a test that fails without it.
  Property-based tests are seeded, so a failure reproduces.

## Decisions and releases

- **ADRs** go in `docs/adr/` with Status, Date, Component and Authors, and
  the sections Context, Decision, Alternatives Considered, Consequences,
  ARFA 1.3 and References. An accepted ADR stays as written; a changed
  decision gets a new ADR.
- **Commits** follow Conventional Commits.
- **Releases** follow Semantic Versioning. Tags should be signed
  (`git tag -s`); releases created from the GitHub UI are not, for now.
