## ADDED Requirements

### Requirement: Tenant role withdrawal

Identity SHALL allow an actor with identity.roles.revoke in the active tenant to withdraw the specified role from a member of that tenant. Withdrawal SHALL preserve membership, tokens, the role's permissions and other members' assignments. Identity SHALL audit each changed assignment atomically.

#### Scenario: Two active sessions lose a role permission

- **GIVEN** a tenant member whose assigned role grants identity.me.read and two existing bearer tokens that each return 200 from GET /api/v1/me
- **WHEN** an authorized actor withdraws that role from the member
- **THEN** the membership persists with no assigned role and the next request with each original token returns 403

#### Scenario: A withdrawal is retried after reassignment

- **WHEN** withdrawal of the former role is repeated after the member has received a different role
- **THEN** the new assignment is preserved and no further withdrawal is audited

#### Scenario: Tenant boundaries and actor authorization

- **WHEN** an actor lacks identity.roles.revoke in the active tenant
- **THEN** withdrawal is forbidden and leaves the assignment intact
- **AND** withdrawal in one tenant preserves the member's assignments in other tenants

### Requirement: Individual bearer token revocation

Identity SHALL reject a revoked bearer token on its next authenticated request and preserve separately issued tokens.

#### Scenario: The caller revokes one of two active tokens

- **GIVEN** a member with identity.me.read and two valid bearer tokens in the same tenant
- **WHEN** GET /api/v1/me succeeds and DELETE /api/v1/tokens/current returns 204 with the first token
- **THEN** GET /api/v1/me returns 401 with that token and 200 with the second token

#### Scenario: Two revocations were authenticated before deletion

- **WHEN** two requests authenticate the same token before either commits its revocation
- **THEN** Identity records one deletion and one corresponding revocation audit
