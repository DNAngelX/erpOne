## Historical intake

The sanitized package evidence cites channel-settings-reverse-spec.json and listing-derived-reverse-spec.json. Core Import recognizes positional lists of the declared width with scalar or null values.

| Source table | Width | Disposition | Outcome reason |
| --- | ---: | --- | --- |
| `plenty_channel_statuses` | 10 | Archive historical status | `archive_runtime_status` |
| `plenty_channel_process_statuses` | 22 | Regenerate state in the target runtime | `regenerate_runtime_status` |
| `plenty_item_listing_market_ebay_seller_profile` | 6 | Archive provider profile | `archive_provider_profile` |
| `plenty_market_inactive_sku` | 15 | Archive only | `archive_only` |
| `plenty_market_inactive_sku_tmp` | 15 | Archive only | `archive_only` |
| `plenty_market_credentials` | 8 | Configure fresh target access | `configure_target_credentials` |
| `plenty_amazon_settings` | 7 | Configure in Amazon adapter | `configure_in_channel_adapter` |
| `kaufland_settings` | 2 | Configure in Kaufland adapter | `configure_in_channel_adapter` |
| `plenty_market_component` | 4 | Defer pending verified generic mapping | `defer_generic_channel_mapping` |
| `plenty_amazon_account_channels` | 5 | Defer to adapter | `defer_to_channel_adapter` |
| `plenty_item_listing_market_account` | 9 | Defer to adapter | `defer_to_channel_adapter` |
| `plenty_market_storno` | 4 | Adapter only | `adapter_only` |

The package has no verified key definitions from modules.json or confirmed mappings for the 12 positional tables. The importer records each occurrence by tenant, installation, table, immutable snapshot and ordinal. Input values remain in the local private snapshot supplied by the caller. The outcomes contain no source values, keys, fingerprints or target IDs. Width mismatches and invalid positional shapes receive `unknown_shape` with the same provenance. The importer leaves regeneration to the target runtime.

`ImportChannelSettings::execute` takes the installation, immutable snapshot and readers for the scoped streams under an active tenant. Each reader opens the private stream after the committed offset. An absent stream is supplied as an empty reader. The result gives committed counts per table. Core Import commits outcomes with checkpoints and supports rollback of this package's progress by source table.

Decision D-be6a4ea9cf1430e0 applies through the Settings Tenant identity import. Settings Tenant owns approved shops, warehouses and accounting locations and quarantines missing, ambiguous or foreign assignments. The settings evidence establishes no join to those identities. Channel settings intake leaves apparent references in the positional source snapshot and creates no identity or association from them.

## Target configuration

Internal callers configure the generic enablement flag by a catalog origin resolved in the active tenant. Two origins of the same catalog channel use the same setting. Configuration writes require the actor to have the `channels.settings.write` grant in the active tenant.

Each provider adapter owns target access provisioning and secret storage in the active tenant. The adapter handoff uses an opaque target account ID and an opaque access reference ID, both ULIDs. The settings module records one current reference per configured channel, adapter and adapter account. Rotation supplies the expected current reference so a delayed replay cannot restore older access. Generic settings reads expose only the enablement flag. The historical import creates no configuration, access records, adapter receipts or runtime jobs.

Adapter providers tag their `ChannelAccessOwnership` implementation with `ChannelAccessOwnership::class` in the application container. The settings write resolves a unique verifier by adapter ID and asks it to confirm ownership of the exact tenant, account and reference against its own provisioning records. The verifier uses local adapter state and returns a boolean. Unregistered adapters and ambiguous registrations fail closed. The handoff object carries identifiers for lookup.
