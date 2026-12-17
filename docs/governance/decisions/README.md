# Decision Register

## DEC-001 — Production infrastructure

- **Status:** Owner approved.
- **Decision:** SCM frontend and backend production hosting is cPanel. Production database is MySQL managed through phpMyAdmin. Render, Vercel and PostgreSQL are not active SCM production infrastructure.
- **Evidence:** `.github/workflows/deploy.yml` and the frontend `.github/workflows/deploy-cpanel.yml`.
- **Impact:** Deployment documentation must describe cPanel workflows and must not expose credentials. SQLite remains the isolated automated-test database.

## DEC-002 — Risk-based migration governance

- **Status:** Owner approved.
- **Decision:** Validated backward-compatible migrations may run automatically. Destructive, locking, data-transforming or unknown-risk migrations require explicit approval, verified backup, recovery planning, controlled execution and post-migration verification.
- **Implementation status:** Policy documented; technical enforcement is deferred to a later approved phase.

## DEC-003 — Phase 5 specifications are evidence-led

- **Status:** Planned documentation baseline; owner clarification required for listed policy decisions.
- **Decision:** Business rules, roles, workflow states, notifications and data lifecycle are documented separately from implementation evidence. Code and tests do not become owner-approved policy automatically.
- **Evidence:** `roles-permissions.md`, `business-rules-invariants.md`, `workflow-states.md`, `notifications.md`, `../architecture/data-lifecycle.md` and `phase-5-owner-clarifications.md`.
- **Impact:** Future application changes must cite the relevant rule/state and resolve blocking owner questions before changing authorization, approval authority, retention, notification policy or external integration activation.

## DEC-004 — Phase 6 product policies

- **Status:** Owner approved for product direction; implementation discrepancies remain documented rather than silently corrected.
- **Decision:** Apply the eleven Phase 6 policies: authoritative SCM role precedence; PM/SCD operational parity without automatic director-authority transfer; flexible procurement-led RFQ committee; configurable requester eligibility; formal document retention and deletion boundaries; future bounded cleanup recovery; Finance AP provenance boundary; guarded QuickBooks pilot; explicit notification policies; SCM/Finance AP ownership separation; and Projects/Budget as a monitored future enhancement.
- **Evidence:** `../product/product-requirements.md`, `../product/master-application-flow.md` and the Phase 6 owner brief.
- **Impact:** These policies govern future implementation and acceptance. They do not authorize production configuration changes, migrations, integrations, automatic cleanup jobs or mandatory budget enforcement.

## DEC-005 — Phase 7 contract evidence

- **Status:** Documentation baseline; production schema and external runtime contracts require verification.
- **Decision:** Database and API documentation must reconstruct the effective repository contract from migrations, models, routes, controllers, validation and consumers. It must not present repository evidence as production truth or invent payloads, response examples, tables or future enforcement mechanisms.
- **Evidence:** `docs/database/`, `docs/api/`, frontend `docs/architecture/api-dependencies.md`, and the existing logistics OpenAPI specification.
- **Impact:** Schema changes require MySQL/cPanel verification, backup and risk review. API changes require backend contract review plus frontend consumer impact analysis. Future Project/Budget, legal hold and cleanup-recovery structures remain outside the current schema.
