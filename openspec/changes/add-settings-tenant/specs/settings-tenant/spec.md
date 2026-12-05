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
