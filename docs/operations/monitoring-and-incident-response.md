# Monitoring and Incident Response

**Classification:** Repository-verified logging and health behavior are documented; cPanel alerting, queue workers and retention schedules require owner confirmation.

## Signals

Monitor GitHub Actions deployment results, `/up`, Laravel application logs, failed jobs, scheduled-task output, mail failures, integration responses, migration output and document-cleanup failures. Log correlation identifiers, record references and outcomes without credentials or unnecessary personal data.

The application uses Laravel logs and notification/integration-specific logging. Confirm where cPanel exposes `storage/logs`, queue worker output, cron output and web-server errors. These locations are **Pending confirmation** because no cPanel terminal access is available.

## Incident procedure

1. Classify impact: availability, data integrity, authorization, document loss, financial integration or security.
2. Stop the relevant deployment, job or integration pilot; do not disable safeguards to restore throughput.
3. Capture commit, workflow run, timestamps, request identifiers and sanitized errors.
4. Check migration history and schema before retrying any deployment.
5. For Finance AP or QuickBooks, pause outbound writes and coordinate with the owning finance team.
6. Recover using the backup/runbook path, then verify health and affected workflows.
7. Record root cause, prevention, owner decision and residual risk in the regression register.

## Routine operations

Confirm scheduled reminders, queue processing and failed-job handling through the approved cPanel mechanism. If queue workers are not continuously configured, do not assume notifications or reminders are being processed. Establish an owner-approved monitoring schedule, alert thresholds and retention policy before calling the service fully monitored.
