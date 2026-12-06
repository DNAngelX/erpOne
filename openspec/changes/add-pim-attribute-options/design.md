## Application contract

`CreateAttributeValue` receives a target attribute definition ID, a signed integer position and exact-language labels. It writes the value and translations atomically in the active tenant and returns the persisted value with its target ID. Translations are keyed by value and exact language. Position orders sibling values with target ID as a tie-breaker. Duplicate label text is valid.

`RegisterVariantCombination` receives an opaque caller-owned family key and a non-empty list of target value IDs. The family key is a case-sensitive UTF-8 string of up to 255 characters. Each value must belong to the active tenant and each attribute can appear only once. The sorted IDs form the target combination key. Duplicate registration in the same tenant and family raises a distinct duplicate error. A database unique constraint arbitrates concurrent requests. The family key is application input, with no claimed upstream encoding or variant identity.

## Historical intake

Use `ImportAttributes::executeOptions` with the active intake tenant, source installation, immutable snapshot, complete approved installation-to-tenant assignments, and reopenable table readers. Both import entry points share the same Core Import definition-translation stream. For approved standalone translation intake, complete the definition stream for the same tenant, installation and snapshot first. If the immutable snapshot contains no definition rows, either complete an empty definition reader through `execute` or pass `definitionStreamAbsent: true` to seal the absent stream at position zero. A sealed stream rejects later definition rows under that snapshot ID. An unfinished parent prevents approved standalone translation intake from opening the translation reader. Assignment quarantine and retention-only streams can proceed independently. Translation intake uses the prerequisite's parent validation and accepted-ID preservation.

| Stream | Width | Mapping and disposition |
| --- | --- | --- |
| `plenty_attribute2_lang` | 3 | Map positions 1–3 as definition ID, exact language and name, using the prerequisite mapping. |
| `plenty_attribute2_value` | 19 | Map confirmed fields when evidence establishes their positions. The bound evidence does not name verified fields by position, so retain the row pending value mapping. |
| `plenty_attribute2_value_lang` | 3 | Retain the row pending localized value mapping. The definition translation layout does not establish this layout. |
| `plenty_attribute2_value_market_name` | 6 | Retain the row pending verified market mapping. |
| `plenty_attribute2_value_set` | 6 | Retain the row pending verified membership. Keep extra fields in the snapshot. |
| `plenty_attribute2_value_set_id` | 4 | Retain the set-identity stream intact without extracting or joining unverified fields. |

Core Import records provenance and disposition for each occurrence. The immutable input preserves original positions and values. The package evidence cites the reviewed implementation queue, sanitized positional profiles and mapping excerpts, and the prerequisite `add-pim-attributes` delta. U-TABLE-0061–0065 and the missing upstream combination encoding constrain this mapping.

D-be6a4ea9cf1430e0 uses the shared attribute assignment binding keyed by tenant, installation and snapshot. Missing, ambiguous or mismatched assignments quarantine recognized input. A change to a binding requires a new snapshot ID. Malformed input receives Core Import's shape disposition. Historical intake suppresses live workflow events.
