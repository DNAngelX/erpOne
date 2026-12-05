## Evidence and mapping

The reviewed finance.methods package cites structure-manifest.json, column-profiles.json, the payment mapping evidence and the finance-extra preset findings. No positional name, historical key or join is confirmed. The following actions apply to authorized rows of the listed widths.

| Table | Positions | Action |
| --- | ---: | --- |
| plenty_pay_method | 5 | Map only separately verified historical identity when supplied. Retain all five positions. |
| plenty_method_of_payment | 23 | Stage until mapped. |
| plenty_method_of_payment_information | 8 | Stage until mapped. |
| plenty_method_of_payment_name | 3 | Stage until mapped. |
| plenty_method_of_payment_default | 4 | Stage until mapped. |
| plenty_method_of_payment_default_name | 3 | Stage until mapped. |
| plenty_order_payment_terms | 8 | Stage until mapped. |
| plenty_referrer_to_psp | 2 | Stage until mapped. |
| plenty_preset_payment_methods | 2 | Stage preset rules pending semantic mapping. |

## Trusted input and provenance

The finance intake follows D-be6a4ea9cf1430e0. An operator supplies the complete approved tenant IDs per installation separately from the rows. The module freezes this assignment for an immutable intake before reading any table. A new snapshot is required for a changed assignment.

Supply one offset reader per table. Each reader yields positional lists in immutable occurrence order. The payment-method reader can also yield an envelope containing positions and source_key when the adapter has independently verified a publishable historical identifier. The key is a nonblank UTF-8 string of up to 255 bytes without control characters. An ordinary raw list remains eligible for local retention. No reader needs an invented column mapping or a join.

The Core Import ledger distinguishes verified keys from anonymous occurrences identified by snapshot and one-based offset. Staged duplicates retain distinct provenance. The ledger records installation/table and snapshot hashes, occurrence, outcome and target. Finance stores installation, table, disposition and encrypted positions. The published Foundation Finance PaymentMethodIdentity contract resolves the exact verified key within the active tenant and installation. Repeated verified keys use Core Import fingerprint and conflict handling. The readers operate locally and historical intake emits no provider or live events.

## Public contract

The native list exposes only id and historical_id for mapped records. The API follows the Foundation request-ID, error and paging conventions. The action permission requires an explicit grant. The public operation has a fixed order and accepts only page and per_page.
