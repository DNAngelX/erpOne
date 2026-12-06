## Source disposition

| Table | Width | Profile count | Restore |
| --- | ---: | ---: | --- |
| `plenty_data_exchange_format` | 9 | 82 | Approved formats with confirmed fields, kept offline |
| `plenty_export` | 9 | 129 | Needed exports with confirmed fields, kept disabled |
| `plenty_export_output_params` | 6 | 129 | Allowlisted children with a confirmed export join, kept disabled |
| `plenty_export_filters` | 6 | 129 | Allowlisted children with a confirmed export join, kept disabled |
| `plenty_export_format_settings` | 6 | 130 | Allowlisted children with a confirmed export join, kept disabled |
| `plenty_api_filter` | 15 | 1 | Inactive local retention pending mapping |

Counts describe the supplied aggregate profiles. U-TABLE-0122 and U-TABLE-0201 through U-TABLE-0204 leave semantic positions, keys and joins unconfirmed. U-TABLE-0040 leaves API-filter field semantics unconfirmed. The module ships no positional mappings. The design uses the reviewed exchange reverse specification, key evidence and API evidence supplied for the package.

## Internal restore contract

Trusted backend intake provides an active tenant, installation, immutable snapshot ID, complete operator-approved assignment sets and all six offset readers. Decision D-be6a4ea9cf1430e0 requires a sole explicit assignment to the active tenant. The snapshot binds the assignment and all projection rules before reading. An assignment correction or projection revision requires a new snapshot ID.

A trusted intake can supply a confirmed per-table mapping of one-based canonical key and field positions, an explicit allowlist of canonical keys, and a parent key position for child tables. Only the mapped fields are projected. Source keys accept integers and nonblank strings, preserving exact string values. No source shop, warehouse or accounting location reference is currently confirmed. Those positions remain local until a published tenant-scoped reference contract can resolve them.

Exports complete before any child stream opens. A new child must find a currently allowlisted, accepted and nonconflicting parent occurrence in the same snapshot, installation and tenant. For a recognized row with a previously accepted key, Core Import compares fingerprints even if the current allowlist excludes the key. An identical replay preserves the target and association. The fingerprint includes the positional row and its confirmed field mapping.

Tenant-owned local storage retains recognized positional rows with installation, snapshot, table and ordinal provenance for approved intake. The payload is encrypted at rest. Assignment and shape rejections keep Core Import provenance. Retention and target writes commit with the row outcome and checkpoint. The restore invokes no live export, queue, notification or workflow event.
