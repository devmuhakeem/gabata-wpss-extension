# Changelog

## 0.1.0 — Phase 1 development baseline

- Added standalone extension plugin bootstrap.
- Added WP Sell Services gateway registration through wpss_payment_gateways.
- Added Paystack hosted checkout initialization, standard WPSS browser-checkout AJAX handling, and server-side verification.
- Added test/live secret-key settings with blank-secret preservation.
- Added signed webhook handling and WPSS idempotent settlement integration.
- Added full and partial Paystack refund requests after independently verifying the original successful transaction.
- Added automatic full-refund requests when a verified payment cannot be settled to a valid WPSS checkout, using WPSS's unsettled-transaction lock and a stable Paystack refund reference.
- Added handling for Paystack refund lifecycle webhooks; processed refunds are reconciled through WPSS's gateway-refund event.
- Refund requests are asynchronous. Pending/processing means Paystack accepted the request, not that the customer's bank has completed the refund. Failed or needs-attention states are logged for administrator follow-up.
- Limited initial currency support to NGN.
- Added a WP Sell Services 2.1.0 gateway contract smoke test.
- Documented staging test requirements and known limitations.
