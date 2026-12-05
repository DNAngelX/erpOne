## 1. File storage

- [x] 1.1 Register the file storage module and stage metadata using Core Import.
- [x] 1.2 Implement tenant-bound availability and private binary checksum verification.
- [x] 1.3 Add synthetic coverage for dispositions, replay, rollback, isolation and binary availability.
- [x] 1.4 Reset file import bookkeeping on migration rollback and return explicit unavailability for stream read failures, with synthetic regressions for both.

## 2. Verification

- [ ] 2.1 Run the targeted Laravel feature suite, architecture checks, Pint and strict OpenSpec validation.

PHP syntax checks and standalone synthetic checks passed. The standalone run exercised the migration and Core Import reset with in-memory SQLite and database test doubles, then simulated reopening the snapshot at offset zero. Availability checks covered a real stream read warning, stream cleanup, missing bytes, checksum mismatch, matching bytes and tenant boundaries. Positional row classification also passed.

The dependency-backed release gate still needs to run `tests/Feature/FilesStorageTest.php`, `tests/Feature/FilesStorageRollbackTest.php`, the architecture and contract checks, Pint, and strict OpenSpec validation.
