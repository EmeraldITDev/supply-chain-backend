# SCM Database Relationships

**Classification:** Repository-derived relationship map. Solid connections are declared foreign keys where verified; dashed connections are model/application or external logical references.

```mermaid
erDiagram
  USERS ||--o{ MRFS : requests
  USERS ||--o{ SRFS : requests
  MRFS ||--o{ MRF_ITEMS : contains
  SRFS ||--o{ SRF_ITEMS : contains
  MRFS ||--o{ MRF_APPROVAL_HISTORY : records
  USERS ||--o{ MRF_APPROVAL_HISTORY : performs
  MRFS ||--o{ RFQS : sources
  RFQS ||--o{ RFQ_ITEMS : contains
  RFQS }o--o{ VENDORS : invites
  RFQ_ITEMS }o--o{ VENDORS : assigns
  RFQS ||--o{ QUOTATIONS : receives
  QUOTATIONS ||--o{ QUOTATION_ITEMS : contains
  RFQ_ITEMS ||--o{ QUOTATION_ITEMS : prices
  RFQ_AWARDS }o--|| RFQS : awards
  RFQ_AWARDS }o--|| VENDORS : selects
  MRFS }o--|| VENDORS : selects
  VENDORS ||--o{ VENDOR_REGISTRATIONS : has
  VENDORS ||--o{ VENDOR_QUICKBOOKS_MAPPINGS : maps
  MRFS ||--o{ PROCUREMENT_DOCUMENTS : owns
  MRFS ||--o| PAYMENT_SCHEDULES : schedules
  PAYMENT_SCHEDULES ||--o{ PAYMENT_MILESTONES : contains
  PAYMENT_SCHEDULES ||--o{ PAYMENT_SCHEDULE_VERSIONS : versions
  MRFS ||--o{ FINANCE_SYNC_EVENTS : synchronizes
  MRFS ||--o{ PO_CREATION_ATTESTATIONS : attests
```

## Domain relationship notes

- **Users and authorization:** user IDs are referenced throughout approvals, uploads, reminders, reports and integration approvals. Role/permission resolution is partly application-enforced.
- **MRF/SRF:** line items, approval history, documents and payment schedules are dependent records. MRF PO fields are not necessarily a separate `purchase_orders` table.
- **RFQ:** legacy and dedicated RFQ paths share vendor/quotation concepts but have distinct workflow and award structures. `rfq_item_vendors` supports line-level assignment.
- **Vendors:** vendor registration, quotations, ratings, logistics submissions and QuickBooks mappings reference the SCM vendor. Existing duplicates are not merged.
- **Documents:** procurement and logistics document models include polymorphic ownership or attachment relationships. Shared references prohibit indiscriminate physical deletion.
- **Logistics:** trips own journeys, materials, reports, vendor submissions, RFQs, accommodation and JCC records; vehicles/drivers/vendors/users are related by explicit or application-level references.
- **Finance AP/QuickBooks:** `scm_transaction_id`, external realm/vendor IDs and integration event rows are logical external identifiers, not foreign keys to another database.
- **Projects/budgets:** current associations and tables are documented only where present; future budget enforcement tables are not depicted.

## Delete/cascade behavior

The exact `onDelete` action is migration-specific and must be read from the latest effective schema. Application services add eligibility and dependency checks before deleting drafts or artifacts. Cancellation is a state change, not a row deletion. The PO deletion safeguard uses transactional database changes and post-commit, reference-aware storage cleanup.

## Production confirmation queries

```sql
SELECT TABLE_NAME, COLUMN_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION;

SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
```

These queries are read-only and show database-enforced relationships/indexes only; they do not reveal application-enforced authorization or polymorphic references completely.
