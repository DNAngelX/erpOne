## Why

Historical exchange definitions need a tenant-bound restore that reconciles each source occurrence and preserves verified associations without activating exports.

## What Changes

- Restore approved formats and export definitions as offline records. Include confirmed, allowlisted children with verified export parents.
- Retain unmapped positions with local provenance and keep legacy API filters inactive.
- Apply the approved installation assignment and quarantine missing, ambiguous or mismatched assignments.

## Capabilities

### New Capabilities

- `exchange-definitions`: Internal historical restore of exchange formats and export definitions.

### Modified Capabilities

None.

## Impact

Uses the Core Import ledger and the tenant assignment rule from Settings Tenant. Adds an internal restore operation and zero HTTP operations.
