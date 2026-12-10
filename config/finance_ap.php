<?php

return [
    // Phase 7: MRFs with created_at >= this date use Finance AP; earlier MRFs use internal SCM finance.
    // No feature flag — set once at go-live (FINANCE_AP_CUTOVER_DATE in .env).
    'cutover_date' => env('FINANCE_AP_CUTOVER_DATE'),

    // Server-side PO creation evidence starts only at this explicit boundary.
    'provenance_activation_at' => env('FINANCE_AP_PROVENANCE_ACTIVATED_AT'),

    'base_url' => rtrim((string) env('FINANCE_AP_BASE_URL', 'https://financeap-backend.onrender.com'), '/'),

    'webhook_secret' => env('FINANCE_AP_WEBHOOK_SECRET'),

    'api_key' => env('FINANCE_AP_API_KEY'),

    'integration_inbound_key' => env('FINANCE_AP_INTEGRATION_INBOUND_KEY', env('FINANCE_AP_API_KEY')),

    'enabled' => filter_var(env('FINANCE_AP_INTEGRATION_ENABLED', true), FILTER_VALIDATE_BOOL),

    // Must remain disabled until Finance AP has implemented the draft-preparation event contract.
    'milestone_events_enabled' => filter_var(env('FINANCE_AP_MILESTONE_EVENTS_ENABLED', false), FILTER_VALIDATE_BOOL),

    // Push vendor create/update snapshots to Finance AP (in addition to package header.vendor).
    'vendor_sync_enabled' => filter_var(env('FINANCE_AP_VENDOR_SYNC_ENABLED', true), FILTER_VALIDATE_BOOL),

    'http_timeout' => (int) env('FINANCE_AP_HTTP_TIMEOUT', 30),

    'paths' => [
        'package' => '/api/v1/integrations/scm/packages',
        'package_lookup' => '/api/v1/integrations/scm/packages/{scm_transaction_id}',
        'delta' => '/api/v1/integrations/scm/packages/{scm_transaction_id}/delta',
        'document_refresh' => '/api/v1/integrations/scm/documents/{scm_transaction_id}/{document_id}',
        'vendor_sync' => '/api/v1/integrations/scm/vendors',
    ],

    'webhook' => [
        'signature_header' => 'X-Finance-Ap-Signature',
        'event_id_header' => 'X-Finance-Ap-Event-Id',
    ],
];
