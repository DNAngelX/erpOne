## 1. Historical identities

- [ ] 1.1 Register the SettingsTenant module and implement all three positional mappings.
- [ ] 1.2 Enforce authorised installation assignments, provenance, reference isolation and replay.
- [ ] 1.3 Add synthetic coverage for mappings, quarantine, rollback and isolation.
- [x] 1.4 Bind assignments on approved intake or committed assignment-dependent work, and cover interrupted retries and legacy rejected-key recovery.
- [x] 1.5 Reject an overlapping conflicting assignment before opening later readers or reporting success, with synthetic reader interleavings.
- [x] 1.6 Guard every new row outcome and checkpoint advance against a conflicting assignment. Cover the malformed accounting-location interleaving and approval of a shape-only import.

## 2. Store list

- [ ] 2.1 Register the permission through an additive Identity migration and publish the native route and OpenAPI operation.
- [ ] 2.2 Cover authorisation, response envelopes, validation and stable paging with synthetic contract tests.

## 3. Verification

- [ ] 3.1 Run available standalone checks and record isolated release-gate checks still pending.
  - Standalone checks passed for PHP syntax, the Composer manifest and lock, diff whitespace, the original historical row adapter contract and synthetic row layout classification. A structural check preserved all 16 scenarios from `807a876` and verified each requirement body fits within 500 characters.
  - The isolated PHP suite and Redocly passed for `082605d0`. The affected Laravel regressions, Pint and pinned strict OpenSpec validation for this candidate belong to the isolated release gate.
