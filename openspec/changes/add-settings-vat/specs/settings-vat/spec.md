## ADDED Requirements

### Requirement: Historical tax and posting-account intake

The system SHALL map only verified source positions, retain other positions locally, and account for each row in the tenant-scoped historical import ledger. Historical writes SHALL commit with provenance and SHALL emit no live workflow events.

#### Scenario: An authorized installation provides both tables

- **WHEN** an authorized snapshot contains a VAT row and a posting account referencing an existing location, and the VAT row references an existing destination country
- **THEN** the destination country, accounting location and VAT configuration remain independently identifiable, the textual posting account retains leading zeros, and unverified positions remain local

#### Scenario: A reference crosses an import boundary

- **WHEN** an identity resolves only in a different tenant or installation, or the installation assignment is missing or ambiguous
- **THEN** the occurrence is quarantined with checkpoint provenance and creates no target

#### Scenario: A snapshot is replayed or interrupted

- **WHEN** the same snapshot is replayed or an intake fails before committing
- **THEN** replay preserves target IDs and counts, and a failed intake leaves no partial target or checkpoint changes
- **AND** equivalent positional lists with the same provider evidence preserve their fingerprint

#### Scenario: An invalid shape retains a recognized identifier

- **WHEN** a VAT or posting-account row is malformed but its source ID remains recoverable
- **THEN** the ledger identifies the disputed row, any accepted VAT configuration returns a conflict for its validity period, and any accepted posting account is excluded from reads
- **AND** a malformed country or accounting location in the same snapshot with a recoverable identifier prevents new targets from using the disputed parent
- **AND** intake checks each posted outcome against the scoped import ledger as rows are streamed

#### Scenario: An upgrade encounters previously committed parent rejections

- **WHEN** a new VAT configuration or posting account needs a parent from a snapshot with unchecked legacy rejections
- **THEN** the intake reports that parent provenance is incomplete and leaves both VAT streams retryable without advancing their checkpoints
- **AND** replaying the original immutable parent snapshot inspects the rejected positions and records recoverable canonical keys without changing accepted IDs, outcome counts or checkpoint positions
- **AND** retry quarantines links to recovered rejected keys, excludes those children from reads and allows links through clean snapshots
- **AND** recovery for accounting locations requires an authorized source installation assignment
- **AND** recovery verifies rejected positions in bounded pages and rolls back recovered keys if the input ends early

#### Scenario: An interrupted parent stream is resumed

- **WHEN** a country or accounting-location stream for the current snapshot has started and has yet to reach the end of its immutable input
- **THEN** a dependent VAT intake remains retryable and advances neither VAT checkpoint
- **AND** once the parent import completes, dependent intake respects its recorded conflicts and quarantined keys
- **AND** concurrent imports read current parent completions and conflicts through the shared checkpoint lock
- **AND** a parent successfully committed on another connection before the dependency check is available for linking
- **AND** dependent intake checks readiness from the completed parent checkpoint without scanning its row outcomes

#### Scenario: A snapshot inherits previously imported parent records

- **WHEN** a VAT intake links to an existing country or accounting location and the same snapshot contains no matching parent stream
- **THEN** the intake records the parent stream as empty under the same checkpoint lock
- **AND** later attempts to append rows to that immutable stream fail before changing the recorded parent evidence
- **AND** the append check also applies when recovery is unavailable because the source assignment is missing
- **AND** a quarantined VAT or posting-account row does not seal an absent parent stream

### Requirement: Explicit historical VAT evidence

The system SHALL resolve effective VAT using uniquely matched typed provider evidence for the requested destination country, accounting location and calendar date. The validity interval SHALL include the start date and exclude the invalid-from date.

#### Scenario: Evidence matches the independent dimensions

- **WHEN** a caller requests an in-range date for the matching country and location
- **THEN** the API returns the historical configuration and exact rate percentages and exposes assigned tax revenue accounts independently of general posting accounts

#### Scenario: Provider evidence is insufficient or competing

- **WHEN** evidence is missing, invalid, unmatched, or ambiguous
- **THEN** that evidence supplies no effective rates

#### Scenario: More than one eligible configuration covers the date

- **WHEN** configurations with the requested country and location have overlapping validity, or an in-range target is disputed
- **THEN** the API returns conflict without selecting a rate

### Requirement: Tenant-authorized VAT settings reads

The system SHALL expose native, permission-checked reads at `GET /api/v1/tenants/{tenantId}/settings/vat/effective` and `GET /api/v1/tenants/{tenantId}/settings/posting-accounts` with Foundation response envelopes.

#### Scenario: Equal posting positions span pages

- **WHEN** an authorized caller pages through accounts for a location
- **THEN** the accounts are ordered by position and target ID, and other locations, tenants and import-only data are excluded

#### Scenario: An authorization or validation check fails

- **WHEN** the request has an invalid input, lacks access or selects a foreign resource
- **THEN** the API returns the corresponding Foundation error without disclosing foreign data
