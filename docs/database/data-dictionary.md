# SCM Data Dictionary

**Classification:** Repository-derived field dictionary for high-impact records. Exact production types, collations, indexes and check constraints require phpMyAdmin verification. Migration history is the source for compatibility notes.

## Identity and workflow fields

| Table/field | Meaning | Integrity and lifecycle |
|---|---|---|
| `users.id` | Internal user identifier | Primary key; referenced by requester, approver, uploader and audit fields. |
| `users.supply_chain_role` | Canonical SCM role source | Application-authoritative under D01; legacy fallback only when unassigned. |
| `users.role` | Legacy role source | Compatibility fallback; conflicts must not silently elevate. |
| `users.is_admin` | Explicit admin capability flag | Boolean cast in model; still subject to business rules. |
| `m_r_f_s.id`, `m_r_f_s.mrf_id`, `s_r_f_s.id`, `s_r_f_s.srf_id` | Internal and human-facing requisition IDs | Stable across revisions; do not use display labels as identity. |
| `m_r_f_s.workflow_state`, `status`, `current_stage` | Canonical and legacy workflow fields | Canonical state is mapped to legacy fields by workflow services. |
| `mrf_approval_history.mrf_id`, `performed_by`, `action` | Approval evidence | Append/audit record; notification is not a substitute. |
| `r_f_q_s.id`, `rfq_id`, `rfq_type`, `mrf_id`, `source_rfq_id` | Legacy/dedicated RFQ identity and linkage | RFQ type and state require migration/schema verification; source references may be nullable. |

## Procurement and money fields

| Table/field family | Meaning | Integrity requirements |
|---|---|---|
| `mrf_items` / `srf_items` line fields | Request description, specifications, quantity, unit and estimates | Preserve concise names separately from long descriptions/specifications. |
| MRF PO fields | PO number, terms, currency, signed document, signature timestamps and workflow markers | Generation, signing, delivery and payment are separate states. |
| `payment_schedules`, `payment_milestones`, `payment_schedule_versions` | Contractual schedule and versioned changes | Preserve original payment terms/currency; Finance AP owns payment execution. |
| `quotations`, `quotation_items`, `rfq_awards` | Supplier pricing, line-level quote and selection evidence | Award does not itself authorize purchasing. |
| `price_comparisons` | Vendor comparison and procurement selection data | Linked to the MRF/PO context; preserve during PO deletion. |

## Vendor and external identifiers

| Field family | Meaning | Safeguard |
|---|---|---|
| `vendors.id`, `vendors.vendor_id` | SCM vendor identity | Existing duplicate rows are preserved; resolver prevents new arbitrary duplicates. |
| `vendor_quickbooks_mappings` | Approved QuickBooks realm/currency/vendor mapping | One approved mapping per SCM vendor/company/currency; no silent replacement. |
| `quickbooks_*` request/import/exclusion fields | Controlled reconciliation workflow | No live write or import without explicit authorization. |
| `scm_transaction_id` | SCM-to-Finance AP stable transaction identity | Used for idempotent package matching and retries. |
| `po_creation_attestations` | Server-side PO creation provenance | Must not be generated retroactively or treated as signing/payment evidence. |

## Documents and audit

`procurement_documents` and logistics `documents`/`attachments` store record ownership, uploader, storage path/URL, type and metadata. Some are polymorphic (`*_type`, `*_id`). A document may be referenced by more than one record; cleanup must verify references after commit. Approval history, audit logs, activities, notification rows and integration events are evidence/audit records with separate retention behavior.

## Status and currency cautions

Status values are not uniform across historical tables. Use canonical workflow services and endpoint contracts rather than comparing display labels. Currency is stored in multiple procurement/payment/vendor contexts; preserve the source currency and require compatible QuickBooks mapping. Do not silently default unsupported/missing currency to NGN.

## Known compatibility risks

- Historical migrations include table renames, repeated constraint repairs and MySQL-specific index changes.
- The repository can contain migrations recorded as executed while a production schema still differs; compare migration history with `SHOW CREATE TABLE`.
- SQLite test schemas may not reproduce MySQL index-byte limits, check constraints or lock behavior.
- Logical references and model relationships do not always imply database foreign keys.
