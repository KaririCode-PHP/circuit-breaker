# Documentation

Design records and verification evidence for `kariricode/circuit-breaker`.
Start with the README at the repository root for usage.

| Document | What it answers |
|---|---|
| [ADR-001](adr/ADR-001-versioned-snapshot-and-cas.md) | Why one versioned snapshot written by compare-and-set, and what happens when the store fails |
| [ADR-002](adr/ADR-002-consecutive-failures-and-trial-permits.md) | Why consecutive failures, half-open trial permits and epochs |
| [ADR-003](adr/ADR-003-contract-integration-and-events.md) | How the package meets `kariricode/contract` 2.11 (ports, exception families, DI) and why telemetry is events |
| [ADR-004](adr/ADR-004-quality-gates-and-supply-chain.md) | Which gates guard a release and how the supply chain is pinned |
| [ADR-005](adr/ADR-005-toolchain-through-kcode.md) | Why the tools come from KaririCode Devkit and run the committed configs, and why the lock is committed now |
| [ADR-006](adr/ADR-006-exceptions-and-the-cb-code-block.md) | How the exceptions sit on the kariricode/exception bases and why the codes live in `CbCode` |
| [ADR-007](adr/ADR-007-client-faults-do-not-count.md) | Why a fault the caller can act on does not count toward opening the circuit |
| [ADR-008](adr/ADR-008-specification-4-8-1.md) | How the failures follow Specification 4.8.1 (one rule per named constructor, typed data, rejections built where they are thrown) and what the instruction lanes count |
| [SPEC-001](spec/SPEC-001-circuit-breaker.md) | The normative specification: API, transition table, storage protocol, errors, consumers |
| [QD-V4110-COMPLIANCE](quality/QD-V4110-COMPLIANCE.md) | Gate results of 5.3.0 against Specification 4.11.0 |
| [QD-V480-COMPLIANCE](quality/QD-V480-COMPLIANCE.md) | Measured gate results of 5.1.0 against Specification 4.8.1 |
| [Exception 3 compatibility](quality/QD-EXCEPTION-3-COMPATIBILITY.md) | Historical: the checks with `kariricode/exception` 2.x and 3.x, before 5.3.0 required 3.x |
| [QD-V460-COMPLIANCE](quality/QD-V460-COMPLIANCE.md) | Measured gate results of 5.0.0 against Specification 4.6.0 |
| [QD-V433-COMPLIANCE](quality/QD-V433-COMPLIANCE.md) | Measured gate results of 4.0.0 against Spec V4.3.3 |
| [SECURITY](security/SECURITY.md) | Threat model, ASVS 5.0 map, fail-closed suite, supply chain, reporting |

ADRs record decisions and stay as written once accepted; a changed decision
gets a new ADR that supersedes the old one. SPEC-001 and the QD change with
the code.
