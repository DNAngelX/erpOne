## Why

A user's tenant membership can outlast their assigned role. The current schema requires a role on every membership. Operators need to withdraw that assignment while existing sessions immediately lose the permissions it granted.

## What Changes

Allow a tenant member to have no assigned role. Provide an internal Identity action for withdrawing a specific assignment. Specify and test how active sessions observe that withdrawal and how a bearer token behaves after its holder revokes it.

## Capabilities

### New Capabilities

- `identity-lifecycle` covers the withdrawal of an assigned tenant role and revocation of the current credential.

## Impact

Identity owns the membership migration and action. The existing native identity and token operations expose the effects. The package depends on identity.users and core.security.
