# Backend Deployment Runbook

**Classification:** Implementation verified for the repository workflow; cPanel filesystem permissions and operator access remain pending confirmation.

## Release path

`.github/workflows/deploy.yml` deploys on every push to `main` and supports `workflow_dispatch`. It installs PHP 8.3 production dependencies, creates `release.zip`, uploads it over FTPS, calls `public/deploy.php?step=extract`, calls `?step=migrate`, and checks `/up`. The workflow uses a non-canceling deployment concurrency group.

The server-side script requires a POST and the `X-Deploy-Token` header. Extract protects `.env`, `storage/`, `.deploy/` and public storage. The migrate step clears configuration, event and route caches, clears views, then runs `php artisan migrate --force`. This automatic migration behavior is implementation verified and is a release risk for high-risk schema changes; use the migration runbook and owner approval before merging such changes.

## cPanel boundaries

- Backend production domain: `scm-api.emeraldcfze.com`.
- Known backend path from the operating environment: `/home/chjsqrmy/public_html/scm-api.emeraldcfze.com`.
- Runtime requirement: PHP 8.2 production CLI is expected; the deployment build currently uses PHP 8.3. Confirm runtime compatibility before release.
- FTPS credentials and deployment token remain GitHub/cPanel secrets; never place them in documentation.
- cPanel terminal/SSH is unavailable. Deployment is performed by GitHub Actions; phpMyAdmin and cPanel Cron are the operator tools for database verification and exceptional Artisan execution.
- Exact ownership, permissions and PHP handler configuration are **Pending confirmation**.

## Release procedure

1. Classify the change and review shared dependencies, migrations and integrations.
2. Run focused CI and required build/static checks; confirm the target commit and review approval.
3. For migrations, complete the backup, compatibility and approval steps in `database-migration-runbook.md`.
4. Merge/push only the approved release to `main`; monitor the single deployment workflow.
5. Verify extract, migration, health-check and application logs in the workflow run.
6. Run authenticated smoke checks without changing procurement or financial records.
7. Record the commit, migration status, health result and rollback decision.

## Rollback

Application rollback means redeploying a previously known-good commit through the same workflow. It does not reverse an executed migration or restore deleted/changed data. For schema or data changes, stop the application change, preserve logs, use the approved forward correction or restore procedure, and involve the database owner. Do not manually mark migrations as run.

## Proposed path filter — approval required

Do not apply this snippet yet. It preserves deployment for application, configuration, dependency, migration and deployment-script changes while preventing documentation-only pushes from deploying:

```yaml
on:
  push:
    branches: [main]
    paths:
      - 'app/**'
      - 'bootstrap/**'
      - 'config/**'
      - 'database/**'
      - 'lang/**'
      - 'public/**'
      - 'resources/**'
      - 'routes/**'
      - 'composer.json'
      - 'composer.lock'
      - 'public/deploy.php'
      - '.github/scripts/**'
      - '.github/workflows/deploy.yml'
  workflow_dispatch:
```

Keep dedicated regression workflows independently triggerable. Confirm whether `.env.example`, `storage` permissions or other release assets need to be added before enabling the filter.
