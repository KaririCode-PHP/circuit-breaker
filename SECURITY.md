# Security Policy

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Supported versions

| Version | Supported |
|---|---|
| 5.x | yes |
| < 5.0 | no |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/circuit-breaker/security/advisories/new),
or by e-mail to [security@kariricode.org](mailto:security@kariricode.org), with the version, a
description and, if possible, a reproduction. Please do not open a public
issue before a fix is released.

## Threat model and controls

[docs/security/SECURITY.md](docs/security/SECURITY.md) has the threat model,
the OWASP ASVS 5.0 map, the fail-closed suite and the supply-chain controls.
