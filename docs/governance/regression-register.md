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

## REG-002 — PFI attachment failure at PO Generated

- Reported on 30 December 2026. The supporting upload displayed "Unknown error". The originating HTTP status and root cause still require a redacted response or server log.
- The client previously discarded non-JSON errors. A replacement also risked overwriting an earlier path and deactivating the prior PFI before insert succeeded.
- Review changes cover single-file PFI multipart fields, safe HTTP feedback, collision-resistant PFI storage, transactional versioning and best-effort cleanup. Invoice and delivery gates are unchanged.
- Evidence required: PfiUploadRegressionTest.php, isolated client checks and confirmation that the affected PO lists the uploaded PFI once. Do not blindly retry an ambiguous response.
