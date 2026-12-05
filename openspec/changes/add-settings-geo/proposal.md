## Why

Historical country and currency data needs repeatable tenant-bound import so source identities, ISO codes, and localizations survive replay.

## What Changes

- Import seven scoped PlentyONE tables through Core Import.
- Keep unresolved references and unverified positional values with their source provenance.
- Keep regional settings and subdivision fields pending evidence outside the effective catalog.

## Capabilities

### New Capabilities

- `settings-geo`: Historical geography, currency and localization import.

## Impact

Depends on Core API tenant context and Core Import transactions and checkpoints. The contract is internal to the Laravel application. Source API operations, live exchange rates, translations, and effective regional formats remain pending behavior review.
