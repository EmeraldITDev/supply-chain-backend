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

Feature work remains unrestricted when approved. Changes must preserve unrelated behavior, identify shared dependencies and include proportionate regression evidence.

## Open requirements

The platform owner must confirm the authoritative role matrix, workflow-state contract, Finance AP activation policy, migration approval threshold and required release evidence before those become normative specifications.
