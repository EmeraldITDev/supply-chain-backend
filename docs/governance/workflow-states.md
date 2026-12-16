# SCM Workflow States

**Classification:** State names and mappings are implementation verified from `WorkflowStateService`, `WorkflowStateMapper`, workflow controllers and RFQ request controllers. Business authority for some transitions remains pending confirmation.

## MRF / PO canonical path

```mermaid
stateDiagram-v2
  MRF_CREATED --> PARALLEL_FIRST_APPROVAL
  PARALLEL_FIRST_APPROVAL --> SUPPLY_CHAIN_DIRECTOR_APPROVED
  PARALLEL_FIRST_APPROVAL --> EXECUTIVE_APPROVED
  SUPPLY_CHAIN_DIRECTOR_APPROVED --> PROCUREMENT_REVIEW
  EXECUTIVE_APPROVED --> PROCUREMENT_REVIEW
  PROCUREMENT_REVIEW --> PROCUREMENT_APPROVED
  PROCUREMENT_APPROVED --> RFQ_ISSUED
  RFQ_ISSUED --> QUOTATIONS_RECEIVED
  QUOTATIONS_RECEIVED --> QUOTATIONS_EVALUATED
  QUOTATIONS_EVALUATED --> PO_GENERATED
  PO_GENERATED --> PO_SIGNED
  PO_SIGNED --> DELIVERY_CONFIRMATION_PENDING
  DELIVERY_CONFIRMATION_PENDING --> DELIVERY_CONFIRMATION_COMPLETE
  DELIVERY_CONFIRMATION_COMPLETE --> FINANCE_HANDOFF_PENDING
  FINANCE_HANDOFF_PENDING --> FINANCE_IN_REVIEW
  FINANCE_IN_REVIEW --> MILESTONE_PAYMENT_IN_PROGRESS
  MILESTONE_PAYMENT_IN_PROGRESS --> FINANCE_IN_REVIEW
  FINANCE_IN_REVIEW --> FINANCIALLY_COMPLETE
  FINANCIALLY_COMPLETE --> OPERATIONALLY_COMPLETE
  OPERATIONALLY_COMPLETE --> CLOSED
```

The implementation also supports `pending_revision`, `pending_scd_signature`, legacy executive/chairman paths, `payment_processed`, GRN states and rejection states. Transition validity is enforced by `WorkflowStateService`; endpoint-specific role checks remain authoritative.

## Canonical-to-legacy mapping

| Canonical state | Legacy status/current-stage representation |
|---|---|
| `mrf_created` | `pending` / `pending` |
| `parallel_first_approval` | `pending` / `parallel_first_approval` |
| `supply_chain_director_review` | `supply_chain` / `supply_chain_director_review` |
| `executive_review` | `executive_review` / `executive_review` |
| `procurement_review` | `procurement_review` / `procurement` |
| `vendor_selected` | `vendor_selected` / `supply_chain_review` |
| `invoice_approved` | `pending_po_upload` / `procurement` |
| `po_generated` | `awaiting_scd_signature` / `procurement_review` |
| `pending_scd_signature` | `pending_scd_signature` / `supply_chain` |
| `po_signed` | `signed` / `finance` |
| `delivery_confirmation_pending` | `delivery_confirmation` / `procurement` |
| `finance_handoff_pending`, `finance_in_review`, payment states | `finance` / `finance` |
| `closed` | `completed` / `completed` |

## Independent workflows

### SRF

SRF uses its own `current_stage`, approval history and controller paths. Verified stages include supply-chain-director review, procurement hand-off and PO-related progression. Exact owner authority for every legacy SRF alias is **Pending confirmation**; do not infer it from MRF states.

### Legacy RFQ and multi-line RFQ

```mermaid
flowchart LR
  A[Approved MRF/SRF context] --> B[Legacy RFQ workflow]
  A --> C[Dedicated multi-line RFQ request]
  B --> D[Quotation / vendor selection]
  C --> E[pending_review]
  E --> F[issued]
  F --> G[awarding]
  G --> H[awarded or po_created]
```

Legacy RFQ evidence includes `supply_chain_review`, `Awarded`, `Approved`, `Rejected`, open/closed and quotation `Pending`/`submitted` values. Dedicated multi-line RFQ request evidence includes `pending_review`, `issued`, `awarding`, `awarded`, `po_created` and `cancelled`. They share procurement dependencies but do not share a single state contract.

### PO lifecycle

Draft creation/revision, generation, SCD signing, delivery confirmation, Finance AP hand-off, payment milestones and closure are separate gates. A PO being generated does not mean signed; signed does not mean paid; financial completion does not mean operational closure until the configured readiness gate passes.

## Recovery and rejection

Rejection and revision are persisted in workflow/approval history and must retain the stable record identifier. Failed writes must roll back together within the applicable transaction. Notification delivery failure must not silently become approval evidence. Missing cross-system payment data must block only the dependent transition, not prevent authorised retrieval of core procurement details.

## Transition review requirements

Any state change must be reviewed against `WorkflowStateService::$validTransitions`, role gates, legacy-field mapping, approval history, documents, notifications and Finance AP/QuickBooks eligibility. Unknown legacy aliases and committee/evaluation authority are owner questions, not implementation assumptions.
