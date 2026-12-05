## Context

The reviewed `settings.geo` queue, sanitized country and currency comparisons, and positional profiles define the import scope. The historical country comparison matched 277 IDs. The currency comparison matched 109 codes, and 40 historical currency-country mappings matched. The country comparison and positional profile describe separate observations.

## Decisions

`ImportGeography` accepts a source system, an immutable snapshot ID, and a reader for each of the seven tables under an established tenant context. Readers open after the committed row count. The returned count for each table includes identical replays, staged rows, unresolved references, and quarantined rows. The Foundation `HistoricalRows` interface delegates to the existing Core Import layout, fingerprint and checkpoint implementation.

| Source table | Positions and disposition |
|---|---|
| `plenty_shipping_country` | Map positions 1–3, 5–8 and 11. Use source ID for identity, including when both ISO codes repeat. Preserve the nullable state requirement as observed. Retain the numeric activation value at position 4 and unknown positions 9–10 locally. The destination and storehouse values are source references. |
| `plenty_currency` | Map positions 1–3 by historical ISO 4217 alpha code. Preserve both signs as supplied. Retain positions 4–5 locally. |
| `plenty_shipping_country_name` | Map positions 2–4 as country ID, language and name. Retain position 1 locally. |
| `plenty_shipping_country_state` | Resolve position 2 as country ID. Defer the subdivision from the catalog because a stable subdivision identity is unverified. Retain positions 1 and 3–5 locally, including absent and repeated codes. |
| `plenty_currency_name` | Map positions 2–4 as currency code, language and name. Retain position 1 locally. |
| `plenty_currency_country_relation` | Map positions 2–3 as currency code and country ID. Retain position 1 locally. |
| `plenty_regional_language` | Stage all four unverified positions with provenance. Effective language fallback, locale and decimal formats require independent evidence or a business decision. |

Load countries and currencies ahead of dependents. Scoped parent links reference the SettingsGeo table by tenant, source and target ID. If a parent is missing, keep the known source reference, any resolved parent link, and an unresolved disposition. An identical replay preserves that disposition and the stored row. Resolving a deferred row after the parent arrives requires explicit reconciliation.

Use the evidenced country ID and currency code as parent keys. For localized names, use the parent identity and source language as the local projection key. For country-currency associations, use the pair of parent identities as the local projection key. This design assumes one local value per projection key. The inferred legacy child IDs are retained for review. A competing row with the same projection key enters Core Import conflict quarantine and preserves the first accepted record. For subdivision and regional staging, use a digest of the positional content for replay deduplication. The digest identifies a staged value only. Identical staged values can share a target while each row still advances its snapshot checkpoint.

Staging digests and retained positional values use the same JSON encoding with round-trip float precision, independent of the worker's PHP serialization settings. This preserves legacy staging digests generated under PHP's default round-trip precision and keeps retained JSON numbers readable as their original PHP types.

Core Import records an immutable snapshot location for malformed rows, invalid source keys, and changed rows. SettingsGeo writes, including local deferrals, commit with the Core Import target mapping and checkpoint on the same connection. No live workflow events are emitted.

The sanitized PlentyONE Swagger and handbook provide source context for `GET /rest/orders/shipping/countries` and the currency catalog. The package makes no native HTTP contract change. Source rate direction, precision, freshness, delivery-country mutations, order-currency writes and translation behavior require further review.
