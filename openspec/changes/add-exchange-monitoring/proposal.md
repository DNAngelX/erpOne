## Why

Preserve historical exchange monitoring data for local retention while keeping workflow execution separate from historical intake.

## What Changes

- Archive catalog execution status, catalog status logging, channel activity monitoring and API logs from the four scoped source streams.
- Reconcile source occurrences using tenant-bound Core Import and preserve approved positional data with provenance.
- Apply decision D-be6a4ea9cf1430e0 at intake and preserve the Settings Tenant assignment boundary for shops, warehouses and accounting locations.

## Impact

- New internal exchange monitoring archive capability. The package has no verified source operations or public API changes.
- Uses the published Core Import contracts and follows the historical isolation established by Exchange Definitions and Channels Catalog.
