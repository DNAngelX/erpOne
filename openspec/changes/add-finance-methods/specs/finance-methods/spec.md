## ADDED Requirements

### Requirement: Explicit installation assignment

The importer SHALL bind the complete approved assignment set to the intake tenant, source installation and immutable snapshot. Only an assignment resolving solely to the active security tenant SHALL permit retention or promotion. A missing, ambiguous or foreign assignment SHALL quarantine affected occurrences with provenance.

#### Scenario: An assignment is absent or ambiguous

- **WHEN** an intake has zero or multiple distinct approved tenant IDs, or its sole ID belongs to another tenant
- **THEN** each recognized row receives the corresponding assignment rejection without creating a catalog or staging record

#### Scenario: A retry changes the assignment

- **WHEN** a caller supplies a different assignment set for the same intake
- **THEN** the importer rejects it before opening readers or advancing progress

### Requirement: Local disposition for each source table

The importer SHALL account for each row in the nine streams according to the design mapping. It SHALL retain unverified positions as opaque local data under source provenance. Only a verified historical identifier accompanying a five-position plenty_pay_method row SHALL create a catalog identity. Intake and replay SHALL leave external access information unused and presets inactive.

#### Scenario: Source positions have no confirmed interpretation

- **WHEN** a valid raw row from each table is imported
- **THEN** the five payment-method positions are retained, the seven pending streams are staged, the preset rule is staged pending semantic mapping, and none enters the public catalog

#### Scenario: A verified historical identity accompanies a row

- **WHEN** an authorized installation supplies a payment-method row with a separately verified historical identifier
- **THEN** the identifier resolves to its stable tenant- and installation-local catalog ID and the positional data stays private

### Requirement: Repeatable reconciliation

The importer SHALL persist source keys, target or held outcomes and progress atomically for each occurrence. Identical replay SHALL preserve row counts, target identities and business totals. Changed identified rows and malformed rows SHALL be quarantined and live workflows SHALL remain idle.

#### Scenario: A payment method is repeated and then changed

- **WHEN** a later snapshot repeats one identified method and changes another with the same historical identifier as an accepted row
- **THEN** the identities remain resolvable, the changed occurrence is quarantined, and replay leaves the ledger, catalog and held rows stable

#### Scenario: A row write is interrupted

- **WHEN** a failure interrupts persistence before its progress commits
- **THEN** retry begins at the preceding durable offset and records the row exactly once

#### Scenario: An identified payment method has malformed positions

- **WHEN** an approved intake receives a verified historical identifier with four positions instead of five
- **THEN** it records one unknown-shape quarantine with the hash of the canonical historical key and no target, and replay preserves that outcome and checkpoint

### Requirement: Native payment-method list

GET /api/v1/payment-methods SHALL require live token-bound membership and finance.methods.read. It SHALL return only catalog ID and verified historical ID in the Foundation paginated JSON envelope. The operation SHALL accept page 1–10000 and per_page 1–100, defaulting to 1 and 25. It SHALL reject unsupported query parameters and order by historical ID and then target ID ascending.

#### Scenario: Equal historical identifiers span a page boundary

- **WHEN** a tenant has methods with matching historical IDs from distinct installations
- **THEN** successive pages return the tied methods in stable target ID order

#### Scenario: A caller lacks access or submits invalid paging

- **WHEN** authentication, tenant authorization or request validation fails
- **THEN** the API returns the documented Foundation JSON error with a server-generated request ID
