## ADDED Requirements

### Requirement: Reconcile historical exchange definitions

The importer SHALL reconcile all six exchange tables by occurrence. It SHALL project only allowlisted formats, needed exports and verified export children using confirmed positions. Restored targets SHALL stay offline and disabled. Unmapped recognized values and API filters SHALL remain in inactive local retention with provenance for approved intake.

#### Scenario: An approved intake contains confirmed and unconfirmed mappings

- **WHEN** a synthetic snapshot contains rows in all six tables, some with confirmed positions and allowlisted keys
- **THEN** only approved rows with confirmed mappings create disabled targets, and all recognized rows are retained and counted
- **AND** API filters receive an inactive retention disposition

#### Scenario: A new child references a missing or ambiguous export

- **WHEN** an allowlisted child references a parent absent from the current snapshot or a conflicting parent key
- **THEN** the child is quarantined with its occurrence provenance and creates no association

### Requirement: Bind restore to an approved tenant

The importer SHALL require a sole explicit approved assignment of the source installation to the active tenant. Missing, ambiguous and foreign assignments SHALL quarantine rows without creating effective targets. Retries SHALL preserve the snapshot assignment and mapping. Parent links SHALL stay inside the assigned tenant and installation.

#### Scenario: Another tenant has the same source keys

- **WHEN** a child restores in the assigned tenant and a matching parent key exists only in another tenant
- **THEN** the child creates no target or cross-tenant association

#### Scenario: Intake attempts to change a bound snapshot

- **WHEN** a retry supplies a different assignment or mapping for the same tenant, installation and snapshot
- **THEN** the importer rejects the retry before opening readers or changing committed outcomes

### Requirement: Preserve targets and count repeated occurrences

The importer SHALL commit retention, target writes, outcomes and progress atomically per occurrence. Identical replay SHALL preserve target IDs, associations and totals. Changed occurrences SHALL be quarantined. Historical restore SHALL avoid export execution and live workflow events.

#### Scenario: A snapshot repeats an unchanged row and changes another

- **WHEN** a later snapshot repeats accepted input, includes an unchanged duplicate and changes one accepted key
- **THEN** each occurrence is counted, accepted target IDs and associations remain stable, and the changed row is quarantined
- **AND** the same snapshot can be retried without duplicate outcomes or live effects

#### Scenario: An occurrence fails before commit

- **WHEN** an error interrupts a target write before the corresponding checkpoint commits
- **THEN** the target, retention and outcome for that occurrence roll back and retry resumes at its original position

#### Scenario: An accepted key returns with an invalid projected value

- **WHEN** a later snapshot supplies a recognized, allowlisted row for an accepted key with a changed value that cannot be encoded as JSON
- **THEN** the importer records a changed-row conflict with the incoming fingerprint and preserves the original target
- **AND** an allowlisted row with the same invalid value and a new key is quarantined as invalid fields

#### Scenario: A later allowlist excludes a previously accepted key

- **WHEN** a later snapshot with a confirmed mapping excludes an accepted key from its allowlist
- **THEN** a changed recognized occurrence records a conflict with its incoming fingerprint, an identical occurrence records a replay, and the original target stays intact
- **AND** excluded new keys create no targets and excluded export keys cannot authorize new child links

#### Scenario: A populated exchange migration is rolled back

- **WHEN** the exchange migration rolls back after a restore creates an export and linked children
- **THEN** it removes the exchange tables and clears the exchange import ledger
- **AND** reapplying the migration lets the same snapshot restore its definitions and links again
