## 1. Historical restore

- [x] 1.1 Register the internal restore module and implement the six table dispositions.
- [x] 1.2 Bind assignments and mappings to the snapshot. Persist disabled definitions, verified parent links and local retention.
- [x] 1.3 Reuse Core Import to commit each occurrence and preserve replay semantics.

## 2. Verification

- [x] 2.1 Add synthetic coverage for all six tables, verified links, assignment quarantine, tenant isolation, rollback, replay and suppressed live effects.
- [ ] 2.2 Run dependency-backed feature tests, architecture checks, Pint and strict OpenSpec validation in the isolated release gate.
- [x] 2.3 Add regressions for populated migration rollback and invalid projected values on accepted keys.
- [x] 2.4 Cover changed and identical accepted occurrences under a narrowed allowlist, including its effect on new targets and parent eligibility.
