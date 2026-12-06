## Why

Historical calendar records need accountable intake while their source keys, field meanings and relationships remain unresolved.

## What Changes

- Reconcile six calendar streams through an internal, tenant-bound import.
- Stage metadata, item types, buffer rules, ACL principals and items as unresolved occurrences. Account for source events through an archive-only disposition.
- Preserve the source location of each occurrence and keep all imported references ineffective.

## Capabilities

### New Capabilities

- `calendar-records`: Historical calendar staging and archive accounting.

### Modified Capabilities

None.

## Impact

Uses Core Import and the existing constraints from Identity Roles and Settings Tenant. The package publishes no HTTP operations.
