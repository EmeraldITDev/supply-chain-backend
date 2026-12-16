# Phase 5 Owner Clarifications

This register separates repository evidence from decisions that require an authorised platform owner. No item below is treated as approved merely because code exists.

| Priority | Question/evidence | Options | Recommendation and consequence | Blocking? |
|---|---|---|---|---|
| High | Which role source wins when `is_admin`, `supply_chain_role`, legacy `role`, Spatie roles and job title disagree? | Boolean-first; canonical SCM role-first; explicit deny on conflict. | Choose one documented precedence and apply it consistently; otherwise authorization behavior remains boundary-dependent. | Yes for role-policy changes |
| High | Are PM and SCD operationally equivalent for all procurement actions, or only the currently shared set? | Keep current parity; restrict selected actions. | Preserve current code until approved; changing it affects PO/RFQ and REG-001. | Yes for permission changes |
| High | Who owns committee/evaluation authority in legacy and multi-line RFQ award? | PM; SCD; committee; two-person approval. | Confirm actor and quorum before changing award gates. | Yes for RFQ policy changes |
| High | What is the authoritative MRF/SRF requester and department eligibility rule? | Current service behavior; department policy; designated-creator list. | Approve a single rule and test negative paths. | Yes for requester-policy changes |
| High | What is the retention/legal-hold period for PO documents and cleanup failures? | Existing storage retention; fixed period; legal hold plus reconciliation. | Do not invent a period; retain current preservation and logging safeguards. | Yes for lifecycle policy |
| High | Should failed post-commit document cleanup be retried automatically? | Manual recovery; existing queue retry; scheduled reconciliation. | Prefer existing queue/scheduler after owner approves recovery SLA; no new subsystem in Phase 5. | No for current safeguard; yes for automation |
| High | When is Finance AP provenance active and how are historical POs classified? | Explicit activation timestamp; per-record allowlist; manual reconciliation. | Keep activation fail-closed and prohibit retroactive attestations without evidence. | Yes for activation |
| High | When may QuickBooks vendor/PO writes be enabled? | Per-environment flag; per-action approval; staged rollout. | Keep writes disabled until production test and reconciliation policy are approved. | Yes for live writes |
| Medium | Are notification recipient policies exactly the supplied approved policies across legacy paths? | Apply globally; preserve legacy exceptions; migrate by event. | Test each path, especially PO signing deduplication and reminder windows. | Yes for policy enforcement |
| Medium | What are the Finance AP/SCM ownership boundaries for delivery, GRN and closure? | SCM; Finance AP; split by state. | Publish a state ownership matrix before changing closure gates. | Yes for workflow changes |
| Medium | What are project/budget approval authorities and whether budget blocks PO generation? | Current code; project owner; Finance gate. | Confirm against budget services and reporting before enforcing new gates. | No unless behavior changes |

## Evidence sources

Primary evidence is in `app/Support/UserRoleNormalizer.php`, `app/Support/ProcurementOperationalRoles.php`, `app/Services/PermissionService.php`, `app/Services/WorkflowStateService.php`, `app/Services/NotificationService.php`, workflow controllers, route files and the Phase 4 architecture documents. Owner responses should be recorded here before implementation changes are approved.
