## ADDED Requirements

### Requirement: Authorised attribute intake

The importer SHALL require a distinct, explicitly approved installation-to-tenant assignment matching the active tenant before writing any attribute or translation. It SHALL quarantine recognized rows with missing, ambiguous or mismatched assignments and bind the assignment set to the intake tenant, installation and immutable snapshot across retries.

#### Scenario: An assignment is absent or ambiguous

- **WHEN** a recognized row arrives with no approved tenant, multiple approved tenants or approval for a different tenant
- **THEN** its assignment rejection records the snapshot position and creates no target

#### Scenario: A retry changes the assignment

- **WHEN** the same tenant retries an immutable snapshot with a different assignment set
- **THEN** it refuses before opening readers and leaves outcomes and progress intact

#### Scenario: Two tenants receive the same snapshot

- **WHEN** one tenant imports a snapshot without an assignment and another tenant imports the same installation and snapshot with its own approved assignment
- **THEN** the first tenant retains its quarantine and the second accepts the definition, with independent outcomes and checkpoints

### Requirement: Typed attribute definitions and translations

The importer SHALL persist only verified named fields from the definition and translation layouts and retain all unmapped definition positions locally with import provenance. It SHALL separately validate marketplace option text and online-store selection descriptor text. New translations SHALL link to an accepted same-tenant and same-installation definition whose key is undisputed in the current snapshot.

#### Scenario: An option or selection descriptor has a non-text value

- **WHEN** one definition has a non-text marketplace option and another has a non-text selection descriptor
- **THEN** both new definitions are quarantined independently and valid option and selection text in other rows is preserved verbatim

#### Scenario: A translation refers to a conflicting or absent definition

- **WHEN** a new translation refers to a rejected, conflicting or missing definition key
- **THEN** the translation is quarantined with its source position

### Requirement: Reconcile archive and replay outcomes

The importer SHALL count each supplied row and record its mapped, replay, quarantine or legacy retention outcome with progress. It SHALL quarantine unusable keys with source provenance, keep variation and item-value payloads in the original snapshot, and preserve accepted identities across identical or changed occurrences.

#### Scenario: The three assigned tables are replayed

- **WHEN** a synthetic snapshot supplies definitions, variations and item values and the same rows are imported again in a reordered snapshot
- **THEN** each stream has the full row count, each recognized archive row has its retention disposition, and target identities and business totals remain stable

#### Scenario: A changed definition and an unknown shape arrive

- **WHEN** a later snapshot changes an accepted definition and supplies an unrecognized row shape
- **THEN** the changed occurrence and the unknown shape are quarantined, with the original definition preserved

### Requirement: Authorised attribute listing

The native API SHALL expose `GET /api/v1/attributes` to active members with `pim.attributes.read` in the token-bound tenant. The operation SHALL validate page, page size and sort, order by position and target ID, and return documented fields in Foundation success and error envelopes.

#### Scenario: Equal positions cross a page boundary

- **WHEN** a permitted member pages through equal-position definitions in either sort direction
- **THEN** the target IDs consistently break ties, only the member tenant contributes to totals, and each response has a server request ID

#### Scenario: A request fails access or list validation

- **WHEN** the token is absent, its tenant or permission is invalid, or the authorized request supplies invalid list parameters
- **THEN** the API returns the corresponding Foundation error with a request ID
