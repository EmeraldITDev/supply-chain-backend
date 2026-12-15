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
