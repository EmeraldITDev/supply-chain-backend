# Progressive Quality Gates

**Classification:** Proposed baseline; technical enforcement is phased.

## Immediate gates

These are safe to enforce for changed code:

1. PHP syntax validation with `php -l`.
2. Laravel migration validation and flattened-namespace detection.
3. Focused PHPUnit regressions in isolated SQLite.
4. Frontend production build.

The PO deletion workflow is `.github/workflows/scm-po-deletion-tests.yml`. Existing supplier, provenance and QuickBooks workflows remain separate. The workflow is present on a non-production review branch; execution was not verified in this checkpoint because GitHub API access was unavailable.

The PO deletion workflow includes document-integrity scenarios and runs only against an isolated SQLite in-memory database with QuickBooks writes disabled. It does not deploy or contact production services.

## Advisory until remediation

- PHPStan/Larastan baseline analysis. PHP and Composer were unavailable during this review, so the advisory configuration remains a future action and no dependency was added.
- Frontend TypeScript checking (`tsc --noEmit`).
- ESLint.
- Targeted Playwright E2E tests in an isolated non-production environment.
- Cross-repository API compatibility checks.

## Static analysis recommendation

`composer.json` currently includes PHPUnit and Pint but no PHPStan or Larastan. Do not install dependencies in this phase. For a later approved phase, evaluate PHPStan with a Laravel-compatible Larastan release against PHP 8.2/Laravel 11, begin with a recorded baseline, and fail only on newly introduced findings. Undefined variables, invalid method calls, missing classes/imports and incompatible return types must not be hidden by the baseline.

## Frontend baseline

The frontend has ESLint, TypeScript configuration, Vite build and Playwright, but no typecheck script and no Playwright CI workflow. Add those gates only after defining an isolated E2E environment and test-account policy. Never point destructive browser tests at production.

Current frontend findings are recorded rather than mass-fixed: ESLint reports 698 errors and 94 warnings; `tsc --noEmit -p tsconfig.app.json` reports a missing `vitest` module in `poHelpers.title.test.ts` and a missing `role` property in the `warehouseAccess` parity-test fixture. The narrow future correction is to establish an explicit Vitest dev dependency/test config and add the canonical `role` field to that fixture (or exclude test files from the application compiler once a test compiler is established).

## Release policy

Critical authorization, security, financial and data-integrity failures block release. Historical unrelated findings may remain advisory only when explicitly recorded and not masking a critical failure.
