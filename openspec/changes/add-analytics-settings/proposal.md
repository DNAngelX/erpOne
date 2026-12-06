## Why

Historical analytics settings need an accountable import path while their source fields and metric semantics remain unresolved.

## What Changes

- Stage each recognized occurrence of `plenty_statistic_config` as disabled configuration and flag its metrics as unresolved.
- Record malformed input and preserve its original source location.
- Provide an internal application contract for historical intake.

## Capabilities

### New Capabilities

- `analytics-settings`: Tenant-scoped disabled staging for historical report configuration.

### Modified Capabilities

None.

## Impact

Depends on Core Import occurrence accounting and the existing Settings Tenant assignment contract.
