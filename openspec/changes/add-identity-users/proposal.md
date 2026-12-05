## Why

Historical user references need stable target identities. Importing access material or inferring memberships would grant access outside the Foundation provisioning process.

## What Changes

Reconcile the ten identity tables under the active tenant, create historical identities for confirmed user keys, and publish the authenticated caller's identity at GET /api/v1/me.

## Capabilities

### New Capabilities

- `identity-users` covers historical user identity reconciliation and tenant-bound self lookup.

### Modified Capabilities

None.

## Impact

Identity owns the source identity records and action permission. Core Import persists checkpoints and per-occurrence outcomes. Foundation supplies tenant authorization and the JSON envelope.
