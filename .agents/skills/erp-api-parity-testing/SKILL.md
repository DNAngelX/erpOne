---
name: erp-api-parity-testing
description: >-
  Test an ERP module's observed source API behavior against its approved Laravel contract using sanitized expectations and synthetic data.
metadata:
  version: "1.0.0"
---

# Verify API parity

Use the approved module spec and operation-to-evidence map to select comparable behavior. For each tested case record the expected source behavior, native target route, and intentional contract differences.

- Run comparable tests against the isolated target with synthetic requests and fixtures. Check envelopes, types, nulls and defaults, filtering, sorted pagination, error outcomes, role checks and tenant boundaries. Normalize environment-only IDs and timestamps without hiding meaningful differences.
- For mutations, check target state and effects using synthetic data. Base source expectations on documentation, existing evidence, or separately authorized read-only source observations. Never mutate the source to build a baseline.
- Report pass, unexplained difference, intentional difference, and unverified cases separately. Include fixture names, check commands and results, with no raw PII, tokens, or production payloads.

Return test evidence to the corresponding workflow gate. An unverified case or unjustified difference stays open.
