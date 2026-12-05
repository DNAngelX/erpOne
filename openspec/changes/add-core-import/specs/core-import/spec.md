## ADDED Requirements

### Requirement: Stream tenant-bound positional input

The importer SHALL consume one row at a time under the active tenant and identify an accepted target by source system, tenant, table and canonical source key across snapshots.

#### Scenario: An identity occurs at another position

- **WHEN** a recognized row with an already accepted key and matching fingerprint occurs at a new position in another snapshot
- **THEN** the importer advances progress and preserves the target ID, business data and audit history

#### Scenario: Independent tenants import matching source keys

- **WHEN** two tenants import the same source, snapshot and keys
- **THEN** each tenant has its own business effects, quarantine and progress

### Requirement: Commit each outcome with progress

The importer SHALL commit the historical destination write, its import audit when applicable, the accepted target ID, fingerprint and checkpoint atomically, and SHALL resume using the last durable position. Historical imports SHALL suppress live workflow events.

#### Scenario: Interruption on either side of commit

- **WHEN** an import of two distinct valid rows and an unknown-width row is interrupted immediately before a row commit or after commit before the caller observes success, and restarted with the same input
- **THEN** the business records by source key, import audit, quarantine outcomes and final position match an uninterrupted run, and the live workflow outbox stays empty

### Requirement: Detect changed source records

The importer SHALL compare accepted and incoming fingerprints for the same source identity. A mismatch SHALL preserve the accepted record and atomically quarantine the incoming occurrence with its reason, fingerprint, source identity and snapshot location.

#### Scenario: A second snapshot changes B

- **WHEN** a second snapshot reorders A and B, preserves A and changes the payload of B
- **THEN** A retains its target, B retains its previously accepted target and fingerprint, and one conflict identifies the changed occurrence of B

#### Scenario: A conflict commit is interrupted

- **WHEN** the transaction recording a changed row fails before commit and the caller restarts and replays the second snapshot
- **THEN** restart begins at the preceding checkpoint and completes with exactly one conflict for that occurrence

### Requirement: Defer unknown input

The importer SHALL quarantine unrecognized row shapes and unusable source keys with their input location and reason before advancing past them.

#### Scenario: A future dump adds a column

- **WHEN** a row has an unknown width between two recognized rows
- **THEN** the importer records its quarantine exactly once, omits its business effects and continues with the next row
