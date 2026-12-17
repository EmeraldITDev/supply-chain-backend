# Backup and Recovery Runbook

**Classification:** Required operational control; backup retention, restore testing and exact cPanel schedule are pending owner confirmation.

## Backup scope

Back up the production MySQL database before migrations and high-risk releases. Preserve application release artifacts, `.env` outside the repository, Laravel `storage/` documents, deployment manifest and relevant logs. Never include credentials in archives or tickets.

Use the approved cPanel/phpMyAdmin export path for the database and verify that the export completes and is readable. Confirm document storage backup coverage separately; an application ZIP does not replace an S3 or filesystem document backup.

## Recovery order

1. Declare the incident and stop further deployments.
2. Record commit, migration output, timestamps and affected records without making speculative writes.
3. Preserve the current database and document state before restoration.
4. Restore the database or documents only with the owner-approved recovery procedure.
5. Deploy a compatible application version; confirm schema compatibility first.
6. Clear application caches through the deployment mechanism, verify `/up`, then run focused smoke checks.
7. Reconcile Finance AP, QuickBooks, notifications and document references before reopening operations.

Database restore can lose changes made after the backup. Application rollback cannot reverse migrations or external integration writes. Do not replay financial packages or payment requests without idempotency and Finance AP approval.

## Verification

Record backup timestamp, scope, checksum or phpMyAdmin completion evidence, restore-test date and owner. A backup is not considered operationally reliable until a restore has been tested in an isolated environment.
