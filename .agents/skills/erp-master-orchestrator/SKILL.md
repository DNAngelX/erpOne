---
name: erp-master-orchestrator
description: >-
  Coordinate a scoped ERP module through the repository orchestrator, reconcile phase evidence and gates, or report its workflow status.
metadata:
  version: "1.1.0"
---

# Coordinate an ERP module

Read `orchestrator/README.md`, the project `AGENTS.md`, and the selected module's current workflow state. Use `python3 -m orchestrator --help` to discover commands from the repository root. Read the local dashboard as a status view. Use the CLI to record evidence and decisions.

1. Establish scope, dependencies and the applicable OpenSpec change. Reuse recorded evidence while the scoped source facts, contracts and decisions match. Send review findings to implementation with the candidate SHA and the specific regression to fix.
2. Delegate ready, independent packages to separate Orchestrator worker sessions. For an authorized pilot, explicitly name the packages with `control pilot` and `task_ids`. Assign each worker its inputs, expected artifact and edit boundaries. Confirm overlapping code ownership before parallel implementation. Integration remains serialized on the current Git basis.
3. Group small native CRUD slices only when they use the same owner, storage and authorization rules and each slice still has its own acceptance cases. Give the group one implementation session and a separate reviewer. Use the specialist skills for source research, migration, provider compatibility or frontend work when those boundaries apply.
4. Require the candidate and integration tests and an independent reviewer. Retry a failed review call on its tested candidate. Reimplement only when the reviewer supplies a reproducible defect. Route retries by phase failure, record their cause and continue independent work while a material decision is pending.

Production sources are read-only and credentials, raw dumps, captures containing personal data, and unsanitized responses stay outside the repository. Implement authorized provider adapters within their planned scope. The proprietary plugin system and its compatibility APIs are excluded. Frontend handoff uses the verified API contract and independent review and integration outcomes required by the workflow.
