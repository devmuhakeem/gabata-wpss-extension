## 0.2.10
- Add read-only Paystack callback diagnostics for the effective Home URL, Site URL, current request host, URL constants, permalink mode, callback source, and generated callback URL.
- Keep callback generation delegated to the WP Sell Services callback helper when available; do not hardcode a domain, change WordPress URLs, or alter webhook routing.
- Document portable per-site callback configuration and clarify that production/live-mode verification remains a separate release gate.

## 0.2.9
- Align plugin header, stable tag, project documentation, and CI installable-package naming.
- Derive the ZIP filename and uploaded artifact name from the plugin header version instead of a stale hard-coded version.
- Add smoke checks for plugin/readme version consistency, version-driven package workflow, and terminal refund-state ordering.
- Prevent delayed `refund.failed` events from downgrading a locally processed refund; a later `refund.processed` event can still resolve a prior failed state.
- Update staging verification notes to reflect the completed v0.2.8 refund recovery and reconciliation tests.

## 0.2.8
- Replace manual bank-ID entry with a bank-name dropdown populated from the active Paystack Test/Live Nigerian bank list; the selected option submits its matching numeric ID.
- Fetch all reported pages (up to 100 records per page), cache the list for six hours per environment, and fail closed if the list is unavailable, invalid, empty, or exceeds the safe page cap.
- Keep server-side bank-ID validation, existing-refund-only retry safeguards, and non-persistence of customer account details.
- Extend contract smoke checks for the dropdown and cached bank-list method.

## 0.2.7
- Fix Nigerian bank ID validation to request up to 100 banks per page and inspect all pages reported by Paystack, rather than checking only the default first 50.
- Fail closed with a distinct notice if the bank list is incomplete or cannot be retrieved; no refund retry is sent in those cases.
- Extend smoke checks for paginated bank-list validation.

## 0.2.6
- Validate the submitted bank ID against Paystack's Nigerian bank list before sending customer details to the retry endpoint.
- Preserve Paystack's safe API rejection message and HTTP status when a retry is rejected and the existing refund remains in needs-attention.
- Verify the locally persisted refund status after the retry response; report uncertain persistence instead of implying success.
- Keep uncertain network outcomes locked against duplicate retry submissions; customer account details are not stored or logged.
- Extend contract smoke checks for bank validation and retry diagnostics.

## 0.2.5
- Correct PHP namespace escaping in the recovery-notice smoke test.
- Display needs-attention recovery outcomes using a one-time, user-specific WordPress admin notice instead of relying on the dashboard widget being rendered.
- Show the safe recovery result message, including why a retry was not submitted or why its outcome remains uncertain.
- Redact 10-digit sequences and expire notice data after five minutes; submitted account and bank details are not stored.
- Extend contract smoke checks for global notice registration and transient-based result handling.

## 0.2.4
- Fix Paystack refund webhook matching by accepting the merchant-supplied refund identifier from `data.reference` when `data.refund_reference` is null or absent. This allows processed refund events to reconcile against the exact stored refund attempt.
- Add a regression smoke check for the Paystack webhook field mapping.

# Changelog

## 0.2.3
- Add administrator-only recovery for Paystack `needs-attention` refunds using the existing Paystack refund ID.
- Protect recovery with capability checks and a per-refund nonce.
- Send customer bank details directly to Paystack without storing them; hold uncertain retries in a duplicate-prevention state.
- Add dashboard recovery form and update release/testing documentation.


## 0.2.2 — Refund webhook reconciliation hardening

- Refund webhooks are matched by refund reference or Paystack refund ID, constrained by transaction and amount.
- Identifier-free events are accepted only when exactly one stored refund attempt matches; ambiguous events are left unresolved.
- Unknown supplied identifiers no longer fall back to weaker transaction-and-amount matching.
- WPSS reconciliation now requires the persisted refund attempt to be in `processed` state; unmatched events do not change WPSS orders.
- Added automated smoke coverage for ambiguous matching, unique matching, unknown identifiers, and persisted status.


## 0.2.1 — Admin refund visibility

- Added a GABATA Paystack Refunds dashboard widget for administrators.
- Displays unresolved refund amount, WPSS order ID when available, status, test/live environment, and last update.
- Pending and processing refunds remain visible; needs-attention and failed refunds are highlighted for follow-up.
- Processed refunds disappear from the unresolved list after webhook reconciliation.


## 0.2.0 — Asynchronous refund lifecycle correction

- Added a dedicated database table for persistent Paystack refund attempts, references, environment, amount, and lifecycle status.
- Pending and processing refund requests no longer return success to WP Sell Services; orders are not marked refunded until Paystack confirms completion.
- Added transaction-level locking and active-refund checks to prevent duplicate refund submissions from repeated admin retries.
- Added recovery by the unique Paystack refund reference when a create-refund request has an uncertain HTTP outcome.
- Reconciles only `refund.processed` as a completed refund through WP Sell Services' existing rail-refund workflow.
- Tracks pending, processing, failed, and needs-attention lifecycle events.
- Accepts Paystack's `reversed` transaction status when verifying a processed refund or a later partial refund.
- Updated the webhook setup instructions to include all refund lifecycle events.

## 0.1.0 — Phase 1 development baseline

- Added standalone extension plugin bootstrap.
- Added WP Sell Services gateway registration through wpss_payment_gateways.
- Added Paystack hosted checkout initialization, standard WPSS browser-checkout AJAX handling, and server-side verification.
- Added test/live secret-key settings with blank-secret preservation.
- Added signed webhook handling and WPSS idempotent settlement integration.
- Added full and partial Paystack refund requests after independently verifying the original successful transaction.
- Added automatic full-refund requests when a verified payment cannot be settled to a valid WPSS checkout, using WPSS's unsettled-transaction lock and a stable Paystack refund reference.
- Added handling for Paystack refund lifecycle webhooks; processed refunds are reconciled through WPSS's gateway-refund event.
- Limited initial currency support to NGN.
- Added a WP Sell Services 2.1.0 gateway contract smoke test.
- Documented staging test requirements and known limitations.
