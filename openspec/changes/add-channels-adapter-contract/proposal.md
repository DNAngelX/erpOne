## Why

Repeated sales channel deliveries need a stable identity within the ERP security tenant. Reassigning a provider source to another adapter must preserve the tenant and the historical origin association.

## What Changes

- Publish a provider-neutral application contract for normalizing and processing inbound origin events.
- Persist tenant-scoped delivery receipts atomically with the origin catalog operation.
- Apply approved decision D-be6a4ea9cf1430e0 at the existing Settings Tenant import boundary.

## Capabilities

### New Capabilities

- `channels-adapter-contract` defines inbound normalization, event replay, and tenant-preserving adapter reassignment.

## Impact

Depends on the channel origin catalog and Foundation tenancy. The change adds one internal receipt table. Provider-specific formats, live provider integrations, upstream table mappings, and HTTP operations are outside the scope.
