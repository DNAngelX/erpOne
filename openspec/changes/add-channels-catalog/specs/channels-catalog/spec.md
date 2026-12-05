## ADDED Requirements

### Requirement: Tenant-owned origin and channel identifiers

The catalog SHALL record an immutable pairing of generic origin and channel identifiers in the active tenant and resolve it by the same origin identifier independently of provider availability. Identifiers SHALL preserve exact case and bytes and be nonblank UTF-8 strings of up to 255 bytes without ASCII control characters.

#### Scenario: A recorded origin outlives its provider

- **GIVEN** a tenant has recorded a historical origin and its channel identifier
- **WHEN** the provider is inactive or absent
- **THEN** the tenant can resolve the same origin and channel identifiers through the catalog

#### Scenario: Tenants reuse an origin identifier

- **WHEN** two tenants record the same origin identifier with different channel identifiers
- **THEN** each tenant can resolve only its own association, and an origin known only to another tenant resolves as absent
- **AND** recording or lookup without an active tenant context fails

#### Scenario: An association is submitted again

- **WHEN** the same origin and channel identifiers are recorded again in the same tenant
- **THEN** the catalog preserves the original association without creating another record
- **AND** recording the same exact origin identifier with a different channel fails and leaves the original association usable

#### Scenario: Another transaction records the association after the caller reads

- **GIVEN** a caller transaction has read a snapshot in which the origin is absent
- **WHEN** another transaction commits the origin and the caller then records the same origin
- **THEN** the catalog compares against the committed association in the same tenant
- **AND** identical replay succeeds while a different channel fails, preserving the single committed association

#### Scenario: A local identifier is invalid

- **WHEN** a caller supplies a blank, oversized, invalid UTF-8 or ASCII-control-containing identifier
- **THEN** the catalog rejects the call before reading or writing an association

### Requirement: Approved source assignment boundary

The catalog SHALL rely on the authorized tenant context. The Settings Tenant intake SHALL require approved explicit assignments for source shops, warehouses and accounting locations and quarantine missing, ambiguous or foreign assignments.

#### Scenario: A source assignment is missing, ambiguous or foreign

- **WHEN** a shop, warehouse or accounting location arrives with a missing, ambiguous or foreign assignment
- **THEN** Settings Tenant quarantines the affected row and the catalog supplies no alternate assignment path

#### Scenario: An approved snapshot omits a previously imported shop

- **WHEN** a snapshot with approved assignments repeats an unchanged accepted accounting location but omits its shop
- **THEN** Settings Tenant preserves the location mapping, while a new location still requires verified shop evidence from the current snapshot
