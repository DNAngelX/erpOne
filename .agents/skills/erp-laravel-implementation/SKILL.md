---
name: erp-laravel-implementation
description: >-
  Implement an approved ERP backend module in Laravel while preserving domain boundaries, tenant isolation, and the native OpenAPI contract.
metadata:
  version: "1.0.0"
---

# Implement the approved backend change

Read the OpenSpec change, module mapping and API artifacts, `AGENTS.md`, and neighboring implementations. Use the installed OpenSpec apply skill for checked tasks. Confirm dependencies and phase gates in the orchestrator.

Follow the repository module registration and architecture rules. Keep domain logic independent of Laravel, use published contracts across modules, and resolve tenant-scoped IDs only after tenant and role authorization. Keep data changes, audit, and outbox events transactional and external effects repeatable. Preserve stable idempotency keys and referential consistency in import or retry paths.

Update `openapi/v1.json` and contract tests with native `/api/v1` changes. Use existing conventions for errors, filtering, pagination, and sort stability. Run the relevant tests and repository tooling using synthetic factories and isolated services. Keep the original backup and production data outside application tooling and build contexts.

Record the changed OpenSpec tasks, check results, and remaining gaps. Hand off the implementation and test evidence for independent review.
