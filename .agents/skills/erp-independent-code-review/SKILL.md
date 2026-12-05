---
name: erp-independent-code-review
description: >-
  Independently review an ERP module implementation against its approved specification, published API contract, and recorded tests.
metadata:
  version: "1.1.0"
---

# Review code independently

Review the change in a session independent of its implementation author. Use the saved package evidence, the OpenSpec change, the complete diff at the supplied SHAs and the candidate gate results. Check the behavior claimed by changed tests and cite any scenarios you ran.

Prioritize functional regressions, tenant or permission gaps, unsafe cross-module access, migration or re-import hazards, and external effects that can be repeated after partial failure. Check audit, outbox atomicity, response contracts, and the treatment of unknown or excluded data. Inspect fixtures and failure tests for evidence that they would catch the reported problem.

Report actionable findings with severity, code location, a synthetic reproduction, expected behavior and observable actual behavior. In the worker result, use `decision_details.reason` for the reproduction and `decision_details.next_step` for the corrective condition. Return fixes to implementation and verify the revised diff, applicable prior findings and affected invariants. Label native behavior, evidenced original behavior and separately tested provider parity in the evidence. Keep review evidence sanitized and avoid production writes or exposure of private artifacts.

On candidate reviews, use the structured `verification` list only for eligible feature IDs and changed passing tests in `verification_scope`. Each proof names the feature ID, test path and concrete contract evidence. Return an empty list when the test run supports approval of the patch but lacks evidence for a feature status increase.
