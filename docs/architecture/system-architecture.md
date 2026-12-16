# SCM System Architecture

**Status:** Implementation verified where repository evidence is cited; infrastructure details without repository evidence are **Pending confirmation**.

## Runtime shape

```mermaid
flowchart LR
    Browser[React + TypeScript + Vite SPA] -->|HTTPS JSON + Sanctum token| API[Laravel API]
    API --> DB[(MySQL production / SQLite CI)]
    API --> Files[Configured filesystem: S3 or local]
    API --> Mail[Configured Laravel mail transport]
    API --> Queue[Laravel queue connection]
    API --> Finance[Finance AP integration]
    API --> QB[QuickBooks API]
    API --> Jobs[Queued jobs and scheduler]
    API --> Notify[Database and email notifications]
```

## Verified boundaries

| Area | Verified implementation | Status / evidence |
|---|---|---|
| Frontend | React, TypeScript, Vite, React Router, TanStack Query and Radix/shadcn-style UI components | **Implementation verified:** `emerald-supply-chain/package.json`, `src/App.tsx`, `src/routes/lazyPages.ts` |
| Backend | Laravel 11 application with API routes, Eloquent models, services, console commands and Blade/PDF views | **Implementation verified:** `supply-chain-backend/composer.json`, `routes/api.php`, `app/` |
| Production host | cPanel deployment workflow uploads an archive over FTPS and invokes `public/deploy.php` | **Implementation verified:** `.github/workflows/deploy.yml`, `public/deploy.php` |
| Production database | MySQL is documented for cPanel production; CI uses SQLite in-memory | **Implementation verified:** `docs/operations/environment-matrix.md`, CI workflows |
| Authentication | Laravel Sanctum token authentication; vendor portal has separate authentication routes; role middleware and application authorization helpers coexist | **Implementation verified:** `routes/api.php`, `app/Http/Controllers/Api/AuthController.php`, `app/Support/ProcurementOperationalRoles.php` |
| API communication | Frontend uses centralized API/service modules and authenticated HTTP requests | **Implementation verified:** `emerald-supply-chain/src/services/api.ts` and service modules |
| File storage | Laravel filesystem abstraction; `documents_disk` defaults through configuration and supports S3/local behavior | **Implementation verified:** `config/filesystems.php`, `app/Services/ProcurementDocumentService.php` |
| Queues | Laravel queue jobs implement `ShouldQueue`; default connection is configuration-driven | **Implementation verified:** `config/queue.php`, `app/Jobs/` |
| Scheduler | Document-expiry command is scheduled daily at midnight with overlap protection | **Implementation verified:** `app/Console/Kernel.php` |
| Email/notifications | Laravel notifications, application notification services, database notifications and queued notification jobs are present | **Implementation verified:** `app/Notifications/`, `app/Services/NotificationService.php`, `app/Jobs/` |
| Finance AP | Authenticated SCM integration endpoints, package builders, workflow services, provenance/attestation records and webhook routes exist | **Implementation verified:** `routes/api.php`, `config/finance_ap.php`, `app/Services/Finance/`, `app/Services/FinanceAp/` |
| QuickBooks | OAuth/token/configuration, pull/reconciliation, supplier mappings and guarded PO/vendor synchronization exist | **Implementation verified:** `config/services.php`, `app/Services/QuickBooks*`, `app/Http/Controllers/Api/QuickBooksController.php` |
| cPanel cron/worker operation | Required operational commands may be run by host configuration, but the actual cron/queue worker setup is not stored in this repository | **Pending confirmation** |
| Production S3/mail/Finance AP availability | Code contracts exist, but credentials, transport health and external uptime are not repository-verifiable | **Pending confirmation** |

## Request flow

1. The SPA resolves a protected route in `src/App.tsx`.
2. The frontend service layer sends an authenticated request to the Laravel API.
3. Sanctum authentication and role/application authorization run before controller actions.
4. Controllers validate and delegate to domain services.
5. Services update Eloquent models inside explicit transactions where required, write files through Laravel `Storage`, dispatch jobs/notifications, or call external integrations.
6. API responses are normalized by frontend service/types and rendered by pages/components.

## Deployment boundary

`.github/workflows/deploy.yml` deploys pushes to `main`; it is production-triggering. Documentation-only branches must not be pushed to `main` without release approval. No deployment, database operation or dependency installation was performed for Phase 4.

## Architectural improvement opportunities

- Confirm and document the cPanel cron schedule, queue worker strategy and storage/mail ownership.
- Generate a route/module inventory from an approved contract rather than relying on duplicated route aliases.
- Establish a single documented authorization policy boundary between route middleware, role helpers and controller checks.
- Add CI architecture checks only after the owner approves their runtime and deployment cost.
