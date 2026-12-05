## ADDED Requirements

### Requirement: Reconcile historical file metadata

The file module SHALL stage recognized `plenty_files` rows with a verified canonical source key under the active tenant through Core Import. It SHALL retain the seven unmapped positions locally with source provenance and quarantine unusable keys, unrecognized shapes and malformed expected checksums before advancing the checkpoint.

#### Scenario: Mixed file snapshot is replayed

- **WHEN** a snapshot contains recognized rows, a repeat, a missing key, an unknown shape and invalid checksum metadata, and the immutable snapshot is replayed
- **THEN** each occurrence has one disposition and replay preserves accepted target IDs, metadata totals and quarantine totals

#### Scenario: An accepted file has a changed fingerprint

- **WHEN** another occurrence has the same tenant, source system, table and key but changed positional metadata or a changed expected checksum
- **THEN** the module preserves the first accepted metadata and target ID and quarantines the changed occurrence

#### Scenario: A checkpoint write fails

- **WHEN** a row fails before its checkpoint and staged metadata commit
- **THEN** the failed row leaves no committed target or outcome, and a retry resumes from the durable position

#### Scenario: The historical files migration is rolled back

- **WHEN** the historical files migration is rolled back after an import, then reapplied and given the same snapshot
- **THEN** only the `plenty_files` checkpoints and outcomes are cleared, and replay starts at offset zero and commits outcomes that refer to existing file targets

### Requirement: Check file availability under the active tenant

The file module SHALL provide an internal application lookup that fails closed without an active tenant, treats foreign targets as absent, and reports available only after the candidate bytes match a verified SHA-256 checksum. The package SHALL expose zero HTTP operations.

#### Scenario: Bytes are missing or do not match

- **WHEN** an in-tenant target has no candidate bytes, candidate bytes with a different checksum, or no verified checksum
- **THEN** the result includes the stable target ID and an explicit unavailable status with the corresponding reason

#### Scenario: A candidate stream fails during reading

- **WHEN** an authorized source opens a candidate for an in-tenant target with a verified checksum and the read fails
- **THEN** the lookup closes the stream and returns the stable target ID with status `unavailable` and reason `missing_bytes`

#### Scenario: Matching bytes become available

- **WHEN** an authorized source supplies matching bytes for the same in-tenant target
- **THEN** a subsequent lookup reports available for that target ID

#### Scenario: Tenant scope is absent or different

- **WHEN** a caller looks up a target without a tenant context or with another tenant's context
- **THEN** the context-free lookup fails and the foreign lookup returns the same result as an absent target
