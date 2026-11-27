# Documentation

Design records and verification evidence for `kariricode/circuit-breaker`
4.0.0. Start with the README at the repository root for usage.

| Document | What it answers |
|---|---|
| [ADR-001](adr/ADR-001-versioned-snapshot-and-cas.md) | Why one versioned snapshot written by compare-and-set, and what happens when the store fails |
| [ADR-002](adr/ADR-002-consecutive-failures-and-trial-permits.md) | Why consecutive failures, half-open trial permits and epochs |
| [ADR-003](adr/ADR-003-contract-integration-and-events.md) | How the package meets `kariricode/contract` 2.11 (ports, exception families, DI) and why telemetry is events |
| [ADR-004](adr/ADR-004-quality-gates-and-supply-chain.md) | Which gates guard a release and how the supply chain is pinned |
| [SPEC-001](spec/SPEC-001-circuit-breaker.md) | The normative specification: API, transition table, storage protocol, errors, consumers |
| [QD-V433-COMPLIANCE](quality/QD-V433-COMPLIANCE.md) | Measured gate results against Spec V4.3.3 and what still blocks the release |
| [SECURITY](security/SECURITY.md) | Threat model, ASVS 5.0 map, fail-closed suite, supply chain, reporting |

ADRs record decisions and stay as written once accepted; a changed decision
gets a new ADR that supersedes the old one. SPEC-001 and the QD change with
the code.
