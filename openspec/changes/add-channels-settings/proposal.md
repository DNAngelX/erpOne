## Why

Channel settings intake must account for historical data while provider access is configured afresh in the target system.

## What Changes

- Account for the 12 assigned source streams with Core Import outcomes and checkpoints.
- Persist generic channel settings separately from references to fresh access provisioned by provider adapters.
- Preserve the Settings Tenant assignment and quarantine policy under D-be6a4ea9cf1430e0.

## Capabilities

### New Capabilities

- `channels-settings` provides internal channel configuration and historical reconciliation.

## Impact

Depends on Core Import, Settings Tenant, Channel Catalog and the Channel Adapter Contract. The package has zero HTTP operations.
