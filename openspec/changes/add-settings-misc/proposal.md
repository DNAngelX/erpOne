## Why

The historical settings and task streams need row-level accounting before any confirmed fields can be used in ERP.

## What Changes

- Reconcile the seven assigned streams with Core Import using their reviewed dispositions.
- Preserve unresolved rows at their original private source locations.
- Suppress task reminders and live workflow effects during historical intake.

## Capabilities

### New Capabilities

- `settings-misc`: Tenant-scoped historical task and residual settings reconciliation.

### Modified Capabilities

None.

## Impact

Depends on Core Import and the existing tenant settings and historical user identity contracts. The package adds an internal import entry point.
