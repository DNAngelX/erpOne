## Why

ERP consumers need a tenant-scoped catalog of historical attribute definitions and their translated names.

## What Changes

- Map confirmed attribute and translation fields through Core Import and preserve unresolved definition positions with provenance.
- Reconcile both variation and item-value streams against the retained legacy snapshot.
- Publish the authorized native `GET /api/v1/attributes` operation.

## Capabilities

### New Capabilities

- `pim-attributes`: Historical attribute intake and paginated tenant attribute listing.

### Modified Capabilities

None.

## Impact

Depends on Settings Tenant, Core Import and Foundation API. Adds `pim.attributes.read`. Property-family mappings, variation and item-value links, editing and upstream REST operations are outside the assigned scope.
