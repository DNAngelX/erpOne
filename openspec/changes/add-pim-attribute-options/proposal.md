## Why

PIM needs stable attribute value identities even when users see identical localized labels. Variant creation also needs a way to detect repeated selections within a variant family.

## What Changes

- Add tenant-scoped application operations for attribute values and variant combination keys.
- Reconcile option-related historical streams through Core Import using verified mappings and retained dispositions.
- Reuse the attribute-definition translation import and the approved source-to-tenant assignment contract.

## Capabilities

- `pim-attribute-options` covers value identity, position, translations, combination uniqueness and historical intake.

## Impact

Depends on `pim.attributes` and Core Import. The package uses an internal application contract. The reviewed native definition list covers definitions and their translated names. Upstream REST, variant lifecycle and marketplace integration are outside this package.
