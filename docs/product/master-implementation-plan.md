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

The focused PO deletion regression workflow is now implemented and validated in GitHub Actions on commit `8f40824` with 8 passing tests and 37 assertions. Broader static-analysis, frontend type/lint and isolated E2E gates remain phased work documented in `docs/governance/quality-gates.md`.

Phase 3B adds a narrowly scoped PO document-integrity safeguard: database rollback preserves legacy PO files; post-commit cleanup is best-effort, reference-aware and logged for recovery. The focused workflow validates the listed cases, while the concurrent reference-check race remains an explicit unresolved risk requiring separate assessment and acceptance.

Phase 4 establishes the documentation-only architecture baseline in `docs/architecture/`. It records verified modules, shared dependencies, frontend/API boundaries, runtime requirements, impact areas and unresolved infrastructure questions. It does not change application behavior or deployment configuration.

Phase 5 establishes the documentation-only business-rule baseline in `docs/governance/`: role and permission sources, invariants, canonical and legacy workflow states, notification policies, data lifecycle and a consolidated owner-clarification register. Implementation evidence is explicitly separated from owner approval. No application behavior, integration activation or deployment configuration changed.

Phase 6 establishes the product requirements and master application-flow baseline in `docs/product/product-requirements.md` and `docs/product/master-application-flow.md`. The eleven owner decisions are recorded as product policy, with implementation conflicts, incomplete functionality and unverified runtime behavior retained as explicit findings. Dedicated RFQ committee evaluation, document-cleanup recovery and Projects/Budget enhancement remain future work; no application behavior changed.

Frontend Phase 6 documentation records the complete `src/App.tsx` route inventory, page-content matrix, navigation map and dedicated route-group specifications under `emerald-supply-chain/docs/pages/`. Frontend pages cross-reference backend-owned requirements instead of duplicating authorization or workflow rules.

Phase 7 establishes the database and API contract baseline in `docs/database/` and `docs/api/`, including domain relationships, migration compatibility, read-only production verification queries, integration safeguards and frontend consumer mapping. It does not assert production schema parity, invent payloads, install tooling or modify application behavior.

Phase 8 reconciles the eleven Phase 5 decisions with implementation status, corrects RFQ and Finance AP lifecycle diagrams, records the accepted REG-001 CI evidence and adds frontend design, component-state, responsive-layout and dedicated page specifications. It is documentation-only; it does not change application behavior, API contracts, migrations, dependencies or production configuration.

Phase 9 adds backend and frontend integration, deployment, migration, backup/recovery, monitoring and release-verification runbooks. It records the current cPanel/GitHub Actions behavior, proposes but does not apply deployment path filters for documentation-only changes, and keeps unverified infrastructure settings explicitly pending confirmation. It is documentation-only; no workflows, application code, dependencies or production configuration changed.

Feature work remains unrestricted when approved. Changes must preserve unrelated behavior, identify shared dependencies and include proportionate regression evidence.

## Open requirements

The platform owner must confirm remaining implementation details: role conflict enforcement, designated requester configuration, RFQ committee assignment storage, sourcing-only completion semantics, document retention duration/legal hold execution, cleanup recovery concurrency controls, Finance AP timestamp enforcement, QuickBooks pilot evidence, notification path parity, and Projects/Budget accounting definitions. See `docs/governance/decisions/phase-5-owner-clarifications.md` and the Phase 6 product requirements.
