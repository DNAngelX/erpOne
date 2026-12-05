## 1. Historical geography import

- [x] 1.1 Register the SettingsGeo module and bind its dependency on the Core Import application contract.
- [x] 1.2 Implement disposition, source identity, and parent ordering for all seven table layouts.
- [x] 1.3 Add synthetic coverage for replay, unresolved parents, staging, tenant and source isolation, conflicts, and checkpoint rollback.
- [x] 1.4 Use round-trip JSON precision for staged keys and retained values. Add a regression for reordered snapshots imported with different PHP serialization settings.

## 2. Verification

- [ ] 2.1 Run the targeted Laravel feature suite, architecture checks, Pint and strict OpenSpec validation.

PHP syntax checks passed. A synthetic SQLite run using persistence doubles exercised the SettingsGeo and Core Import application services across all seven tables. It preserved target IDs and full-precision values on reordered replay after a PHP precision change, quarantined a changed localization and invalid rows, enforced tenant and source isolation, and resumed after checkpoint rollback. The targeted Laravel runtime check is `docker compose run --rm tests vendor/bin/pest tests/Feature/SettingsGeoImportTest.php`. Docker daemon access was denied. The workspace also lacks installed Composer dependencies and npm, so Pest, Pint, and strict OpenSpec validation remain pending.
