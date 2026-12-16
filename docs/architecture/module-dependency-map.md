# SCM Module Dependency Map

**Status:** Repository-derived baseline. “Implementation verified” means code and tests were found; it does not mean the business process is production-complete.

## Module matrix

| Module | Frontend routes/components | Backend entry points | Core tables/models | Important dependencies / consumers | Existing evidence and limitations |
|---|---|---|---|---|---|
| Auth and users | `/auth`; `AuthContext`, `Auth.tsx`, settings/user management | `AuthController`, `UserManagementController`, Sanctum routes | `users`, tokens, roles/permissions | `User`, `UserRoleNormalizer`, all protected modules | **Verified:** `tests/Feature/AuthScmRoleIsolationTest.php`; role representations remain a compatibility risk |
| Dashboards/reporting | `/dashboard`, `/chairman`, `/executive`, `/supply-chain`, `/reports`; dashboard pages and reporting components | `DashboardController`, KPI/report controllers, analytics services | MRF/SRF/PO/vendor/logistics data plus reporting tables | Workflow states, users, vendors, report queries | **Verified:** reporting tests; dashboard results depend on shared status/query definitions |
| MRF | `/new-mrf`, `/mrfs/:id`, `/procurement`; `NewMRF`, detail and approval components | `MRFController`, `MRFWorkflowController`, bulk actions | `m_r_f_s`, `mrf_items`, approval history, documents | User roles, vendors, RFQ/quotation, PO services, notifications | **Verified:** MRF lifecycle/email tests; legacy and new workflow paths coexist |
| SRF | `/new-srf`, `/srfs/:id`; `NewSRF`, `SRFDetailPage` | `SRFController`, approval/resend services | `s_r_f_s`, `srf_items`, approvals/documents | Users, vendors, notifications, logistics conversion | **Verified:** SRF email tests; workflow parity requires continued coverage |
| RFQ and quotations | `/rfqs/:id`, `/rfq-requests*`, `RFQManagement`, RFQ workspace/forms | `RFQController`, `RFQWorkflowController`, `RfqRequestController`, quotation controllers | `r_f_q_s`, `rfq_items`, `rfq_vendors`, `rfq_item_vendors`, `quotations`, `quotation_items`, awards/revisions | MRF/SRF, vendors, PO generation, documents, notifications | **Verified:** `tests/Feature/Rfq/`; multi-line RFQ and legacy RFQ paths coexist |
| Purchase orders | `/pos/:id`, `/procurement`, `/supply-chain`; PO detail/editor/progress components | `PurchaseOrderController`, `MRFWorkflowController`, `PurchaseOrderService`, revision/PDF services | MRF PO fields, PO sequences, terms, line items, documents, attestations | MRF workflow, vendors, RFQ awards, Finance AP, QuickBooks, storage | **Verified:** PO workflow/revision/deletion tests; PO state is partly stored on MRF |
| Vendor management | `/vendors`, `/vendors/:id`, registration review; vendor components | `VendorController`, vendor registration/auth controllers, resolution/onboarding services | `vendors`, registrations, registration documents, ratings, mappings | User authorization, MRF/RFQ/quotation, QuickBooks, Finance AP | **Verified:** supplier-resolution and QuickBooks tests; historical duplicates remain |
| Logistics/fleet | `/logistics`, `/trips*`, `/fleet*`, `/drivers*`, `/maintenance*` | `Api/V1/Logistics/*Controller`, logistics services | trips, journeys, vehicles, drivers, bookings, JCCs, movements, compliance/docs | Users, vendors, procurement, notifications, storage | **Verified:** logistics feature/contract tests; large shared route surface |
| Warehouse/inventory | `/warehouse`; warehouse pages/components/services | `WarehouseInventoryController`, `routes/api-warehouse.php` | locations, materials, inventory, movements, counts, receipts | Vendors, MRF/SRF, roles, documents | **Verified:** `WarehouseRoleAccessTest`; route authorization and inventory writes are high impact |
| GRN/delivery documents | Procurement/warehouse/logistics detail components | `GRNController`, `DeliveryConfirmationController`, document services | procurement/logistics documents, GRN fields, attachments | Storage, vendors, Finance AP, fulfilment | **Verified:** document services/tests; retention/cleanup rules need owner confirmation |
| Invoices/payment schedules | Accounts payable and vendor invoice components | Finance AP/vendor invoice/payment schedule controllers/services | invoices/finance sync, payment schedules/milestones/versions, procurement docs | PO/MRF, vendors, Finance AP, notifications | **Verified:** payment schedule and Finance AP tests; external payment state is not SCM-owned |
| Finance AP integration | Accounts payable/finance dashboards and sync services | integration controllers, `FinanceIntegrationService`, package builders, webhook | `finance_sync_events`, attestations, MRF finance fields, approvals | Signed PO, documents, vendors, payment schedules, authenticated external API | **Verified:** integration tests; cutover/provenance configuration remains operationally controlled |
| QuickBooks | QuickBooks page/reconciliation components | `QuickBooksController`, pull/sync/supplier services | OAuth/config settings, mappings, creation requests/import/exclusion batches | Vendors, PO currency, guarded external writes | **Verified:** QuickBooks integration tests; production writes must remain guarded |
| Projects/budgets | `/projects`, `/budget`, department/annual-plan pages | project/budget controllers and services | project/budget/plan tables | Users, departments, MRF/PO reporting | **Implementation present:** exact business completion and coverage require owner confirmation |
| Notifications/reminders | notification providers, toasts, notification panels | notification controllers/services/jobs, reminder commands | notifications, reminder dispatches, notification events | Every workflow, mail transport, queue | **Verified:** notification tests; transport delivery is external |

## Dependency diagram

```mermaid
flowchart TD
    Users[Users and roles] --> Auth[Authorization helpers]
    Auth --> MRF[MRF/SRF workflows]
    MRF --> RFQ[RFQ and quotations]
    RFQ --> PO[Purchase orders]
    Vendors[Vendor identity and approval] --> MRF
    Vendors --> RFQ
    Vendors --> PO
    PO --> Docs[Document storage and registry]
    PO --> Finance[Finance AP]
    PO --> QuickBooks[QuickBooks]
    Logistics[Logistics and fleet] --> MRF
    Warehouse[Warehouse and inventory] --> MRF
    Notifications[Notifications and reminders] --> MRF
    Notifications --> PO
    Reports[Reporting queries] --> MRF
    Reports --> PO
    Reports --> Logistics
```

## Dependency classifications

- **Direct:** Controller/service imports or calls the dependency, such as `MRFWorkflowController` using `MRF`, `Storage`, `MRFApprovalHistory` and notification services.
- **Indirect:** Shared tables/models are consumed by another module without a direct service call, such as vendor rows used by quotations and logistics.
- **Event-driven:** Queued jobs, notifications, scheduled commands and webhooks act after the initiating request, such as PO generation/signature jobs and Finance AP webhooks.

The associated business-rule and lifecycle specifications are maintained in `../governance/roles-permissions.md`, `../governance/business-rules-invariants.md`, `../governance/workflow-states.md`, `../governance/notifications.md` and `data-lifecycle.md`. They are cross-references, not a second implementation of module behavior.

Database and API contract references are maintained in `../database/schema.md`, `../database/relationships.md`, `../api/README.md` and `../api/integration-contracts.md`. Changes to shared tables, route resources or integration identifiers require reviewing both the dependency matrix and those contracts.

## High-impact shared components

| Component | Modules to review before modifying |
|---|---|
| `User` / role normalization / operational-role helpers | Auth, every approval controller, dashboards, vendor workflows, logistics, warehouse, PO deletion |
| `MRF`, workflow state services and approval history | MRF, SRF, RFQ, PO, Finance AP, reporting, notifications |
| `Vendor`, `SupplierResolutionService`, vendor mappings | Vendor, RFQ, quotation, PO, QuickBooks, Finance AP, logistics |
| `PurchaseOrderService`, revision/PDF/document services | MRF, RFQ award, signing, Finance AP, QuickBooks, storage, notifications |
| `ProcurementDocument` and Laravel `Storage` | PO, invoices, GRN, delivery, Finance AP, vendor documents, retention |
| Notification and queue jobs | All workflow transitions and external email effects |
| Reporting/KPI queries | Dashboards, reports, workflow statuses and performance views |

## REG-001 impact example

The PO deletion regression was not isolated to one endpoint: role normalization affected authorization, the MRF row stores PO/workflow fields, approval history is written transactionally, RFQ/vendor rows must remain intact, and PO files use shared storage/document references. The regression test is `tests/Feature/PoDeletionRegressionTest.php`; the document-integrity extension is documented in `docs/governance/regression-register.md`.
