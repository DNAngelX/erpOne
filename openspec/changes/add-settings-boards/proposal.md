## Why

ERP application workflows need tenant-scoped boards, columns and tasks with validated references and reliable column moves.

## What Changes

- Add internal application operations for boards, columns, tasks, visibility, moves and object links.
- Use explicit tenant action permissions and board-level visibility.
- Keep historical task projection deferred pending confirmed mappings.

## Capabilities

### New Capabilities

- `settings-boards`: Internal tenant-scoped task boards.

### Modified Capabilities

None.

## Impact

Depends on Identity Roles, Settings Misc and the published Settings Tenant accounting-location lookup. This is an internal application contract with zero HTTP operations.
