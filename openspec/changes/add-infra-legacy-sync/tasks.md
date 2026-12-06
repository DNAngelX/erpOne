## 1. Historical sync import

- [x] 1.1 Register the internal module and define the nine table dispositions.
- [x] 1.2 Enforce scoped tenant assignments, confirmed mappings, disabled definitions and local archives.
- [x] 1.3 Reuse Core Import to commit each occurrence atomically and preserve accepted identities.

## 2. Verification

- [x] 2.1 Add synthetic coverage for each table, assignments, replay, rollback, and the zero-route contract.
- [ ] 2.2 Run dependency-backed feature tests, architecture checks, Pint and strict OpenSpec validation in the isolated release gate.
