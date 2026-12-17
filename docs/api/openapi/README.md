# OpenAPI Specifications

The maintained logistics contract is `../../openapi/logistics-v1.yaml`. It documents the Logistics V1 subset and should be updated alongside any logistics route/controller contract change.

The broader SCM API currently has route/controller contracts without one complete generated OpenAPI document. Do not copy guessed payloads into a new specification. Add machine-readable paths only after confirming request validation, resources, status codes, authorization and side effects from implementation and tests.

**Validation status:** OpenAPI syntax validation depends on an available validator. No dependency is installed by Phase 7.
