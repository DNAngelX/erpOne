## Why

The PIM needs a typed selection contract and a repeatable intake for the scoped historical property and characteristic records.

## What Changes

- Reconcile the 22 positional streams from the reviewed `pim.properties` package using the Core Import contract.
- Bind explicit source assignments to the tenant, installation and immutable snapshot under decision D-be6a4ea9cf1430e0.
- Expose retained fields and provenance through the module application boundary. Validate selections against an explicit property type at that boundary.

## Capabilities

### New Capabilities

- `pim-properties`: Property selection validation and tenant-owned historical retention.

## Impact

Depends on the ERP Foundation, Core Import and the completed PIM Attributes prerequisite. Settings Tenant owns shop, warehouse and accounting-location identities. Settings Units owns unit types. There is no property-to-unit binding in the supplied evidence. No HTTP operation is assigned to this application package.
