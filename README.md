## GABATA – WP Sell Services Extensions

Version 0.2.9 aligns release metadata and CI package naming with the plugin header. Version 0.2.8 adds a Paystack-sourced bank-name dropdown to the administrator-only refund recovery form. It maps the selected bank name to its numeric ID, caches the paginated list for six hours, and disables retries if the bank list cannot be verified. Version 0.2.7 improved the recovery form for Paystack refunds in `needs-attention` status. It validates bank IDs against the complete paginated Paystack Nigerian bank list, preserves safe API rejection diagnostics, and verifies the local status update. Customer bank details are sent to Paystack and are not persisted by the extension.

A separate extension plugin for WP Sell Services 2.1.0. The original WP Sell Services plugin remains untouched.

## Phase roadmap

- **Phase 1:** extension foundation and Paystack hosted checkout (NGN), signed webhook verification, WPSS settlement integration, and asynchronous Paystack refund lifecycle tracking.
- **Phase 2:** end-to-end staging validation, webhook replay/idempotency, failure handling, and refund lifecycle verification (completed on staging; final hardening remains in progress).
- **Phase 3:** Flutterwave, Monnify, and AlatPay integrations.
- **Phase 4:** additional integrations and production hardening.

The current development release is 0.2.9 and remains staging-only pending final code review and production-readiness checks. Pending/processing refunds are not treated as completed; only Paystack's refund.processed webhook completes WPSS reconciliation. Do not enable live payments until the staging checklist passes.

See readme.txt, CHANGELOG.md, and docs/PHASE-1-TESTING.md.
