## Evidence and boundaries

Decision D-be6a4ea9cf1430e0 defines the ERP tenant as the security boundary. The sanctioned historical comparisons for `GET /rest/webstores`, `GET /rest/stockmanagement/warehouses` and `GET /rest/accounting/locations/{locationId}` matched 3, 15 and 9 historical identities respectively. Source Webstore ID, source Plenty-ID and target tenant ID are distinct.

## Import contract

The internal importer takes an opaque source installation ID, an immutable snapshot ID, one resume reader for each table, and the complete installation-to-tenant assignments supplied by the authorised intake operator. Assignments are trusted application input separate from the positional rows. An unassigned installation, a set containing multiple distinct tenant IDs, or a sole assignment to a tenant other than the active tenant quarantines the input under the active intake context. The importer never changes tenant context from that input. Use a new snapshot ID after an explicit reconciliation of a completed intake. There is no public import or assignment endpoint.

| Table | Width | Verified positions and disposition |
|---|---:|---|
| `plenty_webstore` | 6 | 1 Webstore ID, 2 type, 3 store identifier, 4 name. Retain the unknown position 5 and legacy plugin set ID at position 6 locally with provenance. |
| `plenty_storehouse` | 27 | 1 warehouse ID, 2 name, 7 type ID, 13 storage location type, 14 storage location zone, 21 logistics type. Retain the other positions locally. Each warehouse belongs to the organisation. |
| `plenty_accounting_location` | 4 | 1 accounting-location ID, 2 historical country ID, 3 name, 4 Webstore reference. The reference must resolve to a shop in the same tenant and installation. There is no direct Plenty-ID mapping. |

Core Import keys business identities by tenant, installation, table and canonical decimal source ID. The source default Webstore ID is zero. Warehouse and accounting location source IDs are positive. The importer finishes the shop table before importing accounting locations. Core Import records whether a shop was first accepted, replayed unchanged or rejected with a recoverable key in this snapshot. New locations require present, accepted shop evidence in the same snapshot. A missing, conflicting or rejected shop quarantines the location. The accounting-location FK enforces both tenant and installation equality.

Each business write, its Core Import outcome and progress commit together. Core Import attaches quarantines to a tenant-scoped checkpoint and row position with a source/table hash and immutable snapshot hash. Accepted records retain the source installation, table by model, canonical key and any unverified positions. Replays preserve accepted targets and progress. Historical writes carry import provenance and emit no live workflow events.

A schema rollback removes the three target tables and their corresponding import outcomes and checkpoints through the Core Import reset contract. A migrated installation can then reapply the same snapshot. The import state of other tables is preserved. The underlying provenance migration refuses to roll back out of order while dependent checkpoints or occurrence markers persist, including after a clean import.

## Native contract

`GET /api/v1/tenants/{tenantId}/stores` requires a bearer token bound to the tenant header, an active membership and `settings.stores.read`. The ULID path value must match the resolved tenant before a store query. The list publishes target ID, historical Webstore ID, store identifier, type and name. The default order is `name`; `-name` reverses it. Both use the target ID as a secondary key in the same direction. The list defaults to page 1 and 25 per page, with bounds of 10,000 and 100. The Foundation envelope provides page metadata and a server-generated request ID. The permission migration registers the catalog entry for new and existing databases. Roles acquire it through an explicit grant.
