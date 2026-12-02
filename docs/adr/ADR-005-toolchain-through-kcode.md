# ADR-005: Quality gates through KaririCode Devkit, with the root configs

- **Status:** Accepted; amended 2026-12-02 (KaririCode Devkit 1.3.1); supersedes ADR-004 in how the tools are installed and run
- **Date:** 2026-11-27
- **Component:** kariricode/circuit-breaker 4.0.0
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

## Context

ADR-004 put the toolchain in `require-dev`: PHPUnit, PHPStan, Psalm,
PHP-CS-Fixer and Infection were installed by Composer next to the runtime,
and the package carried its own complexity checker. It also left the lock
file uncommitted until `kariricode/contract` 2.11.0 was tagged.

Two things changed before the first release:

- The ecosystem moved its toolchain to KaririCode Devkit. kcode 1.2.x
  installs the versions pinned in `devkit.php` into `.kcode/`, with a lock
  of its own, and runs the configs a component commits when `devkit.php`
  sets `'root_configs' => true`. kariricode/router, exception,
  async-primitives and the transport packages run their gates this way and
  share one complexity checker, `tools/complexity.php`.
- `kariricode/contract` 2.11.0 and 2.12.x are on Packagist, so the runtime
  lock can be generated from Packagist alone.

## Decision

1. **No `require-dev`.** `devkit.php` pins PHPUnit 11.5.56, PHPStan 2.3.7
   with tomasvotruba/cognitive-complexity 1.2.0, Psalm 6.19.1, PHP-CS-Fixer
   3.95.27 and Infection 0.35.5. kcode installs them into `.kcode/`.
2. **Root configs.** `phpstan.neon`, `psalm.xml`, `phpunit.xml.dist`,
   `infection.json5` and `.php-cs-fixer.dist.php` stay at the root and point
   into `.kcode/vendor/`. PHPStan analyses `src`, `tests` and `tools`, so
   the cognitive complexity rule covers the tests too.
3. **Scripts.** The eight gates of ADR-004 keep their budgets, with three
   changes:

   | Change | Before | Now |
   |---|---|---|
   | Mutation script | `composer infection` | `composer mutation`, the name the other components use, on one thread |
   | `composer check` | every gate but mutation | `cs-check`, `phpstan`, `psalm`, `complexity`, `test` (unit, integration, conformance), `mutation` |
   | `composer security` | audit of one lock | audit of the runtime lock and of `.kcode/composer.lock`, secret scan with its self-test, fail-closed suite |

   Infection runs one thread because the Redis integration tests flush
   database 15 and the script cache, which the server shares. With three
   threads, the first CI run let parallel mutant runs fail each other's
   tests: four equivalent mutants counted as killed (490 of 492 instead of
   486), which overstates the score and would hide a real survivor.

4. **Shared complexity checker.** `kcode complexity` is the ecosystem's.
   It exempts the constructor of a readonly class whose parameters are all
   promoted, because that object is the parameter object. Its baseline
   names each accepted breach with a reason, fails on a breach it does not
   list and on an entry that no longer breaches, so it can only shrink.
5. **Lock committed.** `composer.lock` holds the runtime only, resolved from
   Packagist with a clean Composer home: `kariricode/contract` 2.12.1,
   `kariricode/exception` 2.0.2, `psr/clock` 1.0.0, `psr/event-dispatcher`
   1.0.0 and `psr/log` 3.0.2.
6. **CI.** kcode is installed by version and SHA-256. The gates run on
   PHP 8.4 with PCOV; the suites run again on PHP 8.5 with the lowest
   versions the constraints allow (`kariricode/contract` 2.11.0,
   `psr/log` 3.0.0). Both jobs run a Redis service pinned by digest and fail
   on a skipped test. Pull requests run dependency review.

Amended 2026-12-02: the complexity check, the secret scan and the SBOM
run from KaririCode Devkit 1.3.1 (`kcode complexity`, `kcode secret:scan`,
`kcode sbom`), which ships them since 1.3.0. The copies in `tools/` are
gone, `tools/complexity-baseline.json` lists the accepted breaches, CI
pins kcode 1.3.1 by version and SHA-256, and the tool versions pinned in
`devkit.php` do not change.

## Alternatives Considered

- **Keep the tools in `require-dev`.** Their dependencies would enter the
  component's lock and audit surface, and versions would drift between
  components. Rejected.
- **kcode's generated configs.** The committed configs are what the
  conformance suite and the QD read. Rejected.
- **Keep mutation testing in its own CI job.** It ran in parallel, but it
  installed both locks a second time, and local `composer check` would not
  run the gates in CI order. Rejected.

## Consequences

### Positive

- The same gates, with the same commands, as the other components.
- The runtime lock has five packages; the toolchain lock sits in `.kcode/`
  and is audited on its own.
- The lock file and a reproducible CI install no longer wait for anything.

### Negative

- `composer install` alone does not bring the tools; contributors install
  kcode once (CONTRIBUTING.md).
- The complexity rules now reach the tests. The state-machine property test
  was split around a helper to stay within the cognitive budget.

## ARFA 1.3

This ADR decides no runtime behaviour. The gates verify the level 1 claims
as ADR-004 describes; only the way the tools are installed and called
changed.

## References

- KaririCode Spec V4.3.3, §13 (complexity budgets), §19 (testing), §29.1
  (gates) and §32 (supply chain).
- ADR-004 (the gates and their budgets).
- kariricode/async-primitives ADR-008 and kariricode/grpc ADR-004 (the same
  move).
- KaririCode Devkit 1.3.1:
  https://github.com/KaririCode-PHP/devkit/releases/tag/v1.3.1
