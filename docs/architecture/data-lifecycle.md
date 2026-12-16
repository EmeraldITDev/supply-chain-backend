# SCM Data Lifecycle

**Classification:** Implementation baseline from models, services, migrations and integration packages. Retention and cross-system ownership items marked pending require platform-owner confirmation.

## Entity flow

```mermaid
flowchart LR
  U[User / requester] --> M[MRF or SRF]
  M --> R[RFQ / quotations]
  R --> P[Purchase order]
  P --> D[Documents and signatures]
  P --> G[Delivery / GRN]
  G --> F[Finance AP hand-off]
  F --> Q[Payment milestones / closure]
  R --> V[Vendor identity and mappings]
  P --> QB[QuickBooks synchronization]
```

Stable identifiers are the internal primary keys plus human-facing MRF/SRF/RFQ/PO references and integration transaction IDs where present. Amendments and retries must retain the authoritative record identity rather than create a new identity implicitly.

## Lifecycle controls

| Area | Verified behavior | Risk/decision |
|---|---|---|
| MRF/SRF creation | Requester, workflow state, approval history and line items are persisted. | Requester eligibility and department policy must remain owner-confirmed. |
| Approval/rejection | State transition and legacy-field synchronization use workflow services; history records the actor and action. | Legacy aliases and committee authority require clarification. |
| RFQ/quotations | Legacy and dedicated multi-line RFQ data have separate tables/workflows linked to approved procurement context. | Award-to-PO gate should remain regression-tested. |
| PO generation/revision | PO data, MRF linkage, vendor/quotation context and documents are updated through services and transaction boundaries. | Exact cross-service transaction coverage should be retained. |
| PO deletion | Database changes are transactional; original documents are preserved on rollback and cleanup is post-commit/reference-aware. | Automatic recovery for failed cleanup is outstanding. |
| Documents | Registry/ownership and storage paths are used by PO document handling. Physical deletion must not precede commit. Formal procurement records, signed/issued POs, quotations, committee reports, transaction documents, revisions and approval history are preserved. | Legal hold is approved future capability; no age-based permanent deletion before a formal corporate retention policy. |
| Delivery/GRN | Delivery confirmation and GRN paths advance operational state only after their own authorization/data checks. | Finance vs operations ownership boundaries require owner confirmation. |
| Finance AP | Signed/eligible SCM packages carry stable transaction identity and provenance where active; Finance AP owns payment processing. | Activation boundary and historical reconciliation policy are owner-controlled. |
| QuickBooks | Supplier mappings are currency/realm-aware; writes remain guarded. | Production write activation remains separately controlled. |

## Transaction and event boundaries

Database operations that change a PO/MRF relationship, approval history or workflow state should share the outer transaction. Post-commit storage cleanup is not part of the database transaction: a cleanup failure must be logged as recoverable without reporting a committed database operation as rolled back. Queued notifications and integrations are downstream effects and must not be used as the commit signal.

## Retention and recovery

No fixed age-based retention period is invented. The Phase 6 policy preserves formal procurement records and allows deletion only for eligible drafts/unused artifacts after dependency checks; cancellation is distinct from deletion. Legal hold is an approved future capability. The current safeguard protects documents during rollback and avoids deleting shared references. A durable cleanup-retry mechanism, orphan reconciliation process and recovery SLA remain an approved future enhancement, subject to the approved 15-minute, 1-hour and 24-hour retry schedule with three retries maximum and an unresolved concurrency check before enablement.

## REG-001 impact example

The PO deletion regression showed that a shared authorization variable could fail before the intended transactional operation. The affected change surface included `MRFWorkflowController`, workflow state fields, approval history, PO documents, RFQ-linked records and vendor relationships. Required evidence is the focused `PoDeletionRegressionTest.php` plus document-preservation tests; production verification is separate from local test execution.

## Cross-system ownership

- SCM owns requisition, approval, supplier onboarding, procurement and signed-PO source records.
- Finance AP owns accounting review, payment requests, milestones and financial completion after authenticated hand-off.
- QuickBooks owns accounting vendor/PO records after guarded synchronization.
- Email/in-app notifications communicate persisted events; they do not own workflow state.

Any change to a shared identifier, vendor relation, document path, workflow state or integration package must review all downstream consumers in `docs/architecture/module-dependency-map.md`.

The repository-derived schema and relationship boundaries are documented in `docs/database/schema.md`, `docs/database/data-dictionary.md` and `docs/database/relationships.md`; API and external side effects are documented in `docs/api/README.md` and `docs/api/integration-contracts.md`.
