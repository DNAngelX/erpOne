## Evidence and mapping

The bound package evidence cites the sanitized `residual-settings-reverse-spec.json`, `residual-settings-dump-evidence.json` and `column-profiles.json` findings. The source profiles account for 383 rows.

| Stream | Width | Profiled rows | Outcome for recognized rows |
| --- | ---: | ---: | --- |
| `plenty_todo` | 13 | 54 | `pending_task_mapping` |
| `plenty_todo_fulltext` | 2 | 45 | `rebuild_task_search_index` |
| `plenty_base_settings` | 5 | 1 | `pending_legacy_settings_mapping` |
| `plenty_integer` | 2 | 24 | `source_only_unresolved` |
| `plenty_string` | 2 | 1 | `source_only_unresolved` |
| `plenty_text` | 3 | 129 | `source_only_unresolved` |
| `plenty_text_utf8` | 3 | 129 | `source_only_unresolved` |

The reviewed profiles establish widths and literal kinds. For tasks, the profile reports kinds only for positions 1 through 12. The meaning of position 13, canonical task and settings keys, the fulltext join, and the task-to-user reference remain unresolved. All positions currently stay in the private source. Task metadata staging and search index contents require confirmed task data, of which this package supplies none. Legacy fulltext contributes only rebuild accounting. The withheld catalog streams preserve all candidates at their source locations, including repeated apparent labels and conflicting values.

## Import contract

Call the module application entry point in a trusted active tenant context with one reader for each stream in the immutable installation snapshot. Each reader opens after the committed offset. Core Import persists the tenant, source installation and table hashes, snapshot hash, row ordinal and disposition transactionally with progress. Unexpected row layouts receive `unknown_shape`. The caller retains access to the private snapshot for resolving source locations. Rollback clears only the seven streams through the published Core Import reset contract.

Decision D-be6a4ea9cf1430e0 uses the existing Settings Tenant contract for assigning shops, warehouses, and accounting locations. Its assignment quarantine and snapshot binding scenarios apply. This intake creates no such identities. Historical user links require a confirmed key under the Identity Users contract.
