## ADDED Requirements

### Requirement: Stable attribute values and localized labels

The application SHALL persist values under an attribute definition in the active tenant with independent target identities, numeric positions and exact-language translations. Values SHALL be ordered by position and then target ID.

#### Scenario: Two values share a localized label

- **WHEN** a caller creates two values of the same attribute with the same label in one language and different positions
- **THEN** the values retain distinct IDs and both translations, and the values sort by their positions

### Requirement: Unique variant combinations

The application SHALL treat a non-empty selection of one tenant-visible value per attribute as an order-independent combination within a tenant and family. Repeated registration of the same selection SHALL report a duplicate and preserve the original key.

#### Scenario: A selection is repeated in reverse order

- **WHEN** a caller registers a two-attribute combination and submits the same value IDs in reverse order for the same family
- **THEN** the application reports a duplicate and the family has exactly one persisted key for that selection

#### Scenario: A selection includes an unavailable value or two values for one attribute

- **WHEN** a selection references a missing or foreign-tenant value or more than one value for an attribute
- **THEN** the application rejects the selection without registering a key

### Requirement: Assignment-bound historical reconciliation

Option intake SHALL bind the approved source-to-tenant assignment to the intake tenant, installation and immutable snapshot. Intake SHALL apply the verified definition translation mapping, retain rows with unresolved option mappings by their table dispositions, and atomically reconcile each occurrence with progress.

#### Scenario: An approved option translation arrives before a conflicting definition

- **WHEN** an approved standalone translation is submitted before the same snapshot's definition stream completes
- **THEN** translation intake waits for finalization and records no translation outcome or position advance
- **AND** if the completed stream records a conflict for the parent key, translation retry records `unresolved_attribute`, creates no translation, and preserves the original definition

#### Scenario: A snapshot explicitly omits definitions

- **WHEN** approved standalone translation intake explicitly declares its missing definition stream empty
- **THEN** intake finalizes that parent stream at position zero, uses the verified parent validation for translations, and disallows appending definition rows to the same snapshot

#### Scenario: One snapshot is submitted by two tenants

- **WHEN** two tenants submit matching snapshot identifiers and source rows, one without an unambiguous approved assignment and one with an approved assignment
- **THEN** each tenant has independent dispositions and progress, and only the approved intake can create target translations

#### Scenario: A snapshot is replayed or a verified translation changes

- **WHEN** the same snapshot is replayed, and a later snapshot includes a changed translation under an accepted source key
- **THEN** replay leaves outcomes and business totals stable, and the later snapshot records the conflict while preserving the original target ID and label
