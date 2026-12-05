## ADDED Requirements

### Requirement: Authorised tenant-bound identity import

The importer SHALL map the three scoped tables only when the complete authorised installation assignments resolve to the active ERP tenant. Shops and warehouses SHALL have separate identities within their organisation. An accounting location SHALL resolve its source client ID to an unambiguous Webstore identity in the same tenant and installation. Unverified values SHALL be retained locally with provenance.

#### Scenario: An organisation contains multiple shops

- **WHEN** an authorised installation supplies distinct Webstores, warehouses and accounting locations referencing those Webstores
- **THEN** the importer preserves each shop identity, stores warehouses at organisation scope, and links each location to its verified shop

#### Scenario: Separate organisations reuse source IDs

- **WHEN** two authorised organisations import matching Webstore, warehouse and accounting-location source IDs from their installations
- **THEN** their target identities and location links are independent

#### Scenario: Installation ownership or a location reference cannot be resolved

- **WHEN** installation assignments are missing, ambiguous or outside the active tenant, or a location references a missing or conflicting shop
- **THEN** the affected rows are quarantined with checkpoint and row provenance without creating effective targets for those rows

#### Scenario: An accepted default Webstore reappears in a malformed row

- **WHEN** a later snapshot contains a malformed shop row with a recoverable Webstore ID of zero and a new location references that shop
- **THEN** quarantine records the rejected key and the new location and preserves the previously imported shop and locations

#### Scenario: An old snapshot contained a shop omitted from the current snapshot

- **WHEN** a new location references a historically imported shop without an accepted or unchanged occurrence in the current snapshot
- **THEN** the new location is quarantined and existing accepted records are preserved

#### Scenario: An accepted accounting location reappears without its shop

- **WHEN** a later snapshot repeats or changes an accepted accounting location without repeating its shop
- **THEN** an unchanged row preserves its existing mapping and a changed row records a fingerprint conflict. Shop evidence is required before creating a new location.

### Requirement: Snapshot assignment binding

The importer SHALL bind the distinct assignments per intake tenant, installation and snapshot upon active tenant approval, compatible legacy assignment evidence, or an assignment-dependent row commit. Each retry SHALL use the same set regardless of order or duplicates. The importer SHALL check for a conflicting binding before opening readers and reporting success, and atomically with every new row outcome and checkpoint advance.

#### Scenario: An interrupted intake resumes with a different assignment

- **WHEN** a settings snapshot commits a shop quarantine under a missing assignment and an attempt to resume supplies an approved assignment
- **THEN** the importer rejects the attempt before opening any reader, preserves the committed quarantine and checkpoint, and creates no targets
- **AND** a retry with the original missing assignment completes the quarantines, while the approved assignment can be applied under a new snapshot ID

#### Scenario: An overlapping intake establishes a conflicting binding

- **GIVEN** an unassigned intake has opened a shop reader for an unbound snapshot
- **WHEN** an overlapping approved intake commits the same shop before the first reader yields it
- **THEN** the unassigned intake rejects the conflict even when the checkpoint skips that row, opens no later readers, and preserves the approved binding, target, outcome and checkpoints
- **AND** a conflicting binding established during an empty final reader also prevents the unassigned intake from reporting success

#### Scenario: An overlapping approved intake binds before a malformed row commits

- **GIVEN** an unassigned intake has opened an accounting-location reader for an unbound snapshot
- **WHEN** an approved intake binds the same snapshot at the same offset before the unassigned reader yields a malformed row
- **THEN** the unassigned intake fails before writing an outcome or advancing the checkpoint
- **AND** the approved intake records one quarantine with checked rejected-key provenance and seals the stream

#### Scenario: A legacy snapshot has committed row outcomes

- **WHEN** a settings snapshot with historical progress has no stored assignment set
- **THEN** the importer SHALL permit a retry only if the existing outcomes establish a compatible assignment or contain only assignment-independent shape and key rejections
- **AND** ambiguous, foreign or inconsistent historical assignment evidence requires explicit reconciliation and a new snapshot ID

#### Scenario: An unassigned replay precedes approved legacy location recovery

- **GIVEN** a legacy accounting-location snapshot whose committed rows contain only shape or key rejections recorded before rejected-key tracking
- **WHEN** an unassigned replay reaches the end of the immutable input
- **THEN** it leaves the assignment unbound, preserves committed row outcomes and checkpoint positions, and leaves dependent posting-account intake retryable
- **AND** a later replay with the approved original intake tenant recovers the canonical rejected location key without replacing targets, adding outcomes or advancing checkpoints
- **AND** repeating the approved replay preserves that state, and dependent posting-account retries quarantine links to the recovered rejected location

### Requirement: Repeatable historical import

The importer SHALL preserve targets on identical replay, record changed and malformed occurrences in quarantine, and commit target writes and their import outcomes atomically with progress. It SHALL count processed rows for each of the three tables and suppress live workflow events.

#### Scenario: A reordered snapshot is imported twice

- **WHEN** a later snapshot reorders identical valid rows, and its committed import is replayed
- **THEN** committed row counts cover all tables, target IDs and business totals remain stable, and the live outbox remains empty

#### Scenario: A checkpoint write is interrupted

- **WHEN** an import fails after a target write and before its checkpoint commits
- **THEN** the interrupted target and its outcome roll back, and retry resumes from the last durable position

#### Scenario: Settings schema is rolled back and reapplied

- **WHEN** the tenant settings schema is rolled back and migrated again
- **THEN** the same source snapshot rebuilds the settings records while checkpoints for other source tables are preserved

### Requirement: Explicitly permitted tenant store listing

The native API SHALL expose `GET /api/v1/tenants/{tenantId}/stores` to active members with `settings.stores.read` when the path matches their token-bound tenant context. The API SHALL publish only the documented store fields and return validated, deterministically ordered pages in the Foundation JSON envelope.

#### Scenario: A role has no explicit store grant

- **WHEN** a live member presents a valid token for the path and header tenant and their role lacks the registered permission
- **THEN** the API returns the Foundation forbidden response with a request ID

#### Scenario: A caller changes the path tenant

- **WHEN** a caller with store permission submits a different path tenant from their token and header
- **THEN** the API refuses access before reading store records

#### Scenario: Stores share a name

- **WHEN** a permitted caller pages through stores with matching names
- **THEN** the tenant's target IDs break ties consistently in the selected sort direction
