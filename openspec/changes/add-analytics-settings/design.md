## Source and mapping

The sanitized package evidence for `plenty_statistic_config` cites `structure-manifest.json`, `column-profiles.json` and `residual-settings-reverse-spec.json`. Its 129 profiled rows have four positions with literal kinds integer, text, text and integer. U-TABLE-0441 leaves all four field meanings, the canonical report key and any metric identifier unverified.

One Core Import ledger outcome per recognized occurrence represents disabled staging. The `analytics_config_disabled` reason also flags the metric mapping as unresolved. The importer accepts a positional list with the four profiled PHP literal types. Other inputs receive `unknown_shape`. All values remain in the private snapshot. Identical rows at different ordinals are distinct occurrences.

## Internal application contract

`ImportAnalyticsSettings::execute` takes the installation identity, immutable snapshot identity and a reader that returns the table stream after the committed offset. The caller establishes the trusted tenant context and supplies aggregate source identities sufficient to reopen the same private snapshot. The table is fixed by the importer. The result is the committed position, including malformed occurrences. Core Import persists the tenant, source installation and table hashes, snapshot hash, row ordinal and disposition, advancing the checkpoint atomically with the outcome. Module rollback clears only this table's ledger and checkpoints via the Core Import reset contract.

Decision D-be6a4ea9cf1430e0 delegates shop, warehouse and accounting-location ownership to Settings Tenant. That contract requires explicit approved ownership and quarantines missing or ambiguous assignments. The reviewed analytics evidence establishes no link to those identity streams and the analytics application contract supplies no ownership mapping.

Report activation, metric calculation and live workflow events are outside historical intake scope.
