## Why

Order filter visibility and article branch selection have reviewed source evidence. Each needs a reproducible application contract and an inventory entry that can be maintained independently of a backup.

## What Changes

- Model opening and closing an order filter panel and opening another article in the current workspace.
- Record each function's source status and verify its observable outcome with a separate synthetic test.

## Capabilities

### New Capabilities

- `core-feature-evidence` covers the two workspace transitions and their evidence inventory.

## Impact

The internal Workspace module depends on `core.foundation` for module registration. Both transitions operate on caller-owned workspace state.
