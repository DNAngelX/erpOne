## Reviewed mapping

The independently reviewed research result D-f05820ac085d6bb8 cites the sanitized `attributes-reverse-spec.json` and `column-profiles.json` excerpts. The scoped table dispositions come from the `pim.attributes` package evidence. Positions are one-based.

| Source stream | Mapping and disposition |
| --- | --- |
| `plenty_attribute2` | Position 1 is the canonical integer ID. Publish position 2 as backend name, 4 as integer position, 8 and 9 as marketplace option text, 18 as online-store selection type text, and 19 as marketplace option text. Preserve every other position from the 21-column layout locally, linked to the accepted Core Import outcome. |
| `plenty_attribute2_lang` | Use the tuple of attribute ID at 1 and exact language at 2 as the translation identity. Publish language and name at 3. |
| `plenty_attribute2_item_variation` | Record the legacy-only disposition for the profiled six-column layout. |
| `plenty_attribute2_item_value` | Record the legacy-only disposition for the profiled five-column layout. The conflicting reference to position 6 remains unresolved. |

Marketplace option text and the online-store selection descriptor are separate typed fields. Each requires UTF-8 text and preserves its observed spelling and spacing. Upstream enumerations and the types and identities of actual variation or item values remain unknown. Unknown archive shapes are quarantined with their original snapshot location and remain in the legacy snapshot. Archive-only rows have provenance and disposition in Core Import. Their payload stays in the immutable input.

Definition identities use canonical decimal digits. Position accepts signed integers and exact decimal integer strings within the signed 64-bit range. Translation keys use the canonical definition ID and the exact language string.

## Intake contract

Import receives the active tenant, installation and immutable snapshot identifiers, a complete operator-approved installation-to-tenant assignment map, and reopenable readers for the three scoped tables. A translation stream is processed when supplied, immediately after definitions. New translations require a same-tenant, same-installation parent and no conflicting occurrence for its key in the current snapshot. The database enforces tenant and installation on the parent reference.

D-be6a4ea9cf1430e0 requires approved explicit assignment. A distinct singleton matching the active tenant authorizes intake. Missing, ambiguous and mismatched assignments quarantine recognized rows. The module binds the assignment set to the intake tenant, installation and snapshot before opening readers. A corrected set for the same tenant and installation requires a new snapshot ID. Core Import preserves identities across snapshots and atomically records each occurrence with progress. Intake emits no live workflow events.

## Native contract

The list exposes target ID, mapped public definition fields and translated names. Sort accepts `position` (default) or `-position` and breaks ties by target ID in the selected direction. Names are ordered by language and ID. The Foundation page envelope accepts `page` from 1 to 10000 and `per_page` from 1 to 100, defaulting to 1 and 25. Source identifiers, unresolved positions and archive provenance are local.
