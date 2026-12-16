# Regression Acceptance Specification

**Classification:** Owner approved baseline policy.

## Required evidence by change risk

- **Low:** Focused build or presentation check.
- **Moderate:** Focused unit/feature regression and affected API/component review.
- **High:** Dependency/data-flow assessment, targeted tests and reviewer approval.
- **Critical:** Owner approval, backup/recovery plan, compatibility testing, controlled execution and post-release verification.

## PO deletion baseline

`tests/Feature/PoDeletionRegressionTest.php` must cover authorized Procurement Manager, Supply Chain Director and admin representations; unauthorized access; no-PO restrictions; MRF reset fields and workflow state; preservation of RFQ, quotation and vendor records; and an injected update failure with unchanged database state.

The focused command is:

```bash
php artisan test tests/Feature/PoDeletionRegressionTest.php --display-warnings --fail-on-warning --fail-on-risky
```

Tests use `RefreshDatabase` and the CI workflow uses SQLite in-memory. They must never use production credentials or a production database.

PO document integrity additionally requires that a failed MRF update leaves legacy files in storage, a committed deletion removes only unregistered legacy files, registered/shared files remain available, and storage cleanup failures are logged without rolling back the committed MRF reset.

The focused CI workflow is:

```bash
php artisan test tests/Feature/PoDeletionRegressionTest.php --display-warnings --fail-on-warning --fail-on-risky --log-junit=storage/test-results/po-deletion.xml
```

## Acceptance rule

Do not claim a regression is prevented until the test has executed successfully in PHP-enabled CI. Production resolution and preventive-test completion are recorded separately.
