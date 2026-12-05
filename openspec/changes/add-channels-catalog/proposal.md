## Why

Previously recorded order and sales origins must remain usable after the associated provider becomes inactive or is removed.

## What Changes

- Record and resolve generic origin and channel identifiers in the active tenant.
- Preserve the first accepted origin-to-channel association across repeated recording and provider availability changes.

## Capabilities

### New Capabilities

- `channels-catalog` provides the tenant-scoped origin catalog.

## Impact

The catalog publishes an internal backend contract. The package introduces zero native HTTP and upstream REST operations, and zero source-table mappings. It depends on Foundation tenancy and the existing Settings Tenant assignment and quarantine policy.
