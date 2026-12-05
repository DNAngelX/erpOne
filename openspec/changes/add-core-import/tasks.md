## 1. Import contract and persistence

- [x] 1.1 Register the internal Import module and add tenant-bound checkpoints and outcomes.
- [x] 1.2 Implement streamed layout validation, source-key deduplication, quarantine and atomic restart.
- [x] 1.3 Store the accepted target ID and fingerprint and quarantine changed source rows within the checkpoint transaction.

## 2. Verification

- [x] 2.1 Add synthetic layout and application tests for both interruption windows, replay and tenant isolation.
- [x] 2.2 Cover typed fingerprints, source system and table isolation, and interruption and replay of a conflicting follow-up snapshot.
- [ ] 2.3 Run the isolated Foundation suites, API contract lint and strict OpenSpec validation.

Run `docker compose run --rm tests vendor/bin/pest tests/Feature/CoreImportTest.php` for the targeted Laravel regression suite. It compares committed state on both sides of an interruption and checks that replay of the changed snapshot leaves one conflict. The implementation workspace passed PHP syntax, streaming and fingerprint checks. A synthetic SQLite run of the application service with persistence doubles exercised rollback and replay. The full Laravel and tooling checks remain pending because the workspace lacks Composer dependencies, npm and access to the Docker daemon.
