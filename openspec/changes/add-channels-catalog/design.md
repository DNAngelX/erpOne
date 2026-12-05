## Scope and evidence

The reviewed `channels.catalog` queue requires historical origins to remain usable without an active provider. Provider taxonomy, source identifier formats and mappings to generic IDs are unknown. Provider adapters, discovery and synchronization are outside this change. A trusted backend caller supplies local identifiers that have already been selected for the tenant.

## Contract

`App\Foundation\Channels\OriginCatalog` publishes `record(originId, channelId)` and `resolve(originId)`. Both require an established TenantContext. The caller establishes the authorized context before using the catalog. Resolve returns the stored origin and channel identifiers or null when the origin is unknown in that tenant.

Identifiers are opaque, case-sensitive, nonblank UTF-8 strings of up to 255 bytes without ASCII control characters. Their exact bytes are preserved. Invalid inputs raise InvalidArgumentException. These constraints define the local contract independently of upstream identifier formats.

Each tenant and origin pair has one immutable channel association. A unique tenant and origin hash index makes initial recording atomic and preserves exact identifier equality on both MariaDB and SQLite. An identical association is safe to replay. Attempts to associate the same origin with a different channel raise DomainException. Several origins may share a channel. A record is self-contained and continues to resolve during provider inactivity or absence. Historical recording emits zero live workflow events.

After a duplicate insert, the catalog uses a tenant-scoped shared locking read to see the winning association even when the caller's MariaDB transaction has an older snapshot. Normal lookups follow the caller's transaction isolation.

## Source assignments

Decision D-be6a4ea9cf1430e0 remains enforced at the Settings Tenant import boundary. Source shops, warehouses and accounting locations require an approved explicit assignment. Missing, ambiguous and foreign assignments are quarantined. Previously accepted locations retain their existing mappings on unchanged replay when their shop is omitted. New location links still require verified shop evidence from the current snapshot. The catalog accepts local identifiers under the already authorized context and provides no alternate source assignment path.
