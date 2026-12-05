## ADDED Requirements

### Requirement: Explicit tenant role resolution

An action SHALL require exactly one live membership assignment resolving to a role in the active tenant with one explicit grant of the requested permission. Unknown, withdrawn and ambiguous assignments or rules SHALL deny the action. Each request SHALL resolve the current assignment.

#### Scenario: An existing bearer loses access

- **GIVEN** a member whose assigned role grants identity.roles.read
- **WHEN** the role is withdrawn or the grant is removed
- **THEN** the next role list request with the original bearer returns 403

#### Scenario: A role or rule cannot be resolved uniquely

- **WHEN** the member has an unknown role or multiple candidate rules for the requested action
- **THEN** permission resolution denies access even if a candidate grants the action

#### Scenario: An existing grant matches under the database collation

- **GIVEN** a member with one assigned role whose sole grant is ENTRIES.READ and the registered permission is entries.read
- **WHEN** the database collation matches that grant to entries.read
- **THEN** the member can list entries until the role is withdrawn, after which the same bearer receives 403

### Requirement: Read the tenant role catalog

GET /api/v1/roles SHALL require a tenant-bound bearer, matching X-Tenant-ID, active membership and identity.roles.read. It SHALL return only provisioned tenant roles with id and name, page metadata and a server request ID. It SHALL accept page 1–10000 (default 1), per_page 1–100 (default 25) and sort name or -name (default name), ordering by name then id in the selected direction.

#### Scenario: A member pages through roles

- **WHEN** a permitted member requests successive pages in either direction
- **THEN** the ordered results and total cover only their tenant, and a page beyond the last returns an empty list

#### Scenario: The caller lacks access or supplies an invalid query

- **WHEN** a caller lacks authentication, fails a tenant or permission check, or submits an unsupported query parameter or invalid value after authorization
- **THEN** the API returns the Foundation error envelope with 401, 403 or 422 respectively and the server request ID

### Requirement: Stage historical authorization mappings

Identity SHALL account for each occurrence in plenty_user_role, plenty_user_role_link, plenty_user_role_permission and plenty_user_role_permission_relation using the stage-reviewed-authorization-mapping disposition. It SHALL retain unresolved positions in the private immutable input with tenant, installation, table, snapshot and row provenance. Staging SHALL confer no membership, role or grant.

#### Scenario: Identical rows and malformed rows are replayed

- **WHEN** a tenant stages and repeats a snapshot containing duplicate rows and an unexpected shape
- **THEN** every recognized occurrence has a pending review outcome and every malformed occurrence a shape quarantine, with stable counts, locations and access state

#### Scenario: Source references are not approved assignments

- **WHEN** role inputs coincide with a historical user key or a source location whose explicit tenant assignment is missing or ambiguous
- **THEN** settings quarantines affected location records under D-be6a4ea9cf1430e0, role mappings remain staged and those references confer no access

#### Scenario: Staging resumes after interruption

- **WHEN** a row transaction fails and the operator repeats the snapshot
- **THEN** its outcome and checkpoint advance together on retry, preserving earlier committed occurrences
