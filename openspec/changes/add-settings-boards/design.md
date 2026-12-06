## Internal contract

Trusted backend callers supply the authenticated actor ID inside a Foundation tenant context. The Boards application service checks Identity's current tenant grants before looking up boards. Reads require `settings.boards.read`. Mutations additionally require `settings.boards.write`. Creation gives the creator board visibility. The creator can change visibility for other tenant members. A board grant by itself conveys no tenant action permission. Existing boards outside the caller's tenant or visibility are indistinguishable from missing boards.

Identity owns registration of both Boards permission names. Its migration preserves explicit grants across rollback. The Boards migration manages its own schema.

Board, column and task identities are local ULIDs. A task belongs to one column of its board. Composite keys enforce tenant and board ownership. Board writes take a board lock before touching children or visibility. Moves update the column on the same task and preserve its link. A move to the current column succeeds without a duplicate audit entry. Board reads return scalar snapshots in stable ID order. Successful changes are audited in their write transaction.

## Linked objects and historical evidence

The initial link type is `accounting_location`, backed by the published Settings Tenant lookup for local IDs. The target must resolve in the active tenant before a link is written. A task may have no link. Link assignment and removal use the same board authorization as other writes.

Under D-be6a4ea9cf1430e0, Settings Tenant requires explicit approved tenant assignments for historical shops, warehouses and accounting locations and quarantines unassigned or ambiguous records. Boards accepts only an existing local target and provides no alternate assignment path. U-BOARDS leaves upstream workflows, reference semantics, source tables and integrations unconfirmed. Settings Misc continues to defer unresolved task mappings. This change adds no historical task projection, reminders or live workflow integration.
