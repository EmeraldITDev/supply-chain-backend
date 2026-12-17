# SCM Backend Documentation

## Ownership

The backend is the source of truth for product requirements, master flows, business rules, workflow states, roles and permissions, notifications, database lifecycle, API and integration contracts, platform governance and backend operations.

Frontend page flows, visual specifications and component behavior belong to the frontend repository. Cross-repository behavior must be linked rather than duplicated.

## Navigation

- `product/master-implementation-plan.md` — current implementation inventory and roadmap.
- `product/product-requirements.md` — stable product requirements, acceptance criteria and implementation status.
- `product/master-application-flow.md` — end-to-end application and exception flows.
- `architecture/system-architecture.md` — verified runtime architecture and infrastructure boundaries.
- `architecture/module-dependency-map.md` — module matrix, shared dependencies and impact map.
- `architecture/technical-requirements.md` — backend runtime, environment and operational requirements.
- `governance/` — change management, ownership, regression and decision records.
- `governance/regression-acceptance.md` and `governance/quality-gates.md` — testing and progressive release gates.
- `governance/regression-register.md` — confirmed regressions, safeguards and outstanding validation.
- `governance/roles-permissions.md` — verified role sources, action gates and authorization conflicts.
- `governance/business-rules-invariants.md` — implementation-backed rules and invariant register.
- `governance/workflow-states.md` — canonical states, legacy mappings and independent workflow paths.
- `governance/notifications.md` — notification inventory, approved policies and delivery gaps.
- `architecture/data-lifecycle.md` — entity lifecycle, transaction boundaries, retention and integration ownership.
- `database/schema.md` — repository-derived table families, migration compatibility and read-only production checks.
- `database/data-dictionary.md` — high-impact fields, identifiers, statuses, money and external references.
- `database/relationships.md` — domain relationship diagrams and database/application ownership boundaries.
- `api/README.md` — route-group API contract catalogue and coverage limits.
- `api/integration-contracts.md` — Finance AP, QuickBooks, storage and email contract boundaries.
- `api/openapi/README.md` — machine-readable OpenAPI scope and logistics specification anchor.
- `governance/decisions/phase-5-owner-clarifications.md` — unresolved owner decisions, approved decision reconciliation and implementation/verification status.
- `operations/environment-matrix.md` — verified environments and deployment boundaries.
- `operations/deployment-runbook.md` — GitHub Actions and cPanel backend release procedure.
- `operations/database-migration-runbook.md` — migration review, phpMyAdmin checks and controlled Cron procedure.
- `operations/backup-and-recovery.md` — database, document and application recovery controls.
- `operations/integration-runbook.md` — Finance AP and QuickBooks release safeguards.
- `operations/monitoring-and-incident-response.md` — health, logging, queue and incident response procedure.
- `openapi/logistics-v1.yaml` — retained logistics API contract.

## Status conventions

Use **Implementation verified**, **Owner approved**, **Pending confirmation**, **Planned**, **Deprecated** and **Conflict identified** where applicable. Code evidence alone does not establish business approval.
