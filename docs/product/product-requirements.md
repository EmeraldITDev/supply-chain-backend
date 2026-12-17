# Emerald SCM Product Requirements

**Scope:** Evidence-based product requirements for the current SCM Portal. Backend rules are authoritative; frontend pages cross-reference these requirements. **Implementation verified** means repository evidence exists, not that production operation or owner acceptance has been proven.

## Status vocabulary

- **Implementation verified:** supported by current code, routes, models, services or tests.
- **Owner approved:** explicitly approved product policy in Phase 5/6 decisions.
- **Approved future enhancement:** owner-approved direction not implemented yet.
- **Incomplete:** code exists but behavior, coverage or operating evidence is incomplete.
- **Conflict identified:** implementation differs from an approved policy.
- **Pending confirmation:** repository evidence is insufficient.
- **Deprecated:** retained only for compatibility.

## Cross-cutting requirements

| ID | Requirement | Status / evidence |
|---|---|---|
| PLAT-001 | Authenticate protected users and preserve the requested deep link through login. | Implementation verified: frontend `src/App.tsx`, backend auth/Sanctum routes. |
| PLAT-002 | Enforce authorization at backend route/controller/service boundaries; UI guards are not security controls. | Owner approved; implementation has multiple role sources. See `docs/governance/roles-permissions.md`. |
| PLAT-003 | Preserve stable record identifiers, approval history, documents and integration transaction identity across retries and amendments. | Implementation verified; integration-specific evidence varies. |
| PLAT-004 | Keep notification delivery separate from workflow truth and report mail acceptance distinctly from delivery. | Owner approved. |
| PLAT-005 | Use cPanel/MySQL production boundaries and isolated test databases; do not treat CI or local results as production evidence. | Owner approved: DEC-001 and quality gates. |

## Module requirements

### Authentication, users and administration

| ID | Requirement | Authorized users / rules | Status |
|---|---|---|---|
| AUTH-001 | Users can sign in, maintain sessions and recover credentials through the existing auth flow. | Authenticated users; account restrictions take precedence. | Implementation verified |
| AUTH-002 | `supply_chain_role` is the authoritative SCM operational role; normalized legacy fallback is used only when it is unassigned. | All protected actions. | Owner approved; conflict identified in direct controller checks |
| AUTH-003 | Spatie permissions remain consistent with the authoritative role; conflicting assignments must not silently elevate access. | Administrators and role managers. | Owner approved; enforcement incomplete |
| AUTH-004 | Job titles are descriptive and cannot independently grant authorization. | All roles. | Owner approved; current procurement-title fallback conflicts |
| ADMIN-001 | Administrators manage users, roles and platform settings subject to business rules. | Admin and permitted user-management actors. | Implementation verified; precedence review required |

### Dashboards and reports

| ID | Requirement | Status / evidence |
|---|---|---|
| DASH-001 | Role-specific dashboards show actionable queues, counts and drill-down records using the same backend criteria as the count. | Implementation verified: dashboard controllers/pages; regression coverage varies. |
| DASH-002 | Chairman, Executive, SCD, Procurement, Finance, Department and Logistics views preserve permitted operational context. | Implementation verified; page behavior is frontend-documented. |
| REPORT-001 | Reports expose procurement, PO, logistics and finance-related summaries without becoming a second source of workflow truth. | Implementation verified; query parity requires continued regression tests. |
| REPORT-002 | Exports preserve authoritative identifiers and displayed filters. | Implementation verified where report components/services provide it. |

### MRF and SRF requisitions

| ID | Requirement | Rule / dependency | Status |
|---|---|---|---|
| MRF-001 | Authorized requesters create and submit MRFs with required requester, department, line-item, urgency and commercial data. | Designated requester permissions and departmental scope are configurable. | Owner approved policy; current implementation incomplete |
| MRF-002 | MRF approval follows the canonical workflow and records actor, decision, remarks and timestamps. | Parallel first approval and contract-specific paths apply. | Implementation verified |
| MRF-003 | Fast-track MRFs preserve their special workflow and do not emit submission emails. | Must not bypass applicable PO controls. | Owner approved; implementation verified for skip path |
| MRF-004 | Requester edits, revisions, rejection and resubmission preserve history and stable identity. | Edit-window and workflow services apply. | Implementation verified |
| SRF-001 | Authorized requesters create, submit and revise SRFs with service line details and supporting documents. | SRF workflow is separate from MRF workflow. | Implementation verified; requester configuration incomplete |
| SRF-002 | Approved SRFs hand off to Procurement through the existing state and notification path. | Do not infer MRF authority from SRF state names. | Implementation verified |

### RFQ, quotations and committee evaluation

| ID | Requirement | Status / evidence |
|---|---|---|
| RFQ-001 | Legacy RFQ workflows remain available for existing records and integrations. | Implementation verified; deprecated compatibility paths retained. |
| RFQ-002 | Dedicated multi-line RFQs support line-level vendor assignment, quotation capture, review, award and PO linkage. | Implementation verified; see RFQ controllers/models and frontend RFQ pages. |
| RFQ-003 | Purchase-required RFQs cannot create a PO until the applicable MRF/SRF approval and procurement gates are satisfied. | Owner approved; implementation must remain regression-tested. |
| RFQ-004 | A sourcing-only RFQ may complete without purchasing. | Owner approved; completion state and UI treatment need continued verification. |
| RFQ-005 | A flexible Technical and Commercial Evaluation Committee supports online, offline and hybrid evaluation, evidence, negotiation history and supplier justification. | Owner approved future/product requirement; current support incomplete. |
| RFQ-006 | PM and SCD may manage committee membership and either may independently confirm supplier recommendations; membership grants scoped RFQ access only. | Owner approved; authorization implementation pending. |
| QUOTE-001 | Quotations preserve supplier, line-level pricing, commercial terms, documents, status and audit history. | Implementation verified; vendor identity and currency checks apply. |

### Purchase orders and procurement

| ID | Requirement | Status / evidence |
|---|---|---|
| PO-001 | Authorized procurement actors generate, revise and submit POs only with valid RFQ/vendor context and workflow eligibility. | Implementation verified in `PermissionService` and PO services. |
| PO-002 | PM and SCD have operational parity; only permitted director-specific actors sign or approve director-controlled stages. | Owner approved; implementation has boundary discrepancies to resolve later. |
| PO-003 | SCD signing remains distinct from PO generation, approval and payment. | Owner approved and implementation verified. |
| PO-004 | PO terms, line items, documents, signatures and revisions remain preserved and auditable. | Implementation verified; document retention policy below applies. |
| PO-005 | Eligible draft deletion is permissioned, transactional, dependency-aware and does not remove unrelated RFQ/vendor/quotation records. | REG-001 safeguard implemented; automated CI evidence remains separate. |
| PO-006 | PO issuance to a vendor is separate from internal approval notifications and includes the mandatory Procurement CC. | Owner approved; verify every issuance path. |

### Vendors and suppliers

| ID | Requirement | Status / evidence |
|---|---|---|
| VEND-001 | Vendor onboarding preserves approval, compliance documents, identity evidence and offline-approved supplier workflows. | Implementation verified; duplicate history remains. |
| VEND-002 | Supplier resolution normalizes identity, detects ambiguity/conflict and never silently merges or chooses an arbitrary duplicate. | Implementation verified in Stage A services/tests. |
| VEND-003 | Vendor evaluation and selection remain separate from purchasing authorization. | Owner approved; implementation verified in procurement gates. |
| VEND-004 | QuickBooks currency mappings are approved and currency-compatible before synchronization. | Implementation verified; live writes remain disabled/controlled. |

### Logistics, fleet, warehouse and inventory

| ID | Requirement | Status |
|---|---|---|
| LOG-001 | Authorized users create, review, approve and schedule trip requests, journeys, passenger/vendor participation and delivery confirmations. | Implementation verified across Logistics V1 routes/components. |
| FLEET-001 | Fleet, drivers, maintenance, compliance documents and vehicle status are managed with role and record controls. | Implementation verified; operational completeness pending. |
| WH-001 | Warehouse users manage locations, materials, inventory, movements, counts, receipts and reports with write authorization. | Implementation verified: `routes/api-warehouse.php` and warehouse pages. |
| WH-002 | Stock and receipt actions preserve auditability and prevent unauthorized mutation. | Implementation verified; broader concurrency coverage pending. |
| GRN-001 | Delivery and GRN evidence is retained and linked to procurement records. | Implementation verified; retention period pending. |

### Finance AP and payment lifecycle

| ID | Requirement | Status |
|---|---|---|
| FIN-001 | SCM owns procurement requests, supplier selection, procurement approvals, POs, contractual terms, delivery verification and procurement documents. | Owner approved. |
| FIN-002 | Finance AP owns payment requests, classification, financial approvals, settlements, outstanding balances and reconciliation. | Owner approved. |
| FIN-003 | SCM distinguishes procurement completion from financial settlement and does not independently declare a PO paid. | Owner approved; workflow/integration safeguards exist. |
| FIN-004 | Offline payments are reconciled before further payment requests are generated against affected balances. | Owner approved; operational procedure requires Finance AP confirmation. |
| FIN-005 | Provenance activation remains fail-closed and historical POs do not receive fabricated creation/signing evidence. | Owner approved; activation timestamp relationship requires production verification. |
| FIN-006 | Finance AP hand-off and payment requests follow the persisted contractual schedule: advance, milestone and post-delivery paths may have different evidence gates. Delivery confirmation is not a universal hand-off prerequisite. | Owner approved; payment execution remains Finance AP-owned and runtime behavior requires verification. |

### QuickBooks

| ID | Requirement | Status |
|---|---|---|
| QB-001 | Use verified supplier mappings, compatible currencies, eligible signed POs and dry-run validation before a live write. | Owner approved; implementation verified with writes guarded. |
| QB-002 | Preserve original PO currency; never auto-create vendors, merge duplicates or create unapproved bills. | Owner approved; implementation verified. |
| QB-003 | Support controlled retries, idempotency and duplicate prevention. | Owner approved; implementation partially verified by integration tests. |
| QB-004 | Roll out through a staged pilot with explicit approval and production accounting safeguards. | Owner approved future operating plan. |

### Documents, notifications and records

| ID | Requirement | Status |
|---|---|---|
| DOC-001 | Preserve formal procurement records, signed/issued POs, quotations, committee reports, transaction documents, revisions and approval history. | Owner approved. |
| DOC-002 | Authorized deletion applies only to eligible drafts/unused artifacts after dependency checks; cancellation is not deletion. | Owner approved; implementation verified for PO safeguard. |
| DOC-003 | Shared/referenced files are never removed by one record's cleanup. | Owner approved; implementation verified. |
| DOC-004 | Legal hold is a future capability; no automatic age-based permanent deletion is allowed before retention policy approval. | Owner approved future policy. |
| DOC-005 | Automatic cleanup recovery will use post-commit, reference-checking, idempotent, audited, bounded retries and admin intervention after repeated failures. | Approved future enhancement; not implemented. |
| NOTIF-001 | MRF submission goes only to the next assigned approver; fast-track emits no submission email. | Owner approved. |
| NOTIF-002 | MRF approval/rejection goes to requester only. | Owner approved. |
| NOTIF-003 | PO signing sends exactly one email and one in-app notice per deduplicated authorized requester and PM/PO owner. | Owner approved; path-by-path verification incomplete. |
| NOTIF-004 | Pending approval reminders occur at most once per approval every 24 hours. | Owner approved; reminder dispatch exists. |

### Projects, budgets and future enhancement

| ID | Requirement | Status |
|---|---|---|
| PB-001 | Current project and budget pages are documented and treated as existing implementation, not advanced budget enforcement. | Implementation present; audit incomplete. |
| PB-002 | Future enhancement covers project associations, budget allocations/revisions, estimates/commitments, Finance AP expenditure reconciliation and dashboards/warnings. | Approved future enhancement. |
| PB-003 | Monitoring is the default future posture; mandatory budget blocks and approval stages require separate approval. | Owner approved future direction. |
| PB-004 | Budget authorities, periods, currency, accounting definitions and enforcement require dedicated discovery. | Pending confirmation. |

## Acceptance and evidence rules

Acceptance for a requirement must cover the authorized path, denial path, state/record evidence, notification/integration effects and rollback/recovery behavior. Existing bugs are not acceptance criteria. Runtime, CI and production claims must cite actual execution evidence; repository inspection alone is insufficient.

## Requirement identifier authority

IDs in this document are the canonical requirement identifiers. `RFQ-001`–`RFQ-006`, `QUOTE-001`, `MRF-001`–`MRF-004`, `SRF-001`–`SRF-002`, `PO-001`–`PO-006`, `FIN-001`–`FIN-006`, `NOTIF-001`–`NOTIF-004` and the other IDs above must be used in new documentation. Page-group labels and ranges refer to this table and are not separate requirements. References to an unlisted identifier are documentation defects and must be corrected rather than inferred.
