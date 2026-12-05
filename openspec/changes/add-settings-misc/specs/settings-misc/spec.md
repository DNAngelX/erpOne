## ADDED Requirements

### Requirement: Reconcile residual streams with source provenance

The importer SHALL record one outcome per occurrence of each scoped stream under the active tenant, installation, table and immutable snapshot. It SHALL preserve the source row ordinal and advance the checkpoint atomically with the outcome. Unexpected widths or non-positional input SHALL receive an unknown-shape outcome.

#### Scenario: All seven streams are replayed

- **WHEN** a synthetic snapshot with rows in each of the seven streams is imported twice
- **THEN** each checkpoint equals the number of input rows, each ordinal has one outcome, and target identities and business totals remain stable

#### Scenario: A reader fails after a committed row

- **WHEN** a reader fails after its first row and then resumes from the saved checkpoint
- **THEN** the resumed stream records each remaining outcome once with the original ordinal

#### Scenario: Another tenant uses the same snapshot reference

- **WHEN** another tenant imports the same installation, table and snapshot
- **THEN** its input starts at its own offset and receives independent outcomes

### Requirement: Defer unresolved task projections

The importer SHALL stage only confirmed task metadata and link a historical user only by a confirmed source key. It SHALL defer tasks with unresolved mappings and suppress reminders and live workflow events. It SHALL account for legacy fulltext under the rebuild disposition and derive index content exclusively from confirmed task data.

#### Scenario: Task and fulltext keys remain unresolved

- **WHEN** a positional task includes apparent reminder data and a fulltext row appears to share its key
- **THEN** the task is deferred, the fulltext row is counted for rebuild, and neither produces a user link, reminder, live event or search document

### Requirement: Keep unresolved settings at their input locations

The importer SHALL stage only confirmed base settings and retain the provenance of withheld fields. The integer, string, text, and UTF-8 text streams SHALL remain source-only. Apparent catalog collisions SHALL preserve all occurrences without selecting an effective value.

#### Scenario: Apparent catalog values compete

- **WHEN** catalog candidates have matching apparent labels and different values, including candidates from different scoped catalog streams
- **THEN** each stays source-only with its own location and no effective setting is selected

### Requirement: Use the approved tenant assignment contract

Assignment of historical shops, warehouses, and accounting locations SHALL follow Decision D-be6a4ea9cf1430e0 and the Settings Tenant contract. Any such identity requires an approved explicit target tenant assignment. Missing or ambiguous assignments SHALL be quarantined by Settings Tenant.

#### Scenario: The residual streams arrive alongside an unassigned identity snapshot

- **WHEN** shop, warehouse or accounting location intake has a missing or ambiguous assignment
- **THEN** Settings Tenant records quarantine with source provenance and creates no identity for those rows, regardless of residual stream outcomes
