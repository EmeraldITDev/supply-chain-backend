# SCM Master Application Flow

This is the product-level flow map. Backend workflow states and permissions remain authoritative in `docs/governance/workflow-states.md`, `docs/governance/roles-permissions.md` and `docs/governance/notifications.md`. Frontend route and page behavior is documented in the frontend repository.

## Entry and access

```mermaid
flowchart TD
  A[Public landing / legal pages] --> B[Auth]
  B --> C{Authenticated?}
  C -- No --> B
  C -- Yes --> D[Role-aware dashboard]
  D --> E[MRF/SRF]
  D --> F[Procurement/RFQ/PO]
  D --> G[Vendor]
  D --> H[Logistics/Fleet]
  D --> I[Warehouse]
  D --> J[Finance AP/Reports]
  D --> K[Projects/Budget/Settings]
```

Protected deep links preserve the requested path through login where implemented. A page being visible in the frontend does not grant permission; the backend must authorize the action.

## Requisition-to-procurement flow

```mermaid
flowchart LR
  A[Designated requester creates MRF/SRF] --> B[Submit]
  B --> C{Applicable approval path}
  C --> D[Executive/SCD or Chairman approval]
  C --> E[Fast-track special path]
  D --> F[Procurement review]
  E --> F
  F --> G[Department submits RFQ independently]
  G --> H[Procurement review]
  H --> I[Vendor recommendations]
  I --> J[Online, offline or hybrid quotations]
  J --> K[Flexible technical/commercial committee evaluation]
  K --> L[PM or SCD independently confirms recommendation]
  L --> M{Purchase required?}
  M -- No --> N[Sourcing-only completion]
  M -- Yes --> O[Applicable MRF/SRF approval route]
  O --> P[PO generation]
  P --> Q[SCD signature]
  Q --> R[Finance AP hand-off when eligible]
  R --> S{Contractual payment schedule}
  S -- Advance --> T[Advance payment request/reconciliation]
  S -- Milestone --> U[Milestone evidence and payment requests]
  S -- Post-delivery --> V[Delivery/GRN evidence and payment request]
  S --> W[Operational/financial closure]
```

Sourcing-only completion is intentionally separate from purchase-required PO creation. Committee recommendation is not purchasing authority. A fast-track path is a configured exception and must not be generalized into an approval bypass. Finance AP hand-off is not universally blocked on delivery confirmation: advance and milestone contracts follow their persisted contractual schedule, while post-delivery contracts require the applicable delivery/GRN evidence.

## RFQ variants

```mermaid
flowchart TD
  A[Department submits RFQ] --> B[Procurement review]
  B --> C[Vendor recommendations]
  C --> D[Online quotation]
  C --> E[Offline quotation/manual upload]
  D --> F[Flexible committee evaluation]
  E --> F
  F --> G[PM or SCD independent confirmation]
  G --> H{Sourcing-only?}
  H -- Yes --> I[Record recommendation/completion]
  H -- No --> J[Applicable MRF/SRF approval route]
  J --> K[PO generation/signature]
```

Legacy and dedicated RFQ states, tables and routes must remain distinguishable. Departments may submit RFQs independently; procurement review and vendor recommendation precede quotation capture. Flexible Excel import, inline line editing, authorized external supplier selection and manual quotation uploads remain approved requirements where the relevant page/API supports them. No fixed quorum or mandatory non-procurement member is assumed.

## Vendor and supplier flow

1. A supplier may be selected from the SCM directory or represented as an authorized offline-approved supplier.
2. Registration, compliance review, identity resolution and approval are separate from quotation selection.
3. Existing duplicates are not silently merged. Ambiguous identity requires review.
4. QuickBooks mapping is currency/realm-specific and must be approved before synchronization.

## Document and notification flow

Documents are attached to the authoritative record and preserved through approval, revision, issuance and Finance AP hand-off. Draft deletion is dependency-aware. Physical cleanup is post-commit and reference-aware; future bounded automatic recovery is approved but not implemented.

Notifications communicate actionable persisted events. Recipient policies are defined in `docs/governance/notifications.md`; email acceptance is not delivery confirmation.

## Exception and recovery flow

| Exception | Required behavior |
|---|---|
| Unauthorized action | Deny without changing records; show permission-denied state. |
| Invalid state transition | Reject and preserve current state/history. |
| Validation failure | Preserve form context where possible; no partial business write. |
| Database failure | Roll back all writes in the transaction boundary. |
| Storage cleanup failure | Keep committed records, log recoverable cleanup failure, do not report the committed operation as failed. |
| Notification failure | Log/queue according to event policy; workflow truth remains persisted state. |
| Finance AP unavailable | Keep core SCM record accessible; block only dependent financial transition/synchronization. |
| QuickBooks mapping/currency failure | Keep PO and signed documents; return pending mapping/error without creating a vendor. |

## Navigation and page ownership

The frontend owns route-level page behavior, loading/empty/error states, responsive layout and back-navigation context. The backend owns record identity, workflow state, permissions, documents and integration contracts. See frontend `docs/product/navigation-map.md` and backend `docs/product/product-requirements.md` rather than duplicating rules.
