# SCM Notifications and Reminders

**Classification:** Delivery paths are implementation verified from notification classes/services/jobs. The policy rows marked **Owner approved** are the explicit notification policies supplied for this phase.

## Approved notification policies

| Policy | Required behavior | Status |
|---|---|---|
| MRF approval/rejection | Email requester only for approval/rejection; preserve in-app notification where the existing workflow provides it. | Owner approved |
| MRF submission | Do not email Procurement unless Procurement is the next approver. Fast-track MRFs skip submission email. | Owner approved |
| PO signing | Exactly one email and one in-app notification per authorised recipient: requester and PM/PO owner, deduplicated. | Owner approved; implementation verification required per path |
| Vendor PO issuance | Separate vendor notification with mandatory CC to `procurement@emeraldcfze.com`. | Owner approved; every issuance path still requires verification |
| Pending approval reminders | At most one reminder per pending approval in any 24-hour period. | Owner approved |

These five rows are the complete owner-approved notification policy set recorded for Phase 5. The implementation inventory below is evidence of delivery paths, not approval of additional recipient rules. SRF, RFQ, logistics and expiry notifications remain implementation-described and require event-specific policy confirmation before their recipients or frequency are changed.

## Implemented notification inventory

| Event | Implementation | Recipients/channels | Evidence |
|---|---|---|---|
| MRF submitted | `NotificationService::notifyMRFSubmitted()` | Next approval roles; mail + database through `MRFSubmittedNotification`, except fast-track skip. | `NotificationService`, `MRFSubmittedNotification` |
| MRF approved/rejected | `notifyMRFApproved()` / `notifyMRFRejected()` | Requester; mail + database for normal user. | `MRFApprovedNotification`, `MRFRejectedNotification` |
| SRF submitted/approved/rejected | SRF notification methods/classes | Requester, procurement hand-off or configured logistics recipients. | `NotificationService`, SRF notification classes |
| RFQ assignment/quotation activity | RFQ and quotation notification classes/services | Vendor, procurement or configured users; channel varies. | `RFQAssignedNotification`, quotation notifications |
| PO ready/signature | `ProcessPurchaseOrderNotificationsJob`, `NotificationService` and signature jobs | Finance/authorised SCM recipients according to path; requires recipient audit review. | `ProcessPoSignatureJob`, `ProcessPurchaseOrderNotificationsJob` |
| Approval reminder | `scm:send-approval-reminders`, `ProcurementActionReminderNotification` | Assignment-aware pending actors; mail + database. | `SendProcurementApprovalReminders`, reminder dispatch table |
| RFQ deadline | `rfq:send-deadline-reminders` | Vendors and deadline recipients. | `SendRfqDeadlineReminders`, RFQ dispatch service |
| Logistics events | `NotificationEvent`, `SendLogisticsNotification` | Event recipients; queued job with retry timestamp. | `app/Jobs/SendLogisticsNotification.php` |
| Document/fleet expiry | Scheduled commands and expiry notification classes | Responsible users/roles; mail/database depending on class. | `UpdateExpiredDocuments`, expiry classes |

## Delivery and retry semantics

Queued notifications use Laravel queue contracts where declared. Logistics events persist a `NotificationEvent` and record retry timing. Procurement reminders use a dispatch record to deduplicate by pending item and time window. Other notification classes log failures but do not all share one durable retry contract. Mail transport acceptance is not inbox delivery confirmation. The mandatory Procurement CC is an approved policy, not evidence that every current path already complies.

**Gap:** recipient deduplication and exactly-once behavior for every PO-signing path needs targeted production-like test evidence. **Gap:** recovery for failed physical document cleanup is logged but not yet an automatic queue policy.

## Deep links and content

Notifications should link to the authoritative record route and preserve the actionable tab/section where implemented. `ProcurementActionReminderNotification` deep-links PO signature states to the MRF PO/sign action. Frontend navigation context is documented in the frontend repository; backend notification specs do not duplicate page behavior.

## Notification change checklist

For every new or changed notification, verify trigger state, recipient resolution, role/ownership scope, channel, deduplication key, retry behavior, template, deep link, privacy, and whether the event is evidence or merely communication. Add a negative test proving no notification is sent when the stage is not actionable.
