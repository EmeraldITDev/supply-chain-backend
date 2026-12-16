# SCM Roles and Permissions

**Classification:** Implementation verified where cited; owner policy decisions remain pending unless explicitly marked **Owner approved**.

## Sources and precedence

The backend is authoritative for action authorization. Evidence is distributed across `app/Support/UserRoleNormalizer.php`, `app/Support/ProcurementOperationalRoles.php`, `app/Services/PermissionService.php`, `app/Services/WorkflowStateService.php`, route middleware in `routes/`, and controller-level checks. The frontend role guards are presentation and navigation aids, not a substitute for backend authorization; see the frontend architecture documentation.

The effective role may be represented by `users.supply_chain_role`, the legacy `users.role`, Spatie role names, employee job title fallbacks, or the boolean `users.is_admin`. `UserRoleNormalizer::supplyChainRole()` prefers `supply_chain_role` and falls back to `role` for legacy rows. `normalize()` maps aliases such as `procurement` to `procurement_manager`, `supply_chain` to `supply_chain_director`, and `finance_officer` to `finance`. `User` casts `is_admin` to boolean.

**Conflict identified:** not every controller uses the normalizer. Some call `$user->scmRole()` directly, some use `PermissionService`, some use `ProcurementOperationalRoles`, and route middleware may use Spatie role names. A role assignment can therefore be accepted by one boundary and rejected by another. This is documented, not changed in Phase 5.

## Approved precedence policy

Phase 6 owner decision D01 establishes the intended policy: account and security restrictions take precedence; explicit administrator privileges remain subject to business rules; `supply_chain_role` is the authoritative SCM operational role; normalized legacy `role` is fallback only when the canonical field is unassigned; Spatie permissions must remain consistent; conflicting assignments must not silently elevate access; job titles are descriptive and never independently authorize an action. Existing discrepancies remain **Conflict identified** and are not changed in this documentation-only phase.

## Role inventory

| Role/key | Verified responsibilities | Main evidence | Status |
|---|---|---|---|
| `employee`, `staff`, `regular_staff` | Create or submit requisitions subject to requester and department rules. | `PermissionService::canCreateMRF()`, `WorkflowStateService::$rolePermissions` | Implementation verified |
| `executive` | Executive approval paths and executive-originated workflow. | `PermissionService::canApproveMRF()`, `WorkflowStateService` | Implementation verified; precedence pending |
| `chairman` | Chairman review and approval paths. | Chairman routes/controllers, `WorkflowStateService` | Implementation verified |
| `supply_chain_director`, `supply_chain` | Director approval, PO signing, procurement operational parity in the shared operational-role set. | `ProcurementOperationalRoles`, MRF/PO controllers | Implementation verified |
| `procurement_manager`, `procurement` | Procurement review, RFQ/quotation operations, vendor selection and PO generation subject to state gates. | `PermissionService`, procurement controllers | Implementation verified |
| `finance`, `finance_officer` | Finance review and Finance AP-facing processing paths. | Finance routes/services and role normalization | Implementation verified; external operating policy pending |
| `warehouse_manager` | Warehouse inventory and goods-receipt operations. | `routes/api-warehouse.php` | Implementation verified |
| `logistics_manager`, `logistics_officer`, `logistics` | Trips, fleet and logistics workflows. | Logistics V1 routes/controllers and normalizer | Implementation verified |
| `admin` / `is_admin=true` | Broad administrative access in selected route and service checks. | `UserRoleNormalizer`, `ProcurementOperationalRoles`, admin route groups | Implementation verified; precedence pending |
| `vendor` | Vendor portal and quotation participation. | Vendor routes/controllers and `SPATIE_SYNC_ROLES` | Implementation verified |
| `hr_manager` | SCM login compatibility and selected user-management paths; HRIS-only roles are excluded from SCM role fallback. | `UserRoleNormalizer` | Implementation verified; boundary pending |

## Action matrix

| Capability | Backend gate | Intended actor set | Important restriction |
|---|---|---|---|
| Create MRF | `PermissionService::canCreateMRF()` plus controller validation | Staff/requester and operational SCM roles | Requester eligibility, department and required fields still apply. |
| First MRF approval | `PermissionService::canApproveMRF()` and workflow state | Executive/SCD parallel path, or stage-specific actor | First approval and state locking are workflow rules, not role labels alone. |
| Procurement operations | `ProcurementOperationalRoles::allows()` / `PermissionService::userActsAsProcurement()` | PM and SCD parity, plus admin | Operational parity does not grant director-only approval or signing. |
| Vendor selection | `PermissionService::canSelectVendors()` | Procurement operational roles | Selection routes to a separate approval step. |
| PO generation | `PermissionService::canGeneratePO()` | Procurement operational roles | RFQ, vendor/quotation context, state and unsigned-PO checks apply. |
| PO signing | SCD-specific route/controller gates | SCD and permitted admin path | Signing is distinct from generation and approval. |
| PO deletion | `ProcurementOperationalRoles::allows()` plus `MRFWorkflowController::deletePO()` restrictions | PM/SCD/admin as allowed | Signed/ineligible PO and record-integrity restrictions remain enforced. |
| Warehouse mutation | `routes/api-warehouse.php` middleware and controller checks | Warehouse manager/admin for most mutations | Read access is broader than write access. |
| Vendor administration | Route middleware plus vendor controllers and approval services | Authorised admin/approval roles | Vendor status and registration rules remain separate from QuickBooks mappings. |

## Compatibility and unresolved precedence

- **Admin:** `is_admin=true`, normalized `admin`, Spatie `admin`, and route middleware are not uniformly evaluated. The canonical precedence is **Pending confirmation**.
- **SCD/PM parity:** `ProcurementOperationalRoles` intentionally includes both. Director-only approval, signature, and workflow transitions remain separate. This is **Implementation verified**, not an owner-approved delegation policy.
- **Employee job titles:** `PermissionService` can use a Procurement Manager employee title as a fallback; the scope and precedence of that fallback require owner confirmation.
- **Approved D01 conflict:** The job-title fallback is not compatible with the approved policy and must be removed or constrained in a separately approved implementation change.
- **Frontend guards:** UI visibility must not be interpreted as permission. A backend denial is the authoritative result.

## Change-impact rule

Changes to `User`, `UserRoleNormalizer`, `PermissionService`, `ProcurementOperationalRoles`, route middleware, or workflow authorization require regression coverage for MRF approval, RFQ/PO operations, PO signing/deletion, warehouse writes, vendor approval, and role aliases. REG-001 (`PoDeletionRegressionTest.php`) is the concrete example of a shared authorization regression.
