## ADDED Requirements

### Requirement: Archive exchange monitoring by source table

The importer SHALL archive recognized catalog execution, catalog logging, channel monitoring and API log rows locally, preserving unverified values in encrypted positional storage with provenance. It SHALL quarantine unrecognized shapes and SHALL suppress historical runtime, provider and workflow execution. It SHALL use only confirmed source identities for relationships.

#### Scenario: An approved intake receives all four monitoring table layouts

- **WHEN** an approved intake receives recognized rows from each scoped table and an occurrence whose width differs from its reported profile
- **THEN** each recognized row is archived by source table with its positional payload and first occurrence provenance, and the unrecognized occurrence is counted as an unknown shape
- **AND** no export, provider operation or live workflow event runs

#### Scenario: UUID values overlap across some archived rows

- **WHEN** a subset of catalog status UUID-like values also appears in catalog logging or channel monitoring rows
- **THEN** all recognized assigned rows are archived independently without requiring matching parents or creating associations

### Requirement: Require an approved monitoring intake tenant

The importer SHALL require a sole explicit installation assignment to the active tenant. It SHALL quarantine recognized rows for missing, ambiguous or foreign assignments and SHALL bind the normalized assignment set before opening readers. Under decision D-be6a4ea9cf1430e0 the Settings Tenant contract requires explicit approved assignments for source shops, warehouses and accounting locations. Monitoring SHALL create no such identities or alternate assignment path.

#### Scenario: Assignment evidence is missing, ambiguous or foreign

- **WHEN** a monitoring snapshot is received without a sole approved assignment to the active tenant, even if positional values resemble records associated with a shop, warehouse or accounting location
- **THEN** the recognized occurrences receive the corresponding assignment quarantine and no payload or business identity is written

#### Scenario: An intake attempts to rebind an immutable snapshot

- **WHEN** a caller supplies a changed distinct assignment set for the same tenant, installation and snapshot
- **THEN** intake fails before opening readers or changing committed outcomes

#### Scenario: Two approved tenants receive identical positional data

- **WHEN** two tenants independently archive the same source installation, snapshot and positional row under their respective approved intake
- **THEN** they receive independent archive records and progress, and each can access only its own archive records

### Requirement: Preserve archive identities and account for every occurrence

The importer SHALL commit the archive write, outcome and offset atomically per occurrence. It SHALL preserve local identities for identical rows from the same tenant, installation and table across retries and snapshots while counting each source occurrence separately.

#### Scenario: A subset is reimported

- **WHEN** an immutable subset containing a repeated row is retried and identical rows also reappear in a later snapshot
- **THEN** every occurrence in both snapshots has a ledger outcome, archive IDs and totals stay stable, and the retry creates no duplicate outcomes or live effects

#### Scenario: A checkpoint write fails

- **WHEN** a failure interrupts an occurrence after writing its archive payload and before committing its checkpoint
- **THEN** its archive write and outcome roll back, and retry resumes at that position

#### Scenario: The populated archive migration is rolled back

- **WHEN** the archive migration rolls back after a monitoring snapshot and an unrelated stream have committed
- **THEN** it removes the monitoring tables and clears the monitoring import streams while preserving the unrelated checkpoint and outcome unchanged
- **AND** reapplying the migration lets the same monitoring snapshot archive again
