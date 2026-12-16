# Regression Register

## REG-001 — PO deletion HTTP 500

- **Incident:** PO deletion returned HTTP 500 for an authorized user.
- **Component:** `MRFWorkflowController::deletePO()`.
- **Root cause:** Undefined `$userRole` after an authorization change.
- **Correction commit:** `a288bd8`.
- **Production status:** Successfully verified by the platform owner.
- **Regression test:** `tests/Feature/PoDeletionRegressionTest.php`.
- **Automated execution:** Outstanding at the time of this record.
- **Rollback-on-failure coverage:** Added in `PoDeletionRegressionTest.php`; execution remains outstanding until PHP-enabled CI runs it.
- **CI enforcement:** Added in `.github/workflows/scm-po-deletion-tests.yml`; successful execution remains outstanding.
- **Static-analysis enforcement:** Outstanding.

### Phase 3B document-integrity safeguard

- **Finding:** `MRFWorkflowController::deletePO()` previously removed legacy unsigned/signed PO files before the MRF database transaction.
- **Correction:** Storage cleanup now runs only after a successful commit, skips paths referenced by `procurement_documents` or another MRF, is idempotent for missing files, and logs cleanup failures for recovery.
- **Regression coverage:** `PoDeletionRegressionTest.php` covers rollback preservation, successful cleanup, retained registered documents and post-commit storage failure.
- **CI status:** Workflow definition is present; execution requires PHP-enabled GitHub Actions.
- **Deployment status:** Production deployment status was not established by this review and must be verified from deployment history before release.
- **Test status:** Tests are written; local execution was unavailable because PHP is not installed, and GitHub Actions could not be queried because `api.github.com` was unreachable.
- **Retention ambiguity:** No separate retention-period policy or cleanup queue was found. Existing registry records are preserved; legacy unregistered files remain subject to the existing PO deletion behavior after commit.

### Phase 3B quality baseline

- **PHPStan/Larastan:** Not installed because PHP and Composer are unavailable in this workspace. No dependency versions or Composer changes were introduced.
- **Frontend:** Existing baseline remains 698 ESLint errors and 94 warnings. A previous build passed, but the latest local rerun was blocked by the installed SWC native-binding error. TypeScript has two isolated issues: the Vitest import in `src/utils/poHelpers.title.test.ts` has no installed Vitest dependency, and the role-parity fixture omits required `User.role`.

Production resolution is distinct from completion of preventive safeguards.
