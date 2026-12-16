# SCM API Contracts

**Authority:** Backend routes/controllers/services and their validation/tests. This catalogue is repository-derived; response details not established by code are marked conditional or unresolved. Frontend consumers are mapped in `emerald-supply-chain/docs/architecture/api-dependencies.md`.

## Contract boundaries

| Area | Route source | Authentication | Contract status |
|---|---|---|---|
| Auth and users | `routes/api.php` `/auth/*`, `/users/*` | Sanctum for session actions; public login/vendor login routes | Implementation verified; role precedence discrepancy remains |
| MRF/SRF/PO | `routes/api.php` `/mrfs/*`, `/srfs/*`, `/pos/*`, `/purchase-orders/*` | Sanctum plus controller/role/state gates | Implementation verified; legacy aliases coexist |
| RFQ/quotations/vendors | `routes/api.php` RFQ, quotation and vendor groups | Sanctum/vendor auth as applicable | Implementation verified; dedicated and legacy contracts differ |
| Logistics/fleet | `routes/api.php` logistics groups | Sanctum and internal role middleware | `docs/openapi/logistics-v1.yaml` is the maintained machine-readable subset |
| Warehouse | `routes/api-warehouse.php` `/warehouse/*` | Sanctum and warehouse role gates | Implementation verified |
| Finance AP | integration routes and authenticated SCM controllers | Integration middleware/authenticated external caller | Integration contract documented separately; external availability unverified |
| QuickBooks | authenticated QuickBooks controllers/routes | Sanctum/role and configuration write guards | Implementation verified with writes guarded |

## Endpoint groups

### Authentication and account

- `POST /api/auth/login`
- `POST /api/auth/vendor/change-password`
- `POST /api/vendors/auth/login`
- `POST /api/vendors/auth/password-reset`, `/forgot-password`, `/request-password-reset`
- Authenticated: `POST /api/auth/logout`, `GET /api/auth/me`, `POST /api/auth/refresh-token`, `POST /api/refresh`, `PUT /api/auth/profile`, `POST /api/auth/change-password`, signature endpoints and session status.
- Vendor-authenticated profile/logout/refresh endpoints are separate from SCM staff auth.

### MRF, SRF and PO

- MRF list/detail/full-details/progress/actions: `GET /api/mrfs`, `/api/mrfs/{id}`, `/full-details`, `/progress-tracker`, `/available-actions`, `/workflow-gates`.
- MRF lifecycle: `POST /api/mrfs`, `PUT /api/mrfs/{id}`, approve/reject/resubmit/delete and stage-specific workflow endpoints.
- RFQ/PO-linked MRF actions: price comparisons, generate/upload/sign/forward/delete/reject PO, payment, delivery confirmation, GRN, procurement documents and payment schedule endpoints.
- PO resources: `GET/POST /api/pos`, `GET/PUT/PATCH /api/pos/{id}`, title, unlock, resign, close/force-close.
- SRF routes begin at `GET/POST /api/srfs` with detail, approval, rejection, revision, document, payment and logistics-specific actions in `routes/api.php`.

### RFQ, quotations and vendors

- Legacy RFQ/quotation routes are grouped in `routes/api.php` and `RFQWorkflowController`/quotation controllers.
- Dedicated multi-line RFQ routes are exposed by RFQ request controllers under `/api/rfq-requests*`, including create, edit, workspace, review, issue, award and vendor/line operations where present.
- Vendor directory, registrations, approvals, exports, profile/document actions and vendor portal routes are in `routes/api.php`; vendor auth is separate.
- QuickBooks supplier reconciliation and controlled import/mapping routes are authenticated and must not be inferred from legacy vendor-pull behavior.

### Logistics and warehouse

- Logistics trips, requests, comments, vendor submissions, journeys, JCCs, fleet, drivers, maintenance, documents, reports and material movement routes are defined in `routes/api.php`.
- Warehouse dashboard, reports/export, locations, items/attachments, inventory, movements, goods receipts and stock counts are defined in `routes/api-warehouse.php`.
- The logistics OpenAPI subset is preserved at `docs/openapi/logistics-v1.yaml`.

## Common contract rules

- IDs may be numeric database IDs, human-facing references or external identifiers; consumers must use the route-specific identifier documented by the controller/service.
- List endpoints may return pagination/filter metadata; do not assume one response shape across modules.
- Validation and authorization errors should be treated separately from not-found and server errors.
- State-changing requests may dispatch jobs, notifications, storage operations or external integration effects; preview/read routes must not write.
- Idempotency, retries and duplicate prevention are endpoint/service-specific and must be checked before automatic replay.

## Coverage limits

The route registry is the complete source for endpoint discovery. A future generated route export should be added only with a verified tooling process. This document intentionally does not invent payload examples or success schemas where controllers/resources do not provide a stable contract.
