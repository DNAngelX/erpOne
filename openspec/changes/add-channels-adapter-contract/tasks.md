## 1. Internal adapter contract

- [x] 1.1 Publish the normalization and ingestion contracts and register tenant-owned event receipt persistence.
- [x] 1.2 Cover delivery through both synthetic adapters, replay, tenant-preserving reassignment, conflicting events, and retry after rollback.
- [x] 1.3 Specify approved assignment and quarantine behavior under D-be6a4ea9cf1430e0 and reuse the Settings Tenant import regression coverage.
- [x] 1.4 Validate normalized origin and channel identifiers before persistence and cover corrected retries using the same event key.

## 2. Verification

- [x] 2.1 Run standalone checks available in the worker.
- [ ] 2.2 Run dependency-backed feature, unit, catalog, Settings Tenant import and architecture regressions, Pint, and pinned strict OpenSpec validation in the isolated release gate.

The prior worker passed PHP syntax, strict Composer validation, scoped OpenSpec structure and whitespace checks. Its PDO SQLite model doubles exercised duplicate deliveries through both formats, adapter reassignment, conflicts, rollback and retry, and independent processing by a second tenant.

The revision passed PHP syntax, strict Composer validation, scoped OpenSpec structure and whitespace checks. Using PDO SQLite model doubles, the real ingestion service and catalog rejected five invalid deliveries before starting a transaction. Each corrected delivery reused its event key and recorded one receipt and one catalog association in the authorized tenant.

Run `tests/Feature/ChannelsAdaptersTest.php`, `tests/Unit/ProviderEventKeyTest.php`, `tests/Feature/ChannelsCatalogTest.php`, `tests/Feature/ChannelsCatalogConcurrencyTest.php`, `tests/Feature/SettingsTenantImportTest.php`, and `tests/Architecture/ModulesTest.php` in the release gate. The worker lacks the pinned test and formatting dependencies and the OpenSpec CLI.
