# Exception 3 dependency compatibility

This is incremental compatibility evidence for PR #14, based on
`3ee543ffaf2e3f133db4d91ead4e97bf410c6a3c`. It is not a release
admission or a replacement for the full §29.4 quality record.

## Installed dependency resolutions

The runtime requirement is widened to `^2.1 || ^3.0`. Composer 2.11.4
installed both the committed lock (Contract 2.16.0, Exception 2.1.10)
and the released Contract 2.17.3 and Exception 3.0.0 distribution
references `164b0efea7bbc49ad2a3996403176c5dca50af55` and
`23537b11467fea7427a03f821bc7e99fbe394862`, respectively.
The committed lock retains its original package versions.

DevKit 1.14.2 (PHAR SHA-256
`e327eee05cedd853e5a043468ea4ba194b322067cb03e8df3648e28e92eba637`)
was used on PHP 8.4.29. Both resolutions passed 245 tests with 388,768
assertions and no skips, including the integration suite against an
isolated Redis 8.0.2 instance with phpredis 6.2.0. PHPStan max and Psalm
level 1 passed; the latter inferred 100% of the code base. The direct
Composer audits reported no advisories for either resolution.

## Instruction evidence

The original four lanes were run by `kcode --no-docker perf:cachegrind
--json`, with PHP 8.4.28 and Valgrind 3.24.0. Both resolutions produced
identical instruction counts; garbage-collection runs were zero.
The existing instruction baseline and 1% tolerance are unchanged.

| Lane | Original baseline | Both resolutions | Change |
|---|---:|---:|---:|
| Execute, OPcache | 40,994,092 | 39,812,085 | -2.88% |
| Execute, JIT | 33,803,405 | 33,089,399 | -2.11% |
| Reject, OPcache | 36,751,092 | 35,642,085 | -3.02% |
| Reject, JIT | 31,060,405 | 30,340,399 | -2.32% |

Style, complexity (132 methods, one existing accepted parameter-count
breach), algorithmic audit (29 files, zero findings), documentation
checks, and secret scan also passed. The README now contains a runnable
standalone example. The specification check reports seven passes and a
warning because the existing component declaration is 4.8.1 while this
DevKit checks against 4.10.3.

## Admission disposition

No runtime source or public API was changed. The documented 6.0.0
exception migration remains separate (ADR-008). CI on the exact final
candidate and the remaining normative admission checks, including fresh
G6 evidence, are required before release. No new ASVS, ARFA or release
certification is claimed by this compatibility check.
