---
name: erp-integration-testing
description: >-
  Verify an ERP module across the real local Laravel, database, queue, and module boundaries using synthetic data.
metadata:
  version: "1.1.0"
---

# Test ERP module integration

Read the OpenSpec scenarios and review and parity evidence. Use the repository's isolated Compose services and the existing integration, architectural, and HTTP smoke test commands documented by the project. Confirm the application database, queue, and worker are pointed at the test environment.

Exercise end-to-end authorization, tenant separation, published module contracts and relevant failure or retry cases. For importer changes, check rollback and reapplication of the same snapshot and a follow-up snapshot against actual persistence, including owner-scoped checkpoints and unaffected streams. For database concurrency, use the supported database with independent connections. When changes affect asynchronous work, verify a separate worker processes it and the resulting state, audit, and outbox records agree. Reuse existing factories and fakes where they preserve the relevant boundary.

Report exact commands, fixtures, and outcomes, including skipped checks and why. Use synthetic data and fake external systems. Keep production credentials and raw backups outside the application and test services.
