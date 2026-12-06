## 1. Historical calendar intake

- [x] 1.1 Add a tenant-bound entry point with all six dispositions and Core Import accounting.
- [x] 1.2 Preserve default-deny staging, archive-only accounting and module rollback.

## 2. Verification

- [x] 2.1 Add synthetic coverage for all dispositions, replay, atomically committed progress, tenant isolation, assignment quarantine and no side effects.
- [ ] 2.2 Run the calendar, architecture, OpenAPI and Settings Tenant regressions in the isolated release gate.
- [ ] 2.3 Run Pint and strict OpenSpec validation in the isolated release gate.
