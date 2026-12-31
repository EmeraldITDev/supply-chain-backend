# Monitoring and Incident Response

**Classification:** Repository-verified logging and health behavior are documented; cPanel alerting, queue workers and retention schedules require owner confirmation.

## Signals

Monitor GitHub Actions deployment results, `/up`, Laravel application logs, failed jobs, scheduled-task output, mail failures, integration responses, migration output and document-cleanup failures. Log correlation identifiers, record references and outcomes without credentials or unnecessary personal data.

The application uses Laravel and integration logs. During REG-002 the operator accessed Apache errors through WHM Terminal at `/usr/local/apache/logs/error_log` and Laravel logs under `storage/logs`. Queue and cron log locations still require confirmation.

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

## REG-002 upload recovery

Use this procedure for [REG-002](../governance/regression-register.md#reg-002--supporting-document-uploads-rejected-with-http-406) when an upload fails with HTTP 406. The hosting administrator owns the server checks. Procurement or an authorized portal user verifies the attachment.

### Confirm the failure

1. Refresh the document list before retrying. Check the intended record and version to avoid duplicate uploads. Record the POST status, timestamp with time zone and sanitized request ID. A successful GET or a success flag in a 406 response cannot confirm an upload.
2. Correlate the POST with Apache errors. Look for rule `1010101`, a missing scanner verdict and a shell error naming `/etc/cxs/cxscgi.sh`. An empty WHM Hits List did not rule out a block during this incident. If the evidence differs, investigate the reported rule or application error separately.
3. Confirm the API virtual host's `RDocumentChRoot` and account. Check the wrapper, the target of `/usr/sbin/cxs` and the interpreter `/usr/local/cpanel/3rdparty/bin/perl` from inside that jail. A host-only test can pass while uploads fail.

### Restore the verified configuration

Obtain approval for security changes. Preserve the current CXS wrapper, ModSecurity rule file, cPanel configuration and any existing custom file list. Record if the list was absent. Review impact on all current and future jailed accounts.

The 31 December repair used [cPanel custom jailed shell files](https://docs.cpanel.net/knowledge-base/general-systems-administration/how-to-create-custom-jailed-shell-mounts/). The following eight paths were registered in `/var/cpanel/jailshell-additional-files`, one per line. Compare against the installed CXS version before reuse. Preserve other entries and avoid exposing the entire scanner or quarantine directory.

```text
/etc/cxs/cxscgi.sh
/etc/cxs/cxs.pl
/etc/cxs/cxs.defaults
/etc/cxs/ConfigServer/cxsControl.pm
/etc/cxs/ConfigServer/cxsIcons.pm
/etc/cxs/ConfigServer/cxsOptions.pm
/etc/cxs/ConfigServer/cxsServices.pm
/etc/cxs/Module/Installed/Tiny.pm
```

After an approved change, refresh the affected account through cPanel JailShell. The following commands reproduce the account refresh and benign check used on this host. Run from WHM Terminal as the administrator only after confirming the account and jail path. The scanner runs under the account identity.

```bash
su -s /usr/local/cpanel/bin/jailshell -c exit chjsqrmy &&
chroot --userspec="$(id -u chjsqrmy):$(id -g chjsqrmy)" \
  --groups="$(id -g chjsqrmy)" /home/virtfs/chjsqrmy /bin/sh -c '
  f=$(mktemp) || exit 1
  trap "rm -f -- \"$f\"" EXIT
  echo "Harmless SCM upload test" > "$f" || exit 1
  verdict=$(/etc/cxs/cxscgi.sh "$f")
  rc=$?
  printf "Verdict %s, exit code %s\n" "$verdict" "$rc"
  [ "$rc" -eq 0 ] && [ "$verdict" = 1 ]
'
```

### Verify and recover

- Expect verdict `1` and exit code `0`. This checks acceptance of a benign file only. Verify detection and quarantine separately in an approved isolated environment. The repair did not enable `--qlocal`.
- After Apache, ModSecurity, CXS or cPanel changes, jail rebuilds and restarts, repeat the jail check. On authorized test records, confirm a successful upload, refresh, verify one new attachment on the correct record and open it. Cover PFI, waybill and invoice in SCM plus Finance AP and BD Portal uploads. Avoid triggering approvals or payments.
- If the change causes problems, restore the prior file list or remove only the newly added entries, refresh the jail and check effective file access. Follow cPanel guidance for any remaining mounts. Never recursively delete VirtFS contents. Restoring the previous state may restore the upload outage. Keep scanning and isolation enabled, preserve sanitized evidence and escalate to the hosting administrator.
- Proposed monitoring should alert on repeated missing verdicts for rule `1010101` and failed in-jail checks. Record the time, host and result without document contents or credentials.
