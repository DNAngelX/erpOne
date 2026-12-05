## ADDED Requirements

### Requirement: Tenant-scoped provider delivery processing

The internal ingestion contract SHALL normalize provider deliveries using a provider adapter and record the origin through the published catalog in the authorized active tenant. It SHALL identify a delivery by the exact source and event identifiers within that tenant. The receipt and the catalog operation SHALL commit atomically.

#### Scenario: Two synthetic adapters each receive a repeated delivery

- **GIVEN** two synthetic adapters normalize different delivery formats from distinct provider sources
- **WHEN** each source sends an event twice in the same tenant, with both sources using the same event identifier
- **THEN** each source retains one receipt and its tenant-owned catalog association

#### Scenario: An event identifier is reused with changed normalized data

- **GIVEN** an event was processed in the active tenant
- **WHEN** the same source and event identifier arrive with a different normalized origin or channel
- **THEN** ingestion rejects the delivery and preserves the original receipt and association

#### Scenario: An association fails during event processing

- **WHEN** a new event attempts to record a different channel for an existing origin
- **THEN** ingestion fails without retaining its receipt
- **AND** a retry with a valid association can claim that event identifier

#### Scenario: An adapter produces an invalid catalog identifier

- **WHEN** a normalized origin or channel identifier violates the catalog identifier rules
- **THEN** ingestion raises `InvalidArgumentException` before writing either a receipt or a catalog association
- **AND** a corrected delivery can reuse the same source and event identifiers

#### Scenario: The tenant is absent

- **WHEN** ingestion runs without an authorized active tenant
- **THEN** it fails before invoking the adapter

#### Scenario: Two tenants share event identifiers

- **WHEN** two authorized tenants receive deliveries with the same source and event identifiers
- **THEN** each tenant processes its delivery independently and can only resolve its own origin association

### Requirement: Tenant-preserving adapter reassignment

The caller SHALL retain the authorized security tenant, provider source identifier, and stable event identifiers when reassigning a source to a replacement adapter. A reassignment SHALL preserve the existing origin-to-channel association.

#### Scenario: A source moves to the replacement adapter

- **GIVEN** the first adapter recorded an event and its origin association within an authorized tenant
- **WHEN** the caller reassigns that source to the second adapter, replays the event, and delivers a new event
- **THEN** the replay retains the same receipt and origin association
- **AND** the new event is recorded within the same tenant while the original association remains unchanged

### Requirement: Approved source assignment boundary

Settings Tenant SHALL require explicit approved source-to-tenant assignments for shops, warehouses, and accounting locations under decision D-be6a4ea9cf1430e0. Adapters SHALL process local identifiers within the authorized tenant supplied by the backend caller.

#### Scenario: Source assignments are approved

- **WHEN** Settings Tenant processes source rows with explicit approved assignments for the active tenant
- **THEN** accepted targets are available for callers to use as local identities under that tenant

#### Scenario: Source assignments are missing, ambiguous, or foreign

- **WHEN** Settings Tenant processes a shop, warehouse, or accounting location with a missing, ambiguous, or foreign assignment
- **THEN** it quarantines the affected row without creating an effective target for it
- **AND** the adapter contract provides no alternate assignment path
