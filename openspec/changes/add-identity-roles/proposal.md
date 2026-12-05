## Why

Operators need a catalog of provisioned roles in their current tenant. The four historical authorization tables have no verified joins that could support an effective grant.

## What Changes

Publish GET /api/v1/roles, check the member's explicit tenant role on action authorization, and stage the four source streams for local review.

## Capabilities

### New Capabilities

- `identity-roles` covers the tenant role catalog, role resolution and historical authorization staging.

### Modified Capabilities

None.

## Impact

Identity owns the native route, live assignments and role catalog. Foundation supplies tenant authorization and Core Import supplies per-occurrence provenance. Settings retains ownership of source location assignments.
