## ADDED Requirements

### Requirement: Reconcile historical unit rows

The unit module SHALL import all three assigned positional tables under the active tenant through Core Import, record a disposition for every occurrence, preserve accepted identities across identical replays, and retain unresolved accepted positions with source provenance. The module SHALL store exact decimal combination content locally, and SHALL quarantine malformed rows, changed occurrences and new children without a usable unit link.

#### Scenario: An identical snapshot is replayed

- **WHEN** a synthetic snapshot of 52 units, 104 names and 13 combinations is imported and replayed in another immutable snapshot
- **THEN** each occurrence has a disposition, target IDs and counts remain stable, and the linked combinations preserve their exact decimal text

#### Scenario: A parent is disputed and a separate child is orphaned

- **WHEN** a later snapshot changes an accepted unit and introduces new names or combinations referencing the disputed unit or an absent unit
- **THEN** the changed occurrence and unusable child links are quarantined while accepted targets remain intact

### Requirement: List the current tenant's units

The native API SHALL expose `GET /api/v1/units` to active tenant members with `settings.units.read`. The response SHALL include unit IDs, ISO codes, and localized names, with standard pagination and a server-generated request ID. Unit ordering SHALL use ISO code followed by ID to break ties.

#### Scenario: Equal ISO codes span two pages

- **WHEN** an authorized caller requests consecutive pages containing units with the same ISO code
- **THEN** the units appear once each in ID order, with only the caller's tenant records and their localized names

#### Scenario: The caller is unauthorized or requests invalid pagination

- **WHEN** authentication, tenant membership or action permission fails, or an authorized caller supplies invalid pagination
- **THEN** the API returns the applicable Foundation JSON error with a server-generated request ID
