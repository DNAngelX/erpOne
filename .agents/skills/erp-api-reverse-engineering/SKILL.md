---
name: erp-api-reverse-engineering
description: >-
  Recover an ERP module’s PlentyONE API contract from public OpenAPI, authorized read-only observations, and sanitized existing evidence.
metadata:
  version: "1.0.0"
---

# Recover the source API contract

Start from the scoped routes, public OpenAPI snapshot, documentation, and sanitized captures. Compare the documented contract with authorized read-only REST observations where feasible.

- Describe methods and route templates, parameter and response shapes, filtering, pagination, sorting, relation expansion, meaningful error states, and role or tenant semantics. Include source version and observation conditions.
- Prefer minimal metadata queries over unbounded reads. Do not execute production write operations, trigger jobs, refresh credentials, exercise controls outside authorized permissions, or download private files merely to inspect a schema.
- For write operations, use documentation and previously approved evidence to derive expected behavior. Record unverified effects as open and carry them into specification and synthetic parity fixtures.
- Separate source compatibility expectations from the native Laravel contract under `/api/v1`. Record intentional deviations and uncertain behavior for review.

Deliver a sanitized operation-to-evidence map. Preserve parameter names and shapes while removing tokens, real IDs, personal values, file contents, and raw production bodies.
