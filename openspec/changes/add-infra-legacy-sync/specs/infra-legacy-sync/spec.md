## ADDED Requirements

### Requirement: Reconcile historical sync tables offline

The importer SHALL apply the approved disposition for each of the nine legacy sync tables. Translation SHALL require confirmed, allowlisted mappings and produce disabled definitions. The importer SHALL retain recognized unresolved values and archives locally with encrypted payloads and occurrence provenance. Historical schedules SHALL require explicit reconfiguration before scheduling execution.

#### Scenario: An approved snapshot covers all dispositions

- **WHEN** an approved synthetic snapshot supplies each of the nine tables, including confirmed fields in the six translation tables
- **THEN** the confirmed allowlisted fields appear in disabled definitions and the original recognized rows are retained by snapshot, table and position
- **AND** both report tables stay local and the schedule receives a reconfiguration-required archive disposition
- **AND** no route, scheduled run or live workflow effect is created

#### Scenario: Mapping evidence is absent or the shape is unknown

- **WHEN** an assigned row has recognized width but lacks confirmed fields, or an input occurrence has an unknown shape
- **THEN** the recognized row is retained with a pending mapping disposition and the malformed occurrence is quarantined with its location

### Requirement: Require an approved source-to-tenant assignment

The importer SHALL require each confirmed source shop, warehouse and accounting location associated with an occurrence to map uniquely and explicitly to the active tenant. It SHALL quarantine missing, ambiguous or mismatched assignments before storing payloads or creating targets. Retries SHALL use the same snapshot assignments and mappings.

#### Scenario: Rows have different source assignments

- **WHEN** rows in the same table reference approved, missing, ambiguous or foreign source subjects
- **THEN** only the assigned occurrence in the active tenant can create a target or store a local payload and each rejected occurrence has its assignment reason and location

#### Scenario: An assignment failure coincides with a missing source key

- **WHEN** a recognized mapped occurrence has no usable source key and its assignment is missing or ambiguous
- **THEN** the importer commits the assignment reason and occurrence location without storing a payload or target
- **AND** an assigned occurrence without a usable key records `missing_key` and a malformed occurrence records `unknown_shape`

#### Scenario: Snapshot metadata is changed on retry

- **WHEN** a caller supplies changed assignments or projection rules for the same tenant, source and snapshot
- **THEN** the importer refuses the input before opening readers or changing committed outcomes

### Requirement: Preserve targets and reconcile every occurrence

The importer SHALL use Core Import to commit each occurrence with its checkpoint. The importer SHALL keep accepted identities and targets stable across identical replay and SHALL quarantine changed occurrences without replacing accepted targets.

#### Scenario: A second snapshot repeats accepted input

- **WHEN** a later snapshot contains unchanged rows, a duplicate accepted identity and a changed occurrence for an accepted key
- **THEN** all occurrences are counted, the changed occurrence is quarantined and target IDs, accepted source keys and business totals remain stable
- **AND** retrying that snapshot leaves retention, targets and live effects unchanged

#### Scenario: A row write is interrupted

- **WHEN** a failure occurs during a definition write after retention begins
- **THEN** the occurrence, retained payload and target write roll back and restart resumes from the previous checkpoint
