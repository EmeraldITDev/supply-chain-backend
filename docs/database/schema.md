# SCM Database Schema

**Classification:** Repository-derived effective schema. This document reconstructs table families from migrations and Eloquent models; it is not an independent production-schema confirmation. Production uses MySQL on cPanel. SQLite is test-only and may not reproduce MySQL constraints, indexes or checks.

## Schema sources and compatibility

The effective schema is the result of the ordered files in `database/migrations/`, not any single create-table migration. Later migrations rename tables, add compatibility columns, relax constraints, add indexes and repair MySQL definitions. The migration table and `SHOW CREATE TABLE` are required before production schema changes. Destructive or uncertain migrations follow DEC-002: backup, approval, recovery plan and post-change verification.

## Domain table inventory

### Identity, authorization and audit

| Tables | Key columns/identifiers | Notes |
|---|---|---|
| `users`, `employees`, `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions`, `personal_access_tokens` | `users.id`, `employee_id`, `vendor_id`, `supply_chain_role`, legacy `role`, `is_admin`, `department`; Spatie pivot keys | Role sources are application-enforced as well as database-backed. |
| `notifications`, `activities`, `audit_logs`, `system_settings` | Notifiable/user IDs, actor IDs, event/action, metadata/settings | Notification/audit payloads are not approval truth by themselves. |

### Requisitions and approvals

| Tables | Key columns/identifiers | Notes |
|---|---|---|
| `m_r_f_s`, `mrf_items`, `mrf_approval_history`, `s_r_f_s`, `srf_items`, `attachments` | MRF/SRF IDs, requester IDs, workflow/status fields, `source_rfq_id`, PO fields, approval actors, polymorphic attachment keys | MRF/SRF names reflect historical migrations; do not infer table names from model class names. |
| `department_codes`, `category_codes`, `id_sequences` | Code/sequence identifiers and formatted request IDs | Formatting is application-assisted and must preserve stable primary IDs. |

### RFQ and quotations

| Tables | Key columns/identifiers | Notes |
|---|---|---|
| `r_f_q_s`, `rfq_items`, `rfq_vendors`, `rfq_item_vendors`, `quotations`, `quotation_items` | RFQ/MRF IDs, vendor IDs, line IDs, quote/status/amount fields, `selected_vendor_id`, `selected_quotation_id` | Legacy RFQ and dedicated multi-line RFQ share some entities but have distinct state/award behavior. |
| `rfq_revisions`, `rfq_awards` | RFQ/actor IDs, award line/vendor/quotation IDs, pricing and approval/audit fields | Award rows are linked logically and by declared foreign keys where migration evidence exists. |

### Vendors and procurement

| Tables | Key columns/identifiers | Notes |
|---|---|---|
| `vendors`, `vendor_registrations`, `vendor_registration_documents`, `vendor_ratings` | Vendor IDs, registration/approval IDs, document IDs, `quickbooks_vendor_id`, identity/contact/profile fields | Existing duplicate vendor rows are preserved; supplier resolution is application-enforced. |
| `procurement_documents`, `price_comparisons`, `po_number_sequences`, `po_terms_templates` | MRF/PO/vendor/user IDs, storage references, comparison/sequence/template fields | PO identity is partly represented on `m_r_f_s`; documents can be shared/referenced. |
| `payment_schedules`, `payment_milestones`, `payment_schedule_versions` | MRF/schedule/milestone IDs, amounts, currency/terms, version/change actor | Monetary meaning belongs to Finance AP after hand-off; preserve original currency. |

### Logistics and fleet

| Tables | Key columns/identifiers | Notes |
|---|---|---|
| `logistics_trips`, `logistics_trip_vendor_submissions`, `logistics_trip_rfqs`, `logistics_vendor_invites` | Trip/vendor/requester IDs, approval/status, submission and invitation identifiers | Vendor participation is separate from SCM supplier approval. |
| `logistics_journeys`, `logistics_trip_comments`, `logistics_accommodation_bookings` | Trip/journey/user IDs, status, comments and booking references | Some relationships are application-enforced. |
| `logistics_vehicles`, `logistics_drivers`, `logistics_vehicle_maintenances`, `logistics_vendor_compliances` | Vehicle/driver/vendor/user IDs, status, maintenance/compliance dates | Vehicle documents use polymorphic storage relations. |
| `logistics_materials`, `logistics_material_movements`, `logistics_material_condition_histories`, `logistics_material_jccs`, `logistics_material_jcc_line_items`, `job_completion_certificates`, `job_completion_certificate_line_items` | Trip/material/vendor/JCC/user IDs, quantities, conditions, approvals | JCC and delivery evidence are operational records, not payment settlement. |
| `logistics_documents`, `logistics_reports`, `logistics_idempotency_keys`, `logistics_notification_events`, `logistics_fleet_notification_dispatches` | Polymorphic document keys, report/event/idempotency IDs, retry timestamps | Idempotency and notification retry behavior is scoped to logistics models. |

### Finance, integrations and reporting

| Tables | Key columns/identifiers | Notes |
|---|---|---|
| `finance_sync_events`, `po_creation_attestations` | MRF/PO, `scm_transaction_id`, provenance/event identity, status and timestamps | Provenance is fail-closed until activation; attestations are not signing/payment evidence. |
| `vendor_quickbooks_mappings`, `quickbooks_vendor_creation_requests`, `quickbooks_supplier_exclusions`, `quickbooks_supplier_import_batches` | SCM vendor, QuickBooks realm/vendor IDs, currency, mapping/request/import/exclusion status, reviewer IDs | Approved currency/realm mapping is authoritative for synchronization. |
| SCM reporting tables and `generated_reports`, `scheduled_reports`, `procurement_reminder_dispatches` | Report IDs, query/period/status, reminder identity/timestamps | Reporting tables are derived/operational and must not replace source workflow records. |
| `cache`, `jobs`, `failed_jobs` | Laravel cache/queue identifiers and payloads | Queue availability and retry behavior depend on deployment configuration. |

## Column and constraint conventions

Core request tables use integer/big-integer primary keys plus human-facing string references. Workflow and status values are implemented through string/enum/check constraints in different migration generations; the current allowed set must be read from the latest migrations and `WorkflowStateService`. Monetary columns generally use fixed decimal precision, but each table and currency field must be checked before calculations. File references are paths/URLs and metadata, not file contents.

Foreign keys, unique indexes, nullable columns and `onDelete` behavior vary by migration and domain. The authoritative production verification is:

```sql
SHOW CREATE TABLE `m_r_f_s`;
SHOW CREATE TABLE `r_f_q_s`;
SHOW CREATE TABLE `vendors`;
SHOW CREATE TABLE `procurement_documents`;
SHOW INDEX FROM `m_r_f_s`;
```

## Production read-only verification

Run in phpMyAdmin against the selected `chjsqrmy_scm` database only after confirming the database name:

```sql
SELECT DATABASE() AS database_name;
SELECT migration, batch FROM migrations ORDER BY id;
SHOW TABLES;
SHOW CREATE TABLE `m_r_f_s`;
SHOW CREATE TABLE `r_f_q_s`;
SHOW CREATE TABLE `mrf_items`;
SHOW CREATE TABLE `vendors`;
SHOW CREATE TABLE `finance_sync_events`;
SHOW CREATE TABLE `po_creation_attestations`;
SHOW INDEX FROM `m_r_f_s`;
SHOW INDEX FROM `r_f_q_s`;
```

These are read-only diagnostics. They do not prove application behavior, authorization, production data quality or migration safety by themselves.
