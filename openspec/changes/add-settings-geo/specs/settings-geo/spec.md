## ADDED Requirements

### Requirement: Tenant-bound geography import

The historical geography importer SHALL consume every scoped table within an established tenant context. It SHALL preserve country identity by source country ID and currency identity by historical ISO 4217 alpha code. It SHALL resolve dependent references within the same tenant and source system after loading parent tables.

#### Scenario: An identical snapshot is reordered

- **WHEN** a caller imports two immutable snapshots containing identical country, currency, localization and relation rows in different orders
- **THEN** the committed counts cover each input table and the target identities, ISO codes, localized names, currency signs, links and catalog totals remain stable

#### Scenario: Two countries share ISO codes

- **WHEN** distinct source country IDs share the same two-letter and three-letter codes
- **THEN** both country targets and their original codes are preserved

#### Scenario: A parent exists only outside the current tenant or source

- **WHEN** a child refers to a country or currency absent from its tenant and source system
- **THEN** the importer records the unresolved source reference and creates no cross-boundary link

### Requirement: Preserve unverified values and replay safely

The importer SHALL locally retain unverified positional values with source provenance and SHALL exclude unresolved children, unverified subdivisions, and regional-language staging from the effective catalog. Core Import SHALL commit a new geography record and its checkpoint together. Historical writes SHALL suppress live workflow events.

#### Scenario: Subdivision codes are missing or repeated

- **WHEN** subdivision rows refer to a known country but lack a verified stable subdivision identity
- **THEN** the rows are deferred with their original positional values and verified country reference

#### Scenario: Regional-language positions are unverified

- **WHEN** an input has the known regional-language layout
- **THEN** all four values are staged with source provenance and no effective locale, language fallback or decimal format is inferred

#### Scenario: Worker serialization settings change between snapshots

- **WHEN** two workers with different PHP serialization precision settings import the same retained decimal values in distinct snapshots
- **THEN** staged records preserve their target identities and all retained values round-trip at the precision of the supplied PHP values

#### Scenario: A previously accepted localization changes

- **WHEN** a later snapshot presents changed fields for an accepted localization key
- **THEN** Core Import quarantines the conflicting row and preserves the accepted target and localized name

#### Scenario: Progress fails after writing a geography row

- **WHEN** a geography write is interrupted before the same transaction advances the checkpoint
- **THEN** the row and its mapping roll back, reopening the same snapshot resumes at that row, and the live workflow outbox stays empty
