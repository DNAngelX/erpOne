---
name: erp-module-specification
description: >-
  Write or refine the OpenSpec change for an ERP module from scoped research, source-data mapping, and API findings.
metadata:
  version: "1.1.0"
---

# Specify an ERP module

Read the module's reviewed research, mapping and API artifacts, `openspec/config.yaml`, and the existing OpenSpec capability specs. Use the matching installed OpenSpec skill for proposing or updating a change.

Set scope, success conditions, dependencies, published module contracts, source-to-target mapping, import order, and explicit exclusions. Write observable requirements and scenarios for tenant isolation, permissions, failure cases, retries, and compatibility. Each important parity decision needs a source or a recorded owner decision. Mark unresolved behavior and design assumptions clearly.

Reconcile planned native operations with the OpenAPI contract and package scenarios before review. Record any authorized deferral and its decision or plan reference. For stateful imports, specify initial import, restart, exact replay, a changed follow-up snapshot and rollback followed by reapplication of the same snapshot. State which owner manages dependent references and import progress on rollback.

Use synthetic examples. Never embed raw source rows, access tokens, personal details, production screenshots, or recovered authentication material. Keep provider implementations and excluded legacy features outside the module unless the user changes scope.

Deliver the change artifacts and run the lockfile-pinned `npm run spec -- validate <change-id> --type change --strict --no-interactive`. Record the validation result in the orchestrator and resolve material blockers before implementation.
