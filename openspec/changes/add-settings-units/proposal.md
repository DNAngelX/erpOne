## Why

ERP consumers need a tenant-scoped catalog of units and their localized names. The reviewed source mapping also supports preserving exact unit/content records for later interpretation.

## What Changes

- Map `plenty_unit`, `plenty_unit_lang`, and `plenty_unit_combination` through Core Import with row dispositions and stable target identities.
- Preserve unresolved positions locally with import provenance.
- Publish the native tenant-scoped `GET /api/v1/units` operation.

## Capabilities

### New Capabilities

- `settings-units`: Historical unit catalog intake and a native paginated read.

### Modified Capabilities

None.

## Impact

Depends on Core API and Core Import. Adds module persistence and the explicit `settings.units.read` permission. Directed conversion behavior, edit operations, and upstream REST routes are outside this change.
