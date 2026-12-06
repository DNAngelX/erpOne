## 1. Historical analytics intake

- [x] 1.1 Implement the internal disabled staging contract for `plenty_statistic_config`.
- [x] 1.2 Preserve the Core Import rollback order and reuse the approved Settings Tenant assignment contract.

## 2. Verification

- [x] 2.1 Add synthetic unit and feature coverage for unresolved metrics, malformed input, provenance, replay, tenant isolation, interrupted intake and rollback.
- [ ] 2.2 Run the analytics tests and the assignment quarantine and binding regressions in `tests/Feature/SettingsTenantImportTest.php` in the isolated release gate.
- [ ] 2.3 Run Pint and strict OpenSpec tooling in the isolated release gate.
