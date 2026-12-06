## ADDED Requirements

### Requirement: Reconcile historical channel settings by disposition

The importer SHALL record an outcome for each scoped source occurrence under its declared disposition or quarantine an unrecognized shape. It SHALL preserve local snapshot provenance and leave unverified source identities and fields unmapped. Historical intake SHALL create zero live settings, provider access records, runtime statuses, or jobs.

#### Scenario: All scoped streams are replayed

- **WHEN** a synthetic snapshot supplies each of the 12 tables and the caller imports it twice
- **THEN** per-table counts, disposition outcomes, quarantine, and progress remain stable with no canonical keys or target IDs inferred
- **AND** the original positional values remain in the private source snapshot

#### Scenario: Channel settings intake shares Core Import with Legacy Sync

- **WHEN** a tenant imports and replays a synthetic channel runtime status and Legacy Sync streams with unresolved mappings, reports and a schedule
- **THEN** Core Import retains the respective channel archive, Legacy Sync pending mapping, report archive and schedule archive outcomes once per source occurrence without creating targets

#### Scenario: An occurrence is interrupted

- **WHEN** checkpoint persistence fails after writing an outcome
- **THEN** the outcome rolls back with that checkpoint advance and retry records the occurrence once from the last committed offset
- **AND** an independent tenant importing matching source coordinates has independent outcomes and progress

### Requirement: Preserve the approved Settings Tenant boundary

Shops, warehouses and accounting locations SHALL use Settings Tenant identities established through the approved assignments in D-be6a4ea9cf1430e0. Historical channel positions SHALL produce no identity association without a verified mapping.

#### Scenario: Source assignments are missing, ambiguous or foreign

- **WHEN** Settings Tenant processes affected rows and the channel intake includes apparent references to their source IDs
- **THEN** Settings Tenant quarantines the affected rows and channel intake creates no effective identity or setting from the apparent references

### Requirement: Configure target settings and adapter access separately

The module SHALL store generic enablement separately from provider adapter access references in the authorized active tenant. Generic reads SHALL omit adapter references. Target configuration changes SHALL require the `channels.settings.write` grant and commit with their audit entries. The module SHALL expose zero public operations.

#### Scenario: Adapters provide freshly provisioned access

- **WHEN** authorized target configuration enables a catalog channel and two adapters supply fresh access references
- **THEN** the generic setting exposes enablement and each adapter account has its own reference
- **AND** replay preserves settings and reference identity while explicit rotation checks the previous reference and changes only the selected account's reference
- **AND** a different tenant using the same origin and adapter identifiers can only read and change its own configuration

#### Scenario: A tenant member lacks the configuration grant

- **WHEN** a member without the write grant attempts to change enablement or record a reference
- **THEN** the module rejects the write and preserves the tenant's configuration

#### Scenario: API routes and OpenAPI are inspected

- **WHEN** the installed module and public API contract are inspected
- **THEN** the channel settings module exposes zero public operations

### Requirement: Verify freshly provisioned adapter access

The adapter SHALL provision fresh target access and supply an opaque reference through the internal contract. Before accepting the handoff, the module SHALL confirm through the adapter's uniquely registered verifier that the active tenant owns the account and that the reference was provisioned for that tenant and account.

#### Scenario: A historical credential contains another tenant's provisioned reference

- **GIVEN** tenant A has an enabled catalog channel with no approved adapter reference, and the adapter has issued a reference only to tenant B for the same adapter and account identifiers
- **WHEN** tenant A imports and replays an eight-position `plenty_market_credentials` row containing that opaque reference in a text position, with the other 11 streams empty
- **THEN** each run reports one committed occurrence with the same `configure_target_credentials` outcome and no target ID
- **AND** both runs preserve enablement and leave access unresolved without calling provisioning, storing a current reference, queuing a job, or writing to the outbox
- **WHEN** an authorized writer supplies a distinct reference freshly provisioned for tenant A through the adapter handoff
- **THEN** only that reference is stored and resolves for tenant A's channel, adapter, and account

#### Scenario: The registered adapter cannot confirm reference ownership

- **GIVEN** a writer has configured a channel in the active tenant
- **WHEN** the writer supplies a foreign reference relabeled with the active tenant, a never-provisioned reference, or a reference provisioned for another account
- **THEN** the module rejects the handoff without writing a reference or audit entry
- **AND** handoffs for an adapter without a unique registered verifier are also rejected
