## Evidence and mapping

The sanitized calendar.records evidence cites `structure-manifest.json`, `column-profiles.json` and `residual-settings-reverse-spec.json`.

| Stream | Width | Profiled rows | Import disposition | Ledger reason |
| --- | ---: | ---: | --- | --- |
| `plenty_calendars` | 14 | 14 | `stage-calendar-metadata` | `calendar_metadata_staged` |
| `plenty_calendar_objects_type` | 8 | 12 | `stage-calendar-item-types` | `calendar_item_type_staged` |
| `plenty_calendar_buffer_times` | 5 | 36 | `stage-calendar-buffer-rules` | `calendar_buffer_rule_staged` |
| `plenty_calendar_principals` | 5 | 42 | `stage-calendar-acl-default-deny` | `calendar_acl_default_deny` |
| `plenty_calendar_objects` | 29 | 3 | `stage-calendar-items-without-reminders` | `calendar_item_no_reminders` |
| `plenty_calendar_events` | 7 | 1 | `archive-calendar-event-source` | `calendar_event_source_archive` |

U-TABLE-0075 through U-TABLE-0080 remain open. Literal profiles describe observations. They establish neither field semantics nor a complete set of allowed literals. Core Import recognizes positional lists of the declared width with scalar or null values. Other inputs receive `unknown_shape`.

The five staging reasons represent quarantine pending verified keys and mappings. The event reason accounts for a row in the source archive. All input values stay in the local private immutable snapshot. The ledger locates them by tenant, installation and table hashes, snapshot hash and ordinal. No canonical key or target ID is recorded. Repeated apparent keys at distinct ordinals are distinct occurrences.

## Internal application contract

`ImportCalendarRecords::execute` takes the installation identity, immutable snapshot identity and one reader for each listed stream in the active tenant context. The caller retains the local snapshot and supplies readers that reopen it after the committed offset. An absent stream is supplied as an empty reader. The result gives committed counts per stream. Core Import commits each outcome and its checkpoint together. Rollback clears only calendar outcomes and checkpoints via Core Import.

Identity Roles remains authoritative for effective grants. Calendar principals stay in default-deny staging even when an apparent reference resembles a real role. Item intake creates no reminders. Source event intake creates no live events.

Decision D-be6a4ea9cf1430e0 delegates shop, warehouse and accounting-location identities to the approved Settings Tenant intake. It quarantines missing, ambiguous or foreign assignments with source provenance. The calendar profiles establish no join to those identities, so calendar intake leaves every apparent reference ineffective even when a corresponding identity exists.
