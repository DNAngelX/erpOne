## Evidence and scope

The reviewed `channels.adapter-contract` acceptance scenario requires two synthetic adapters to handle repeated provider deliveries idempotently and demonstrate tenant-preserving reassignment. Provider availability, upstream identifier formats, and identifier mappings remain unknown. Synthetic adapters demonstrate the local contract independently of the PlentyONE plugin runtime.

## Application contract

A trusted backend caller establishes the authorized tenant context, selects the adapter for a local provider source identifier, and submits a delivery to `ProviderEventIngestor::ingest`. An adapter normalizes its delivery into a stable event identifier and local origin and channel identifiers. The normalized event carries no tenant identifier. The source and event identifiers are opaque, case-sensitive, nonblank UTF-8 strings of up to 255 bytes without ASCII control characters. The catalog defines the same constraints for origin and channel identifiers.

The provider source identifier names a delivery stream within one tenant. The caller retains that identifier when selecting a replacement adapter. The caller also preserves the stream's event identifiers across adapter implementations. Reassignment is adapter selection at the application boundary and does not change catalog data, assign upstream entities, or alter the active tenant.

## Persistence and retry

Ingestion applies the catalog identifier validation to the normalized origin and channel before attempting to persist a receipt. A validation failure raises `InvalidArgumentException` and leaves the event key available for a corrected delivery.

A receipt belongs to the active tenant and identifies one source and event pair. A unique tenant and hash index arbitrates concurrent claims. The receipt retains exact identifiers for replay comparisons. A duplicate-key recovery uses a locking read to see the winning receipt even under an older MariaDB snapshot. An exact replay needs no catalog operation. Reusing an event key with a different normalized association raises a domain error. A new receipt and the catalog operation share one transaction. If the catalog rejects the association or the transaction rolls back, the receipt is not retained and the delivery can be retried. Receipts are internal inbound processing records. This contract defines no outbound event.

## Approved source assignments

Decision D-be6a4ea9cf1430e0 is enforced by Settings Tenant. That import boundary requires explicit approved assignments for source shops, warehouses, and accounting locations. It quarantines rows with missing, ambiguous, or foreign assignments. Callers use the already authorized tenant and accepted local identifiers. Adapter selection and event delivery provide no source-to-tenant assignment mechanism.
