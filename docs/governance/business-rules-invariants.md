# SCM Business Rules and Invariants

**Classification:** The rules below describe verified implementation unless marked otherwise. Code evidence does not establish owner approval.

## Rule register

| ID | Rule/invariant | Actors and trigger | Evidence / coverage | Status |
|---|---|---|---|---|
| AUTH-001 | Backend authorization is required for every state-changing action. | Authenticated actor at route and controller/service boundary. | `routes/`, `PermissionService`, workflow controllers. | Implementation verified |
| AUTH-002 | Role aliases must be normalized before shared procurement decisions. | Login/permission resolution. | `UserRoleNormalizer`; direct legacy checks remain. | Conflict identified |
| AUTH-003 | PM and SCD share procurement operational capabilities, but generation, approval and signing are distinct actions. | Procurement action. | `ProcurementOperationalRoles`, `PermissionService`, PO tests. | Implementation verified; delegation policy pending |
| AUTH-004 | Admin capability may be represented by a boolean, normalized role, or Spatie role depending on boundary. | Admin action. | `User` casts, normalizer, route middleware. | Conflict identified |
| AUTH-005 | Security/account restrictions take precedence; canonical `supply_chain_role` wins, legacy fallback applies only when unassigned, and conflicting role sources must not silently elevate access. | Phase 6 D01. | Owner approved; current enforcement conflict remains |
| MRF-001 | MRF workflow state is canonical and legacy status/current-stage fields are synchronized on transitions. | MRF creation/approval/rejection. | `WorkflowStateService`, `WorkflowStateMapper`. | Implementation verified |
| MRF-002 | The applicable first approval path depends on contract and workflow state; parallel first approval is first approval wins where configured. | Submission and approval. | `PermissionService`, MRF workflow controllers, approval history. | Implementation verified |
| MRF-003 | Requester editing is limited by the designated requester edit-window service. | Requester edit. | `RequesterEditWindowService`. | Implementation verified |
| SRF-001 | SRF approval and hand-off are separate from MRF workflow and use SRF-specific state/notification paths. | SRF submission/approval. | `SRFWorkflowController`, `NotificationService`, SRF notifications. | Implementation verified |
| RFQ-001 | Legacy RFQ and dedicated multi-line RFQ are separate implementations and must not be treated as interchangeable. | RFQ creation, issue, quotation and award. | `RFQWorkflowController`, RFQ request controllers/models, RFQ migrations. | Implementation verified |
| RFQ-002 | RFQ actions cannot bypass required MRF/SRF approval or PO eligibility gates. | RFQ award/PO generation. | Procurement permission and PO services. | Implementation verified; committee authority pending |
| RFQ-003 | Procurement-led committee membership is scoped to the RFQ; PM/SCD may manage membership and independently confirm recommendations without granting general procurement privileges. | Phase 6 D03. | Owner approved; implementation incomplete |
| VENDOR-001 | Existing supplier identity, approval and document requirements govern vendor selection/onboarding. | Vendor registration/approval/import. | Vendor services/controllers and supplier resolver. | Implementation verified |
| PO-001 | PO generation requires procurement authority, RFQ context, vendor/quotation context and an unsigned PO. | Generate PO. | `PermissionService::canGeneratePO()`. | Implementation verified |
| PO-002 | PO signing is a distinct SCD-controlled financial/procurement boundary. | Sign generated PO. | PO signing routes/services and workflow state. | Implementation verified |
| PO-003 | Eligible PO deletion resets the MRF's PO fields/state transactionally and preserves unrelated procurement records. | Authorised delete. | `MRFWorkflowController::deletePO()`, `PoDeletionRegressionTest.php`. | Implementation verified |
| DOC-001 | A failed transaction must not lose the original PO document; physical cleanup is post-commit and reference-aware. | PO replacement/deletion. | PO document safeguard and tests. | Implementation verified; automatic recovery gap pending |
| DOC-002 | Formal procurement records are retained; eligible draft/unused artifact deletion requires dependency checks, and cancellation is distinct from deletion. | Phase 6 D05. | Owner approved; retention period unverified |
| FIN-001 | Finance AP owns payment review, milestones and financial completion after SCM hand-off. | Signed PO/finance hand-off. | Finance AP services/contracts and workflow states. | Implementation verified; cross-system policy pending |
| QB-001 | QuickBooks writes remain guarded by configuration and supplier/currency mapping safeguards. | Supplier/PO synchronization. | QuickBooks services, mappings and tests. | Implementation verified |
| NOTIF-001 | Notifications must not be treated as proof of approval or payment; state and audit records are authoritative. | Any email/in-app event. | Notification services and workflow persistence. | Owner approved principle |
| DATA-001 | Stable MRF, SRF, RFQ, PO and vendor identifiers must be retained across retries and amendments. | Integration/retry/update. | Models, integration packages and lifecycle docs. | Implementation verified |

## Prohibited shortcuts

- Do not infer approval, payment, delivery or closure solely from an email, UI badge, timestamp, package version, idempotency key or client-supplied flag.
- Do not use a legacy status string as a substitute for the canonical workflow state without the mapper.
- Do not merge duplicate vendors or overwrite approved identity, bank, document, QuickBooks or Finance AP records without an approved reconciliation process.
- Do not make a historical record appear newly created by generating retroactive provenance.

## Required evidence for changes

Changes affecting a rule must identify the actor, trigger, persisted evidence, affected modules, negative path and recovery path. Owner approval is a separate record from implementation and test evidence.
