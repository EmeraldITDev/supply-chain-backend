# SCM Backend Technical Requirements

**Status:** Repository and governance baseline. Secrets and credential values are intentionally excluded.

## Verified software requirements

| Requirement | Evidence | Status |
|---|---|---|
| PHP | `composer.json` requires `^8.2`; CI targets PHP 8.2 | **Implementation verified** |
| Laravel | `laravel/framework` `^11.9` | **Implementation verified** |
| Database | Laravel migrations target MySQL-compatible production; CI targeted workflows use SQLite in-memory | **Implementation verified** |
| Frontend runtime | React 18, TypeScript 5.8, Vite 5, React Router 6, TanStack Query 5 | **Implementation verified:** frontend `package.json` |
| Authentication | Laravel Sanctum 4 and role middleware/helpers | **Implementation verified** |
| Storage | Laravel filesystem plus S3 Flysystem adapter; local/public paths are also handled | **Implementation verified** |
| Queues/jobs | Laravel queue configuration and `ShouldQueue` jobs | **Implementation verified** |
| Testing | PHPUnit 11, Laravel test harness, isolated SQLite workflows | **Implementation verified** |
| Formatting | Laravel Pint is a development dependency | **Implementation verified** |
| Static analysis | No direct PHPStan/Larastan dependency or project config is established by `composer.json` | **Implementation verified; planned** |

## Environment distinctions

| Environment | Runtime/data | Boundary |
|---|---|---|
| Production | cPanel, MySQL, configured external storage/mail/integrations | Never use test credentials or CI commands against it; deployment is triggered from `main` by `.github/workflows/deploy.yml` |
| CI | PHP 8.2, isolated SQLite where workflow specifies it, dry-run/disabled external writes | Test-only; no production deployment from focused regression workflows |
| Local | Developer-provided PHP/Composer/Node and `.env` | Availability varies; secrets must remain outside documentation |

## Operational requirements requiring confirmation

- cPanel cron invocation and Laravel scheduler cadence beyond the repository-defined command schedule.
- Queue worker process, retry policy and failed-job monitoring.
- Actual production filesystem disk, S3 lifecycle/retention policy and backup/restore ownership.
- Actual mail provider, delivery monitoring and bounce handling.
- Finance AP and QuickBooks endpoint health, credentials and production write approval.

## Safe change requirements

1. Run focused isolated tests for the changed module and its shared dependencies.
2. Review migrations against the actual cPanel MySQL schema before production execution.
3. Keep `QUICKBOOKS_WRITES_ENABLED=false` and equivalent Finance AP safeguards during testing.
4. Treat `User`, workflow state, vendor identity, PO/document storage and notification changes as cross-module changes.
5. Do not push documentation or feature branches to `main` without release approval because the deployment workflow runs on `main`.
