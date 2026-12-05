## Why

A caller that loses its connection around commit cannot tell whether a row took effect. Core import needs a durable restart point and a record identity shared by retries.

## What Changes

- Add an internal streaming application contract for tenant-bound import of positional rows.
- Commit each new target mapping or quarantine disposition together with progress.
- Compare row fingerprints on repeated source keys. Defer changed rows for source-specific resolution.
- Exercise interruption, restart and a reordered follow-up snapshot with a synthetic historical writer.

## Capabilities

### New Capabilities

- `core-import` provides resumable import of immutable streams with caller-supplied source identities.

### Modified Capabilities

None.

## Impact

Depends on the Foundation tenant context and the application database. The Import module owns its checkpoint and outcome tables. The six native API operations retain their existing contract.
