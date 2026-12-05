## Sources and mapping

The independently reviewed `settings.units` evidence cites the sanitized `units-mapping.json` and `implementation-queue.json` findings. The reported aggregate is 52 units, 104 names, and 13 combinations.

| Stream | Target and identity | Field disposition |
| --- | --- | --- |
| `plenty_unit` | Unit keyed by provisional position 1 | Publish position 3 as ISO code. Keep positions 1, 2, 4, 5, and 6 locally as positional data. |
| `plenty_unit_lang` | Localized name keyed by the tuple of unit identity at position 1 and exact language at position 2 | Link to the unit and publish positions 2 and 3 as language and name. |
| `plenty_unit_combination` | Unit/content record keyed by provisional position 1, linked using provisional position 2 | Keep all positions locally. Preserve position 3 as exact decimal text, including trailing zeros. |

The meaning of unit position 2, the decimal-places interpretation of position 4, and timestamp-shaped values at positions 5 and 6 remain unresolved. The combination interpretation is provisional and establishes no second unit, factor, or direction. Positive integer identities are canonicalized as decimal digits. Combination readers must supply exact decimal strings or integers without first converting them to floating point.

## Import and API contracts

The module application entry point receives a trusted active tenant context and exactly one reopenable reader per table for an immutable source installation and snapshot. It completes the unit stream before importing names and combinations. New children can link to an accepted same-tenant, same-installation unit unless its key is disputed in the current snapshot. Tenant and installation are also enforced by composite foreign keys. Core Import tracks each occurrence, including identical replays, and atomically persists the outcome, target write, and checkpoint. The accepted outcome associates each retained payload with its source key, table and snapshot occurrence. Historical intake emits no live workflow event.

The API uses the standard Foundation envelope and request ID. It returns unit ID, ISO code, and names ordered by language and ID. Units are ordered by ISO code and ID. The only list parameters are bounded page and page size. Source positions, provisional combination content, and source provenance remain local.
