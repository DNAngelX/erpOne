## ADDED Requirements

### Requirement: Internal boards and visibility

The system SHALL provide internal board, column and task creation and board reads in the active tenant. Operations SHALL require current tenant membership, the corresponding action permission, and visibility for operations on existing boards. The creator SHALL be able to grant and revoke board visibility for other active tenant members. This contract SHALL add zero HTTP operations.

#### Scenario: An active member has no board visibility

- **GIVEN** two active members have board permissions and only one has visibility on a board
- **WHEN** the other member attempts to read or mutate the board
- **THEN** the application reports the board as unavailable and discloses no child records

#### Scenario: Visibility and current permissions are evaluated independently

- **WHEN** a caller has board visibility and the tenant read grant but lacks the write grant
- **THEN** the caller can read the board and cannot change it
- **AND** withdrawing the tenant role denies subsequent reads

### Requirement: Atomic task moves and validated object links

The system SHALL update task column membership atomically within the existing board and tenant while preserving the task identity and its validated object reference. Link changes SHALL resolve a supported local object through the owning module in the active tenant before persisting. Audits SHALL commit with successful writes.

#### Scenario: A linked task changes columns

- **GIVEN** a task references a validated local accounting location and has two columns available in its board
- **WHEN** an authorized member moves the task to the other column
- **THEN** the task keeps its ID and reference and appears only in the destination column

#### Scenario: A destination or link is outside the authorized scope

- **WHEN** a mutation uses a column from another board or tenant, or a missing or foreign accounting location
- **THEN** it fails without changing the task, its link or the audit log

#### Scenario: Historical settings lack an explicit tenant assignment

- **WHEN** historical shops, warehouses or accounting locations lack an approved, unambiguous tenant assignment under D-be6a4ea9cf1430e0
- **THEN** Settings Tenant quarantines the records with provenance and Boards cannot use them as local targets
- **AND** unresolved historical task mappings stay deferred by Settings Misc
