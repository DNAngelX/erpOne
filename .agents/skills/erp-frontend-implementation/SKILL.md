---
name: erp-frontend-implementation
description: >-
  Implement an approved ERP module UI from the native versioned API contract and observed workflows in the designated frontend project.
metadata:
  version: "1.0.0"
---

# Implement the approved frontend workflow

Read the approved module spec, latest backend and integration results, and `openapi/v1.json`. Locate the designated frontend project and follow its instructions, components, and design system. The backend repository is API-only unless the project scope explicitly provides a frontend target.

Implement user workflows on the native API and its published response, validation, and authorization contracts. Match verified business behavior using the target design. Preserve role-aware actions and distinct loading, empty, error, and success states. Use synthetic fixtures and local development services for browser verification.

Avoid copying proprietary interface artwork or reproducing its exact visual design. Do not embed production screenshots, customer data, or session state. Keep marketplace, provider, and other plugin-specific screens out of core scope. Record verified flows and any contract gaps for the orchestrator.
