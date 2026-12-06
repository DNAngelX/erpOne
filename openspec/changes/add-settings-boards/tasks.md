## 1. Internal application contract

- [x] 1.1 Register the internal Boards module and persist tenant-scoped boards, columns, visibility and tasks.
- [x] 1.2 Implement authorized reads and writes, atomic task moves, audit and target validation through published contracts.
- [x] 1.3 Register both action permissions through an Identity-owned migration.

## 2. Verification

- [x] 2.1 Add synthetic application scenarios for a linked move, visibility and role checks, invalid destinations and tenant isolation.
- [ ] 2.2 Run Boards, module architecture and the existing Settings Tenant assignment regressions, Pint and strict OpenSpec validation in the isolated release gate.
