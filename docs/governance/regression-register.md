# Regression Register

## REG-001 — PO deletion HTTP 500

- **Incident:** PO deletion returned HTTP 500 for an authorized user.
- **Component:** `MRFWorkflowController::deletePO()`.
- **Root cause:** Undefined `$userRole` after an authorization change.
- **Correction commit:** `a288bd8`.
- **Production incident status:** Resolved and accepted by the platform owner.
- **Regression test:** `tests/Feature/PoDeletionRegressionTest.php`.
- **Preventive safeguard status:** Validated in isolated GitHub Actions on commit `8f40824`.
- **Rollback-on-failure coverage:** Passed in the focused suite, including MRF rollback, procurement-record preservation, post-commit cleanup, shared-document retention and cleanup-failure handling.
- **CI evidence:** Workflow run [`49933123399`](https://github.com/EmeraldITDev/supply-chain-backend/actions/runs/49933123399) completed successfully: 8 tests passed, 37 assertions, 0 failures, errors, skipped, warnings or risky tests.
- **Fixture correction:** Commit `8f40824` supplies valid selected-vendor relationships and required quotation totals without changing production application behavior.
- **Static-analysis enforcement:** Outstanding.

### Phase 3B document-integrity safeguard

- **Finding:** `MRFWorkflowController::deletePO()` previously removed legacy unsigned/signed PO files before the MRF database transaction.
- **Correction:** Storage cleanup now runs only after a successful commit, skips paths referenced by `procurement_documents` or another MRF, is idempotent for missing files, and logs cleanup failures for recovery.
- **Regression coverage:** `PoDeletionRegressionTest.php` covers rollback preservation, successful cleanup, retained registered documents and post-commit storage failure.
- **CI status:** Focused workflow passed in PHP-enabled GitHub Actions; local PHP remains unavailable.
- **Deployment status:** Production deployment status was not established by this review and must be verified from deployment history before release.
- **Test status:** CI execution is successful on `8f40824`; application log warnings emitted during the tests are expected diagnostic logs, not PHPUnit warnings. Local execution was unavailable because PHP is not installed.
- **Outstanding concurrency risk:** The post-commit storage reference check and deletion are not protected against a concurrent new reference between the check and physical delete. This remains unresolved, requires separate assessment and explicit risk acceptance, and is not claimed as fixed by the passing suite.
- **Retention ambiguity:** No separate retention-period policy or cleanup queue was found. Existing registry records are preserved; legacy unregistered files remain subject to the existing PO deletion behavior after commit.

### Phase 3B quality baseline

- **PHPStan/Larastan:** Not installed because PHP and Composer are unavailable in this workspace. No dependency versions or Composer changes were introduced.
- **Frontend:** Existing baseline remains 698 ESLint errors and 94 warnings. After reinstalling from the existing lockfile, the production build passed; this does not resolve the recorded lint baseline or the two isolated TypeScript issues: missing `vitest` module coverage in `src/utils/poHelpers.title.test.ts` and the role-parity fixture omitting required `User.role`.

Production resolution is distinct from completion of preventive safeguards.

## REG-002 — Supporting document uploads rejected with HTTP 406

**Resolved on 31 December 2026.** The platform owner confirmed successful PFI, waybill and invoice uploads in SCM and successful document uploads in Finance AP and the BD Portal. The confirmed failures were on SCM. The other portals were checked because they share the hosting account.

### Incident and cause

- On 30 December, a PFI attachment at PO Generated displayed “Unknown error”. A waybill upload also failed. The browser later showed HTTP 406 on `POST /api/mrfs/{id}/procurement-documents`. The response contained a success flag and an empty document list. That response did not confirm storage.
- On 31 December, Apache logged a missing `/etc/cxs/cxscgi.sh` immediately before ModSecurity rule `1010101` denied the upload. The scanner worked on the host as the account owner. Inside the API's Apache jail, the wrapper was missing and `/usr/sbin/cxs` pointed to an unavailable `/etc/cxs/cxs.pl`. The required cPanel Perl interpreter worked.
- The likely trigger was the 25 December installation of [ModSecurity 2.9.17](https://github.com/owasp-modsecurity/ModSecurity/releases/tag/v2.9.17). Its `@inspectFile` change makes a missing verdict trigger the configured deny rule. The evidence does not establish when the files became inaccessible or whether earlier uploads were scanned.

### Resolution and evidence

The operator backed up the configuration, tested eight selected CXS files in an isolated mount environment, registered those files through cPanel and refreshed the account jail. The scanner returned `1` and exited with code `0` for a harmless file both in isolation and in the actual jail. The owner then confirmed live uploads. Apache isolation and ModSecurity remained enabled. The server repair required no database migration or further application change.

Earlier application safeguards covered single-file PFI multipart fields, HTTP error feedback, collision-resistant storage, transactional version replacement and best-effort cleanup. Retain `PfiUploadRegressionTest.php` and client checks for those behaviors. Invoice and delivery gates remain unchanged. Application tests alone cannot exercise the production Apache jail.

**Follow-up for the hosting administrator.** Use the [upload recovery procedure](../operations/monitoring-and-incident-response.md#reg-002-upload-recovery) after infrastructure changes. Persistence after a restart or upgrade, detection and quarantine behavior, and automated alerting remain unverified. No automated health check was installed as part of this repair.
