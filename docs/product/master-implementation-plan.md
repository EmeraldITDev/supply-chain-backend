# SCM Master Implementation Plan

**Classification:** Implementation verified for the inventory; planned for future governance work.

## Current platform baseline

The backend provides authentication, MRF/SRF requisitions, RFQs and quotations, vendor onboarding, purchase orders, approvals, notifications, logistics, warehouse, reporting, QuickBooks and Finance AP integrations. Implementation is distributed across `app/Http/Controllers/`, `app/Services/`, `app/Models/`, `routes/` and `database/migrations/`.

## Governance workstream

1. Establish authoritative product, workflow, permission, notification, data and API specifications.
2. Add proportionate change assessment and regression acceptance controls.
3. Enforce backend and frontend quality gates in CI.
4. Maintain cPanel deployment, migration backup and rollback procedures.
5. Record architectural and business decisions without duplicating implementation details.

The focused PO deletion regression workflow is now implemented. Broader static-analysis, frontend type/lint and isolated E2E gates remain phased work documented in `docs/governance/quality-gates.md`.

Phase 3B adds a narrowly scoped PO document-integrity safeguard: database rollback preserves legacy PO files; post-commit cleanup is best-effort, reference-aware and logged for recovery. The focused workflow covers these cases but still requires PHP-enabled CI execution before the safeguard is marked verified.

Phase 4 establishes the documentation-only architecture baseline in `docs/architecture/`. It records verified modules, shared dependencies, frontend/API boundaries, runtime requirements, impact areas and unresolved infrastructure questions. It does not change application behavior or deployment configuration.

Phase 5 establishes the documentation-only business-rule baseline in `docs/governance/`: role and permission sources, invariants, canonical and legacy workflow states, notification policies, data lifecycle and a consolidated owner-clarification register. Implementation evidence is explicitly separated from owner approval. No application behavior, integration activation or deployment configuration changed.

Feature work remains unrestricted when approved. Changes must preserve unrelated behavior, identify shared dependencies and include proportionate regression evidence.

## Open requirements

The platform owner must confirm the authoritative role matrix, workflow-state contract, requester and RFQ authority rules, notification recipient policy, document retention/recovery policy, Finance AP activation policy, QuickBooks write policy, migration approval threshold and required release evidence before those become normative specifications. See `docs/governance/decisions/phase-5-owner-clarifications.md`.
