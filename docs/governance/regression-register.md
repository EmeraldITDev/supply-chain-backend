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

Production resolution is distinct from completion of preventive safeguards.
