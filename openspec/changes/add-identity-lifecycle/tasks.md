## 1. Role withdrawal

- [x] 1.1 Allow a membership without a role while preserving tenant constraints and existing grants.
- [x] 1.2 Implement authorized, tenant-scoped withdrawal with atomic audit and retry handling.

## 2. Verification

- [x] 2.1 Cover the withdrawal rule, stale assignments and authorization with synthetic tests.
- [x] 2.2 Cover both lifecycle scenarios through the existing API and its OpenAPI responses.
- [x] 2.3 Run available standalone checks. PHP syntax and contract structure passed. SQLite persistence doubles exercised the Identity actions, tenant isolation, retry handling and audit rollback. A standalone MariaDB InnoDB check exercised both column changes with an existing composite foreign key.
- [ ] 2.4 Run dependency-backed Laravel, MariaDB, OpenAPI and OpenSpec checks in the isolated release gate.
