## Why

Historical VAT configurations and posting accounts are needed by accounting consumers. The verified source fields identify destination country, accounting location and configuration independently. The positional evidence alone does not establish an effective tax rate.

## What Changes

- Import the two verified source tables with Core Import provenance and local retention of unmapped positions.
- Bind explicit, date-level provider evidence to matching VAT configurations. Defer missing or ambiguous evidence from effective resolution.
- Publish tenant-bound native effective VAT and posting-account reads.

## Capabilities

### New Capabilities

- `settings-vat`: Historical VAT and posting-account intake and native read contracts.

### Modified Capabilities

None.

## Impact

Depends on the country catalog from `settings.geo` and accounting locations with verified shop links from `settings.tenant`. Adds settings persistence and the explicit `settings.vat.read` permission. Journal posting, source REST emulation and instant-to-date conversion are outside this scope.
