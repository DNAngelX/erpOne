## Source dispositions

| Table | Width | Disposition |
| --- | ---: | --- |
| `plenty_elastic_sync_sync` | 8 | translate-mapped-offline |
| `plenty_elastic_sync_option` | 7 | translate-mapped-offline |
| `plenty_elastic_sync_mapping` | 7 | translate-mapped-offline |
| `plenty_elastic_sync_mapping_row` | 11 | translate-mapped-offline |
| `plenty_elastic_sync_mapping_filter` | 8 | translate-mapped-offline |
| `plenty_elastic_sync_matching` | 7 | translate-mapped-offline |
| `plenty_elastic_sync_reports` | 14 | archive-local-only |
| `plenty_elastic_sync_report_options` | 7 | archive-local-only |
| `plenty_elastic_sync_schedule_cron_starting` | 5 | archive-schedule-reconfigure-explicitly |

The widths and dispositions come from the sanitized structure manifest, column profiles and reviewed infrastructure and automation evidence. U-TABLE-0147 through U-TABLE-0155 leave positional semantics, keys and joins unresolved. The module ships no positional mappings. Creation of linked definitions or executable schedules requires separate confirmed contracts.

## Internal intake

Trusted backend intake supplies the source system, an immutable snapshot ID, one offset reader for each table, optional reviewed mappings and the complete approved assignments for the snapshot. Each reader supplies a positional row and its confirmed source subjects as separate metadata. This metadata comes from trusted intake evidence and is independent of the unresolved positions. Each subject identifies a source shop, warehouse or accounting location by its exact source key. The approved assignment for every subject must resolve uniquely to the active tenant under D-be6a4ea9cf1430e0. An empty subject list, absent assignment, ambiguous assignment or foreign assignment quarantines that occurrence without storing its payload. The tenant-scoped snapshot binds the assignment and mapping inputs before reading. Changes to these inputs or to the reader contents require a new snapshot ID.

A reviewed mapping for a translation table specifies one-based scalar positions for the canonical source key and for approved named fields, plus the allowlist of keys eligible for creation. Unresolved fields stay in encrypted local retention. Archive tables accept no mappings. Historical schedules get an archive disposition that requires explicit reconfiguration to schedule execution.

Core Import scopes canonical identity across snapshots. The fingerprint includes the positional row, its mapping and the canonical source subjects. Identical replay preserves targets and totals. A changed occurrence for an eligible tenant and previously accepted identity records a conflict even when it leaves the current creation allowlist. Retention and target writes commit with outcomes and checkpoints per occurrence. Counts include quarantine and repeats. The import emits no live workflow events and does not invoke schedulers or sync execution.
