# SCM Integration Contracts

**Classification:** Existing implementation and approved safeguards. External production behavior and credential configuration are not verified here.

## Finance AP

### Ownership

SCM owns requisitions, supplier selection, procurement approvals, PO identity, contractual terms, delivery verification and procurement documents. Finance AP owns payment requests, payment classification, financial approvals, settlements, outstanding balances and reconciliation. SCM must not declare a PO paid without verified Finance AP information.

### Contract identity and authentication

Authenticated integration routes use `finance_ap.integration` middleware and stable `scm_transaction_id` values. SCM package builders include the PO/procurement identity, current package structure, payment terms/payment plan where populated, documents and provenance when eligible. Finance AP matches existing cases by transaction identity and applies idempotency/version safeguards.

### Provenance

`po_creation_attestations` records server-side procurement creation provenance. The activation boundary is configured by `FINANCE_AP_PROVENANCE_ACTIVATED_AT`; the approved timestamp is `2026-12-14T16:00:00+01:00`, but production enforcement and relationship to the actual SCM integration configuration require explicit verification. While unset, provenance remains fail-closed. Attestation does not imply signing, approval for payment or absence of external payment.

Historical POs, manual backfills, replays and failed creations must not receive retroactive attestations without verified evidence. Repeated packages preserve transaction identity and use version/idempotency safeguards. Offline payments must be reconciled before further payment requests against affected balances.

### Synchronization effects

PO signing and eligibility may trigger package transmission/jobs and notifications. Finance AP/payment status callbacks update SCM workflow/integration state according to authenticated webhook handling. Integration failure must not corrupt core SCM records; retry and duplicate prevention are service-specific and must be audited before replay.

### Read-only production verification

```sql
SELECT migration, batch FROM migrations
WHERE migration LIKE '%attestation%' OR migration LIKE '%finance%'
ORDER BY id;
SHOW CREATE TABLE `po_creation_attestations`;
SHOW CREATE TABLE `finance_sync_events`;
```

### Unresolved/conditional items

Exact headers, signing secret names, complete payload/resource schema, callback retry contract and production activation value are intentionally not reproduced. Confirm against the deployed configuration and integration tests without exposing credentials.

## QuickBooks

SCM is the supplier/procurement master; QuickBooks is the accounting company. Approved `vendor_quickbooks_mappings` are currency- and realm-specific. A PO sync must verify supplier mapping, realm, vendor currency, supported PO currency, signed/eligible PO and write guards before any external write.

`QUICKBOOKS_DRY_RUN=true` and `QUICKBOOKS_WRITES_ENABLED=false` must prevent vendor/PO/bill writes. No automatic vendor creation, duplicate merging or unapproved bill/payment request is allowed. Reconciliation, import, mapping approval and vendor-creation preparation are controlled SCM workflows; live vendor creation remains explicitly approved and staged only.

External QuickBooks IDs, `CurrencyRef`, realm/company ID, idempotency and mapping status are integration identifiers, not SCM foreign keys. OAuth/token refresh is reused by the existing services; credentials are never documented.

## Storage and email

Storage references are persisted in procurement/logistics document records. Physical cleanup occurs only after successful database commit and must verify shared references. Future bounded cleanup recovery is approved but not implemented.

Email is a downstream transport. Approved recipient/deduplication policies are in `docs/governance/notifications.md`; transport acceptance is not inbox delivery. Queued notifications and retry dispatches must not become workflow evidence.

## Change checklist

Any integration change must preserve stable IDs, authentication, authorization, idempotency, versioning, original currency/terms, documents, audit events, retry behavior, dry-run/write guards and historical-record protections. Validate with isolated mocks/tests; never use production credentials or send live writes during documentation or development work.
