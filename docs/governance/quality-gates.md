# Progressive Quality Gates

**Classification:** Proposed baseline; technical enforcement is phased.

## Immediate gates

These are safe to enforce for changed code:

1. PHP syntax validation with `php -l`.
2. Laravel migration validation and flattened-namespace detection.
3. Focused PHPUnit regressions in isolated SQLite.
4. Frontend production build.

The PO deletion workflow is `.github/workflows/scm-po-deletion-tests.yml`. Existing supplier, provenance and QuickBooks workflows remain separate.

## Advisory until remediation

- PHPStan/Larastan baseline analysis.
- Frontend TypeScript checking (`tsc --noEmit`).
- ESLint.
- Targeted Playwright E2E tests in an isolated non-production environment.
- Cross-repository API compatibility checks.

## Static analysis recommendation

`composer.json` currently includes PHPUnit and Pint but no PHPStan or Larastan. Do not install dependencies in this phase. For a later approved phase, evaluate PHPStan with a Laravel-compatible Larastan release against PHP 8.2/Laravel 11, begin with a recorded baseline, and fail only on newly introduced findings. Undefined variables, invalid method calls, missing classes/imports and incompatible return types must not be hidden by the baseline.

## Frontend baseline

The frontend has ESLint, TypeScript configuration, Vite build and Playwright, but no typecheck script and no Playwright CI workflow. Add those gates only after defining an isolated E2E environment and test-account policy. Never point destructive browser tests at production.

## Release policy

Critical authorization, security, financial and data-integrity failures block release. Historical unrelated findings may remain advisory only when explicitly recorded and not masking a critical failure.
