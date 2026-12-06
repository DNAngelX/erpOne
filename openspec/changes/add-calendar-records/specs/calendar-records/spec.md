## ADDED Requirements

### Requirement: Reconcile six tenant-bound calendar streams

The importer SHALL record one outcome per occurrence of each scoped table, preserving the tenant, source installation, table, immutable snapshot and ordinal. It SHALL commit the outcome and checkpoint atomically. Unexpected row shapes SHALL receive an unknown-shape outcome.

#### Scenario: All six streams are replayed

- **WHEN** a synthetic snapshot containing each scoped stream is imported twice
- **THEN** each checkpoint equals the stream length, with one outcome per ordinal and stable source provenance, quarantine and target totals

#### Scenario: The checkpoint write fails

- **WHEN** the checkpoint update fails after an occurrence is recorded
- **THEN** the outcome rolls back and retry resumes at the last committed offset

### Requirement: Stage calendar records and archive source events

The importer SHALL stage calendar metadata, item types, buffer rules, principals and items by their specified dispositions. It SHALL quarantine unmapped staging occurrences with source provenance and keep unverified values in the local snapshot. It SHALL account for source events only in the archive disposition.

#### Scenario: Candidate identifiers repeat

- **WHEN** two rows appear to share an identifier at different ordinals and no source key is verified
- **THEN** both ordinals are preserved under their disposition without a canonical key or a live target

### Requirement: Keep unverified calendar references ineffective

The importer SHALL apply default-deny staging to principals and keep unresolved and cross-tenant references ineffective. It SHALL suppress reminders and live workflow events. Shop, warehouse and accounting-location assignments SHALL follow Decision D-be6a4ea9cf1430e0 and the Settings Tenant contract.

#### Scenario: Apparent references cannot be verified

- **WHEN** a principal or item contains an apparent reference to a missing identity or to an identity in another tenant
- **THEN** the principal grants no access and intake creates no effective links, reminders or live workflow events

#### Scenario: A location assignment is missing or ambiguous

- **WHEN** the source shop, warehouse or accounting location is imported without an approved unambiguous assignment
- **THEN** Settings Tenant quarantines the affected identity with provenance and the calendar rows confer no access or ownership

### Requirement: Keep calendar intake internal

The calendar intake SHALL publish no HTTP route.

#### Scenario: Native routes are checked against the contract

- **WHEN** registered routes and the OpenAPI contract are checked after adding calendar intake
- **THEN** neither publishes a calendar operation
