---
name: erp-database-mapping
description: >-
  Map PlentyONE backup table positions and relationships into an ERP module and specify safe, repeatable import behavior.
metadata:
  version: "1.0.0"
---

# Map source data and import rules

Use the approved aggregate analysis and inventory as inputs. Where a new scan is needed, use an authorized, private, read-only workspace. Keep raw backup data outside the repository, container build contexts, Laravel Boost, application services, and reports.

- Account for every scoped source table. Record observed row counts and arities, prospective keys, join coverage, duplicates, sentinel values, and gaps. Sparse numeric overlap is weak evidence. Test expected key type, provenance, cardinality, ownership, composite matches, and REST confirmation where available.
- Distinguish meanings verified from independent evidence, inferences, and unknowns. A positional dump provides weaker guarantees than physical DDL. Keep polymorphic targets and historical partitions explicit.
- Describe the target schema and import sequence, transformation and stable source-key rules, deterministic re-import, duplicate handling, and unresolved-reference handling. Give each table an import decision, including staging or exclusion as appropriate. Rebuild derived indices from authoritative data and keep authentication material outside target import.

Deliver a sanitized mapping with falsifiable checks and open questions for the module specification. Use synthetic fixtures for implementation and verification.
