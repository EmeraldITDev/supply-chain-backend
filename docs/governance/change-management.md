# Change Management and Impact Assessment

**Classification:** Owner approved policy.

## Principles

Protect existing functionality rather than existing implementation. Approved requirements may replace older documentation. Unconfirmed business rules must be raised with the platform owner.

## Change categories

| Category | Examples | Minimum assessment and evidence |
|---|---|---|
| Low | Copy, styling, isolated presentation | Identify affected screen; run focused build or UI checks |
| Moderate | Page behavior, isolated feature, non-shared service | Identify routes/components; add focused regression tests and review API effects |
| High | Shared models/services, API contracts, permissions | Dependency and data-flow assessment; tests; reviewer approval |
| Critical | Financial workflows, approvals, destructive operations, security, high-risk migrations | Owner approval; data/impact assessment; backup; recovery plan; compatibility tests; controlled execution and verification |

## Migration governance

Validated backward-compatible migrations may run automatically. Destructive, locking, data-transforming or unknown-risk migrations require explicit owner approval, verified backup, dependency and data-impact assessment, recovery/rollback planning, controlled execution and post-migration verification. Unknown risk is not safe by default.
