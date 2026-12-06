## Why

Historical sync definitions, execution reports and schedules need a tenant-bound import with verifiable dispositions and no live execution.

## What Changes

- Import confirmed, approved legacy sync definitions as disabled records.
- Retain unmapped positions, execution reports and historical schedules locally with provenance.
- Apply approved source-to-tenant assignments before storing payloads or creating targets.

## Capabilities

### New Capabilities

- `infra-legacy-sync`: Internal reconciliation of nine historical sync streams.

### Modified Capabilities

None.

## Impact

Uses the Core Import ledger and the offline restore precedent from Exchange Definitions. Adds zero HTTP operations.
