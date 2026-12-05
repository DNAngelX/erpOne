## Context

The identity.roles package profiles 468 rows. Its positional evidence establishes widths of 9, 2, 4 and 5 for roles, links, permissions and permission relations. Canonical keys, link direction and conflict precedence remain unknown. U-TABLE-0522, U-TABLE-0524 and U-TABLE-0525 identify unverified positions. The five documentation entries supply no verified upstream role-list behavior.

## Decisions

- Use the provisioned roles, memberships and role_permissions owned by Identity. Resolve the current role in the membership's own tenant. Preserve membership-only checks for token issuance after role withdrawal. Treat zero or multiple effective candidates for an action as denial.
- The native operation returns role ULID and name, with the paging bounds and sorting convention of the tenant store catalog. Register identity.roles.read for explicit provisioning. No mutation operation is assigned.
- The importer takes an authorized intake tenant, source installation, immutable snapshot and four offset readers. Core Import identifies each staged occurrence by its checkpoint and one-based row position. Record pending_authorization_review for each recognized width and unknown_shape for malformed input. Keep the original values in the private snapshot. No canonical source key or target ID is supported by this evidence.
- D-be6a4ea9cf1430e0 applies to shops, warehouses and accounting locations in settings.tenant. Role staging does not map a row to any of these entities, even when values coincide. The intake tenant labels the review ledger. Neither an approved location nor a historical identity accepted by identity.users is a provisioned membership.
- Rollback clears only the four role staging streams and preserves provisioned roles and explicit grants.

## Sources

The reviewed identity.roles package, identity.users and settings.tenant prerequisite contracts, the identity-lifecycle withdrawal delta and the erp-foundation access and response contracts.
