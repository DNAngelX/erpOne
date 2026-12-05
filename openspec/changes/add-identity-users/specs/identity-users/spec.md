## ADDED Requirements

### Requirement: Reconcile historical user identities

The Identity importer SHALL process all ten named table streams under the active tenant. For an 80-position plenty_user row, only a separately confirmed canonical source ID SHALL create a credential-free historical identity. The importer SHALL record source installation, tenant, table and key provenance. Unmapped fields SHALL stay at the recorded location in the private immutable source. Imports SHALL confer no login, password, token, membership, role or permission.

#### Scenario: An operator supplies a confirmed source key mapping

- **WHEN** a recognized plenty_user row carries a usable ID at the confirmed position
- **THEN** the importer commits one historical identity and its Core Import mapping together, leaves provisioned users and access state unchanged, and returns the committed table count

#### Scenario: A key or shape is unresolved

- **WHEN** the position has no confirmed meaning, its value is unusable, or a table row has an unexpected layout
- **THEN** the importer records the missing key or unknown shape with tenant, source, table, snapshot and row location before advancing the checkpoint

#### Scenario: A snapshot is repeated or a later occurrence conflicts

- **WHEN** the caller repeats a snapshot, then imports the same key with changed fields in another snapshot
- **THEN** replay preserves table totals and target IDs, the changed occurrence is quarantined, and another tenant's mappings remain independent

#### Scenario: An identical user occurs in two snapshots

- **WHEN** a tenant imports the same confirmed user row in two immutable snapshots from one installation
- **THEN** the published acceptance lookup finds the key in both snapshots and the accepted target ID stays the same

#### Scenario: Roll back and rebuild Identity

- **WHEN** an Identity checkpoint exists for any of the ten streams
- **THEN** Core Import refuses to drop the source-table provenance it needs for reset
- **AND** rolling back Identity clears its checkpoints and outcomes so replay after restoring the schema recreates the historical targets and table totals

### Requirement: Account for excluded historical rows

The importer SHALL count each recognized occurrence of oauth_access_tokens, oauth_refresh_tokens, oauth_clients, hydra_oauth_client, plenty_customer_external_access and plenty_user_discourse separately by table as excluded authentication material. It SHALL classify plenty_user_copy_1412157172 and plenty_login_monitor as source history, and plenty_authorized_users as private-source-only. Values SHALL remain in the private source.

#### Scenario: Existing import adapters load

- **WHEN** an adapter implementing the published HistoricalRows interface with a Closure source-key extractor loads alongside fixed-disposition support
- **THEN** its original signature remains valid and callers can use a separate contract to record fixed dispositions without a target writer

#### Scenario: Reconcile one occurrence in each excluded table

- **WHEN** a snapshot contains one recognized row in each of the nine tables and the importer restarts with that snapshot
- **THEN** each checkpoint is one and has exactly one durable disposition with its location, zero targets and no authentication or authorization side effects

### Requirement: Read the current provisioned identity

GET /api/v1/me SHALL require a Foundation tenant-bound bearer token, a matching X-Tenant-ID, live tenant membership and the explicit identity.me.read permission. Success SHALL return only the integer id and tenant ULID tenant_id in data and the server request ID in the body and header.

#### Scenario: A provisioned caller reads its identity

- **WHEN** an authorized caller requests its identity
- **THEN** the API returns 200 with the authenticated user's ID and resolved tenant ULID

#### Scenario: A caller lacks valid access

- **WHEN** a request lacks authentication or its tenant binding, membership or permission check fails
- **THEN** the API returns the Foundation error envelope with 401 for missing authentication or 403 for denied tenant or permission checks
