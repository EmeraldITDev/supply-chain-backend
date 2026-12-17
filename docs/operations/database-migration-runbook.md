# Backend Database Migration Runbook

**Classification:** Operational procedure; production credentials and phpMyAdmin access are not documented.

## Before approval

- Review the migration `up()` and `down()` methods, indexes, foreign keys, data transformations and MySQL compatibility.
- Check whether the migration is additive, reversible, data-changing, locking or destructive.
- Run migration syntax validation and isolated CI migrations.
- Take and verify a production MySQL backup through the approved cPanel/phpMyAdmin process.
- Record the target commit, current migration batch and rollback/forward-correction plan.

The current backend deploy endpoint automatically runs `migrate --force` after extraction. High-risk or destructive migrations require an owner-approved deployment plan; do not rely on application rollback to reverse schema changes.

## Read-only phpMyAdmin checks

Select `chjsqrmy_scm` and run only reviewed queries such as:

```sql
SELECT migration, batch FROM migrations ORDER BY id DESC;
SHOW CREATE TABLE `target_table`;
SHOW INDEX FROM `target_table`;
```

Compare the live definition with the migration and record differences before deployment. Never manually insert into `migrations` to bypass a failure.

## Exceptional Cron-based Artisan execution

There is no terminal access. If an approved one-off Artisan command is required, create a cPanel Cron Job with the shortest practical interval and a command similar to:

```text
/usr/local/bin/ea-php82 /home/chjsqrmy/public_html/scm-api.emeraldcfze.com/artisan migrate --force >> /home/chjsqrmy/scm-migrate-YYYYMMDD-HHMM.log 2>&1
```

Use the exact production path and PHP binary confirmed by the owner. Run once, inspect the output file and migration history in phpMyAdmin, then remove the Cron Job immediately. Do not use this procedure for unreviewed migrations, application writes or retries after an ambiguous partial failure.

## Failure and recovery

If a migration fails, preserve the output and deployment commit. Determine whether the failure occurred before, during or after a DDL statement. Verify the actual schema and migration table; do not blindly retry. Use a guarded corrective migration when appropriate, or restore from backup only under the database owner’s recovery plan. Application rollback alone cannot undo a committed DDL change.
