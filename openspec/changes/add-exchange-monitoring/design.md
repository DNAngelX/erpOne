## Source disposition

| Source table | Reported width | Profiled rows | Archive disposition |
| --- | ---: | ---: | --- |
| `plenty_catalog_statuses` | 17 | 130 | Catalog execution history without replay |
| `plenty_catalog_status_logging` | 10 | 8 | Catalog logging without runtime replay |
| `plenty_channel_activity_monitor` | 11 | 129 | Channel monitoring history without provider replay |
| `plenty_api_log` | 9 | 182 | API logs without replay |

The reviewed exchange reverse specification, key evidence, API evidence, structure manifest and column profiles establish widths and archive decisions. U-TABLE-0088 has an incomplete position excerpt. U-TABLE-0082 lists an unverified position beyond the reported width. The reported shapes govern intake, and different shapes receive the Core Import quarantine disposition. Canonical keys, semantic fields, cross-table relationships and a separate export history stream remain unconfirmed.

## Intake contract

Trusted backend callers supply an active tenant, a source installation, an immutable snapshot ID, the complete approved installation assignment set and offset readers for supplied tables. Each reader starts after its table's committed offset. Readers can be supplied independently because the streams have no confirmed joins. The snapshot binds the distinct assignment set for the active tenant and installation before readers open. An assignment correction uses a new snapshot ID.

Assigned scalar positional rows are retained encrypted with their source table, installation, first snapshot and one-based source ordinal. A typed digest of the positional payload is a local archive key within the tenant, source installation and table. Core Import tracks every repeat and rejection at its own snapshot and ordinal. Identical payloads share a local archive identity, and distinct payloads receive distinct identities. This digest carries no claim about the source's business keys.

Each archive write, ledger outcome and checkpoint advances in one Core Import transaction. The module rollback clears only its streams from the ledger. Intake creates no operational projections, jobs, notifications or outbox events.
