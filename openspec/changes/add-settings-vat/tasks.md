## 1. Historical intake

- [x] 1.1 Publish scoped dependency identity lookups and add the VAT settings schema.
- [x] 1.2 Implement both positional import dispositions, typed evidence joining, provenance, dispute handling and replay.
- [x] 1.3 Recover legacy country and location rejection provenance on parent replay and leave VAT checkpoints retryable while recovery is pending.
- [x] 1.4 Bind and verify the VAT assignment for both streams before checkpoint resume, including existing snapshots.

## 2. Native contract

- [x] 2.1 Publish authorized effective VAT and paginated posting-account reads in OpenAPI.

## 3. Verification

- [x] 3.1 Add synthetic import, rollback, tenant isolation, effective date and API contract tests.
- [ ] 3.2 Run dependency-backed tests and strict contract tooling in the isolated release gate.
- [x] 3.3 Add a synthetic upgrade regression for both parent streams and a clean snapshot control.
- [x] 3.4 Cover changed-assignment replay, legacy binding against committed outcomes, and legacy and fresh empty snapshots with synthetic fixtures.
