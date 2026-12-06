## ADDED Requirements

### Requirement: Stage historical analytics configuration disabled

The internal importer SHALL stage each recognized `plenty_statistic_config` occurrence with reason `analytics_config_disabled` and flag its metric mapping as unresolved. A recognized row SHALL be a positional list of integer, text, text and integer. Other inputs SHALL receive an `unknown_shape` outcome. The importer SHALL withhold all four values at the original source location.

#### Scenario: An apparent metric has no verified mapping

- **WHEN** a recognized row contains apparent metric or report settings
- **THEN** its outcome reason is `analytics_config_disabled`, indicating unresolved metric mapping
- **AND** intake creates no live report, calculated metric, target key or workflow event

#### Scenario: A row has an unexpected layout

- **WHEN** a row has an unexpected width, a non-positional layout or an unexpected literal kind
- **THEN** its outcome records unknown shape at its original ordinal and counts toward progress

### Requirement: Account for every scoped source occurrence

The importer SHALL require a trusted active tenant context and an immutable installation snapshot. It SHALL preserve the tenant, source installation, table, snapshot and ordinal for every outcome. The outcome and checkpoint advance SHALL commit atomically.

#### Scenario: Identical rows and malformed rows are replayed

- **WHEN** the same snapshot with identical recognized rows and malformed rows is imported twice
- **THEN** each occurrence has one stable outcome at its original ordinal and the committed position equals the input count

#### Scenario: Intake resumes after a reader failure

- **WHEN** a reader fails after a committed row
- **THEN** the next attempt starts at the saved offset and records only the remaining occurrences

#### Scenario: Checkpoint advancement fails

- **WHEN** writing the next position fails after its outcome has been inserted
- **THEN** the outcome rolls back with the position and a retry records that occurrence once

#### Scenario: Two tenants import the same snapshot reference

- **WHEN** another tenant imports the same installation, table and snapshot
- **THEN** its input starts at its own offset and it receives an independent ledger and checkpoint

### Requirement: Use the approved Settings Tenant ownership contract

Historical shop, warehouse and accounting-location assignment SHALL follow Decision D-be6a4ea9cf1430e0. Settings Tenant SHALL require explicit approved ownership and quarantine missing or ambiguous assignments. Analytics staging SHALL infer no identity link from unresolved positions.

#### Scenario: Analytics arrives alongside unassigned tenant identities

- **WHEN** Settings Tenant receives shop, warehouse or accounting-location rows with missing or ambiguous assignments
- **THEN** it quarantines those rows with their source provenance and creates no identity for them
- **AND** the analytics occurrences each retain their own disabled or unknown-shape outcome
