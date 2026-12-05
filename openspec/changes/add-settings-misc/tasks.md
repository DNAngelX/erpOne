## 1. Historical intake

- [x] 1.1 Register the residual settings importer and its seven source stream dispositions.
- [x] 1.2 Preserve the Core Import rollback order and reuse the approved Settings Tenant assignment contract.

## 2. Verification

- [x] 2.1 Cover seven-stream reconciliation, replay, tenant isolation, interrupted intake, and unresolved task and catalog inputs with synthetic tests.
- [ ] 2.2 Run `tests/Feature/SettingsMiscImportTest.php` and the existing assignment quarantine and binding regressions in `tests/Feature/SettingsTenantImportTest.php` in the isolated release gate.
- [ ] 2.3 Run dependency-backed tests and strict OpenSpec tooling in the isolated release gate.
