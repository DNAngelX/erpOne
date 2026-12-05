## Context

The identity.lifecycle acceptance scenario concerns existing provisioned users. The erp-foundation access contract binds a token to one tenant. The identity-users contract requires identity.me.read for self lookup. No upstream REST operation, source table or service-principal provisioning contract is specified for this package.

## Decisions

- Make the membership role optional. Preserve existing assignments and the composite foreign key for every assigned role. A migration rollback requires each remaining membership to have a role so it can restore the old constraint safely.
- Expose withdrawal as an internal Identity application action. Its trusted caller supplies the authenticated actor and an active tenant context. The action requires the explicit identity.roles.revoke permission in that tenant. Provisioning controls who receives it.
- Match the tenant, target member and expected role in one conditional update. A missing or replaced assignment is a no-op. Audit successful withdrawal in the same transaction. The audit subject identifies the affected member and role within the audited tenant. The change needs no asynchronous effects.
- Use the existing live permission join and Sanctum token lookup for the next request. The credential remains authenticated after role removal. Revoking the current credential deletes that token alone.

## Scope

Historical identities remain outside the access lifecycle. Service identity provisioning, session administration endpoints and import behavior have no specified changes in this package.
