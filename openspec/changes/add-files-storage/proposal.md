## Why

Historical file metadata needs a repeatable import and a tenant-scoped availability check. Some historical binaries may be missing or may have no verified checksum.

## What Changes

- Stage metadata from `plenty_files` with Core Import checkpoints and quarantine.
- Add an internal application lookup that checks authorized candidate binaries against verified SHA-256 metadata.

## Capabilities

### New Capabilities

- `files-storage`: Historical file metadata staging and tenant-bound binary availability.

## Impact

Depends on Core Import and the Foundation tenant context. The package has zero HTTP operations. Historical binaries can be supplied separately through an authorized local source.
