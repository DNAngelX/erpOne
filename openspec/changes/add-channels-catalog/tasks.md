## 1. Channel catalog

- [x] 1.1 Publish and register the tenant-owned origin catalog and migration.
- [x] 1.2 Add synthetic regressions for durable lookup without a provider, tenant isolation, exact identifiers, replay, conflicting input and transaction rollback.
- [x] 1.3 Reuse the assignment, quarantine and replay scenarios in `tests/Feature/SettingsTenantImportTest.php` for the upstream boundary.
- [x] 1.4 Recover duplicate inserts against the current tenant-scoped association and cover identical replay and conflicts with two MariaDB connections.

## 2. Verification

- [x] 2.1 Run standalone checks available in the worker.
- [ ] 2.2 Run dependency-backed regressions, Pint and pinned strict OpenSpec validation in the isolated release gate.

PHP syntax, strict Composer validation, scoped OpenSpec structure and whitespace checks passed. Duplicate recovery passed a standalone check with the real tenant context, a PDO SQLite model double and a simulated stale read.

The release gate still needs to run `tests/Feature/ChannelsCatalogTest.php`, `tests/Feature/ChannelsCatalogConcurrencyTest.php` on MariaDB, `tests/Feature/SettingsTenantImportTest.php`, the architecture suite, Pint and pinned strict OpenSpec validation. The worker sandbox denied the local MariaDB socket bind.
