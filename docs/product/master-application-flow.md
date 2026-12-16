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
  F --> G[RFQ / quotations / evaluation]
  G --> H{Purchase required?}
  H -- No --> I[Sourcing-only completion]
  H -- Yes --> J[Applicable MRF/SRF gate]
  J --> K[PO generation]
  K --> L[SCD signature]
  L --> M[Delivery verification]
  M --> N[Finance AP hand-off]
  N --> O[Payment/reconciliation]
  O --> P[Operational/financial closure]
```

Sourcing-only completion is intentionally separate from purchase-required PO creation. Committee recommendation is not purchasing authority. A fast-track path is a configured exception and must not be generalized into an approval bypass.

## RFQ variants

```mermaid
flowchart TD
  A[Approved procurement context] --> B[Legacy RFQ]
  A --> C[Dedicated multi-line RFQ]
  B --> D[Vendor quotations]
  C --> E[Line-level assignments and quotations]
  D --> F[Evaluation / selection]
  E --> F
  F --> G{Sourcing-only?}
  G -- Yes --> H[Record recommendation/completion]
  G -- No --> I[Return to applicable MRF/SRF purchase gate]
  I --> J[PO]
```

Legacy and dedicated RFQ states, tables and routes must remain distinguishable. The dedicated committee policy is flexible: online, offline and hybrid evaluation are supported; no fixed quorum or mandatory non-procurement member is assumed.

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
