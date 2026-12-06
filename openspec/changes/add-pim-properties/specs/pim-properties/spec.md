## ADDED Requirements

### Requirement: Typed property selection

The module SHALL keep property generations, selection options, groups and unit types as separate contracts. The application SHALL reject a selection for a property type that does not admit options and an option belonging to a different property.

#### Scenario: An incompatible selection is submitted

- **WHEN** a caller supplies a selection option for a non-selection property
- **THEN** the application rejects the submission with a property type validation error

### Requirement: Provenance of retained fields

The importer SHALL preserve positions without verified meaning under the scoped table's disposition. The application SHALL resolve retained fields only in the active tenant and return the source table, installation, snapshot and one-based row and field positions.

#### Scenario: A legacy field remains visible

- **WHEN** an approved intake retains a Property v1 row and a caller in the intake tenant requests a retained position
- **THEN** the application returns that field with its source provenance and Property v1 archive disposition
- **AND** lookup of the same retained identity in another tenant yields no field

### Requirement: Explicit source assignment

The importer SHALL apply decision D-be6a4ea9cf1430e0 by requiring an approved assignment matching the active tenant. It SHALL quarantine recognized rows from an installation whose assignment is missing, ambiguous or for a different tenant. The distinct assignment set SHALL be bound to the intake tenant, installation and immutable snapshot.

#### Scenario: Two tenants receive the same snapshot

- **WHEN** one tenant imports without an assignment and a second tenant imports the same installation and snapshot with its own approved assignment
- **THEN** the first tenant's rows are quarantined and the second tenant retains its own rows
- **AND** a retry with a changed assignment set for either tenant is rejected before reading rows

### Requirement: Reconciled and repeatable property intake

The importer SHALL account for each supplied occurrence and commit its retention or quarantine outcome atomically with the checkpoint. It SHALL preserve retained identities on replay and quarantine malformed shapes.

#### Scenario: An approved snapshot is replayed

- **WHEN** all scoped tables are supplied and the same rows are replayed in the same or a reordered snapshot
- **THEN** committed row totals cover every supplied occurrence and retained identities and totals stay stable

#### Scenario: Equivalent cells arrive through shared references

- **WHEN** a later snapshot supplies the same positional values through shared PHP references
- **THEN** intake records a replay of the original retained identity

#### Scenario: Floating-point cells differ in their binary representation

- **WHEN** approved snapshots supply rows that differ only in the bits of a floating-point cell
- **THEN** each row receives its own retained identity and a field lookup preserves the exact bits of that cell

#### Scenario: Persistence is interrupted

- **WHEN** a retention write fails before the row transaction commits
- **THEN** its outcome and checkpoint advancement roll back with it and retry resumes at that row
