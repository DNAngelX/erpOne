## Context

The reviewed `files.storage` queue, the `plenty_files` positional profile, and the API scope correction define the package. The profile observed integers at positions 1–5 and text at positions 6–7. U-TABLE-0214 leaves all field names, the canonical key, and the checksum column unverified. U-ATTACHMENTS leaves coverage of the historical binary source open.

## Decisions

`ImportFileMetadata` takes a source system, an immutable snapshot ID, and a reader that opens after a committed row count. The caller establishes the tenant context. Each occurrence supplies a `positions` list containing five integers and two UTF-8 strings. The caller may supply an independently verified canonical `source_key` as a nonblank string and an independently verified `sha256` as 64 hexadecimal digits. A missing or null checksum permits metadata staging with unavailable bytes. A malformed supplied checksum is quarantined. No position provides a key, checksum, or path. The recognized shape is deliberately limited to the observed profile.

The module keeps all seven accepted positions in their original order in local metadata. Core Import links each accepted target ID to its tenant, source system, table, canonical key and original snapshot position through its checkpoint and outcome records. Its fingerprint includes the positional values and the normalized expected checksum. Each recognized repeat gets a replay outcome, and a changed fingerprint preserves the first target and records a conflict. Quarantine locations and reasons commit with their checkpoints. The import emits no live workflow events.

`FindFileAvailability` takes a target ID under the active tenant. It returns null for an absent or foreign file. A known file yields its stable target ID, status and reason. Unavailable reasons are `checksum_unverified`, `missing_bytes` and `checksum_mismatch`. The bound adapter opens candidates from a private local directory at `storage/app/historical-files/{tenantId}/{fileId}`. This directory is reserved for authorized binary input. Lookup streams the candidate to compute its digest, closes the stream, and reports available only on a full matching read. Each lookup checks current availability, so adding a matching candidate can resolve an unavailable placeholder without reimporting metadata.

Migration rollback clears `plenty_files` checkpoints and outcomes through Core Import's `HistoricalImportReset` contract before dropping the staged metadata table. Reapplying the migration lets the same snapshot restart at offset zero.

An open candidate that fails during reading yields `missing_bytes`, including when the PHP error handler converts a read warning to an exception. The lookup closes the candidate stream after either result.

Both operations are application contracts. The package has zero native and source compatibility routes.
