## 1. Implementation

- [x] 1.1 Register the channel settings module and reconcile the 12 assigned streams through Core Import.
- [x] 1.2 Persist generic target settings and fresh adapter access references under the active tenant.
- [x] 1.3 Add synthetic coverage for every disposition, assignment quarantine, replay, independent tenants, interrupted commit, fresh provisioning and the absence of public routes.
- [x] 1.4 Verify account and reference ownership with the registered adapter before accepting a handoff. Cover foreign, unissued and wrong-account references and missing or ambiguous verifier registration.
- [x] 1.5 Integrate the channel settings and Legacy Sync dispositions in Core Import. Cover both importers in one tenant with synthetic replay.
- [x] 1.6 Cover intake and replay of a historical credential containing another tenant's opaque reference, then verify access through a fresh active-tenant handoff.

## 2. Verification

- [x] 2.1 Run standalone checks available in the worker.
- [ ] 2.2 Run dependency-backed regressions, Pint and pinned strict OpenSpec validation in the isolated release gate.

The three-way merge reproduced the conflict in `HistoricalRowRejection`. The repaired baseline passed a standalone synthetic replay using both importers and the Core Import implementation with in-memory persistence doubles. Replay preserved 21 outcomes across the 12 channel settings and nine Legacy Sync streams with all 12 disposition reasons. PHP syntax, strict Composer validation, scoped OpenSpec structure, route scope and whitespace checks passed.

Prior candidate evidence includes a standalone handoff check with SQLite-backed Laravel doubles covering rejection without reference or audit writes, a valid handoff, rotation, replay and tenant isolation. Run `ChannelsSettingsImportTest.php`, `ChannelTargetSettingsTest.php` and `LegacySyncImportTest.php` together in the isolated release gate, along with Settings Tenant and Core Import regressions, prerequisite channel tests, the architecture suite and OpenAPI route parity.

A standalone run of the channel and Core Import use cases with in-memory persistence doubles verified that replay resumes at offset one and preserves the single `configure_target_credentials` outcome with no target ID. The release gate covers the complete fresh-access feature test.
