# Integration Runbook

**Classification:** Integration boundaries are implementation documented; production credentials, callback delivery and pilot approvals remain controlled operational settings.

## Finance AP

SCM builds authenticated packages using the stable SCM transaction identity, package version and idempotency controls. Provenance is server-attested and fail-closed while `FINANCE_AP_PROVENANCE_ACTIVATED_AT` is unset. Do not activate it during deployment. Finance AP must verify package identity, version monotonicity, provenance and repeated-delivery behavior before accepting a production pilot.

Payment schedules may represent advance, milestone or post-delivery terms. Delivery confirmation is not a universal handoff prerequisite; the persisted contractual schedule and Finance AP’s own controls determine payment execution. Historical/offline-payment reconciliation remains separate from genuinely attested new procurement. Never resend packages or create payment requests as a deployment check.

## QuickBooks

OAuth client configuration, tokens, realm/company identity and supplier currency mappings remain secrets or production data. Use `QUICKBOOKS_DRY_RUN=true` and `QUICKBOOKS_WRITES_ENABLED=false` for testing. Validate NGN/USD/GBP/EUR mappings, vendor identity and PO currency before any controlled pilot. Supplier creation and PO writes require explicit approval; a dry run must not create vendors, POs, bills or payment records.

## Email, callbacks and retries

Verify mail transport acceptance separately from inbox delivery. Preserve idempotency keys and package versions across retries. Inspect application logs and integration response bodies without exposing tokens or personal data. Callbacks must be authenticated and replay-safe; exact callback URLs and retry schedules are **Pending confirmation** where not represented in repository code.

## Release checks

- Confirm external endpoints and credentials are present only in the target environment.
- Run mocked or dry-run integration tests in CI.
- Confirm write guards and provenance activation state.
- Verify one read-only health or reconciliation request.
- Do not use live accounting or Finance AP writes as smoke tests.
