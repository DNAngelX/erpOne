## Why

An ERP organisation needs distinct shop, warehouse and accounting-location identities when importing historical PlentyONE settings. The approved decision D-be6a4ea9cf1430e0 places those identities inside the existing ERP security tenant.

## What Changes

- Import the three confirmed positional layouts with explicit installation authorisation, stable identities and quarantine provenance.
- Publish the tenant-scoped store list under `GET /api/v1/tenants/{tenantId}/stores` with the separately granted `settings.stores.read` permission.

## Capabilities

### New Capabilities

- `settings-tenant`: Historical organisation and shop identities with a native store list.

## Impact

Depends on Core API, Core Security and Core Import. Source REST routes, locale defaults, order routing, item publication, warehouse allocation and stock rules are outside this change.
