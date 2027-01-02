=== GABATA – WP Sell Services Extensions ===
Contributors: gabata
Tags: wp-sell-services, paystack, flutterwave, payments
Requires at least: 6.9
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.3.0
License: GPL-2.0-or-later

A separate add-on for WP Sell Services 2.1.0. Adds Paystack and Flutterwave V4 hosted payment integrations through the public wpss_payment_gateways filter. It does not modify WP Sell Services core.

== Requirements ==
* WordPress 6.9 or compatible.
* PHP 8.1 or newer.
* WP Sell Services 2.1.0 or compatible.
* Paystack merchant account and API keys.\n* Flutterwave V4 merchant account with environment-specific Client ID, Client Secret, and webhook secret hash.

== Initial Paystack scope ==
* NGN transactions only.
* Hosted Paystack checkout from the standard WPSS browser checkout and REST intent flow.
* Test and live secret-key settings.
* Server-side transaction verification before WPSS settlement.
* HMAC-SHA512 webhook signature validation.
* WPSS CheckoutIntentService::settle_from_metadata() for idempotent, amount/currency/buyer-checked settlement.
* Full and partial refund requests are tracked persistently. Pending/processing requests do not mark WPSS orders refunded; only the refund.processed webhook completes the order refund.

== Setup ==
1. Activate WP Sell Services 2.1.0.
2. Upload and activate this extension.
3. Open WP Sell Services → Settings → Payments and configure Paystack and/or Flutterwave V4.\n4. For Flutterwave, start with V4 sandbox credentials and register the displayed V4 webhook URL in the matching sandbox environment.
5. Start with Test mode and a Paystack test secret key or Flutterwave V4 sandbox credentials.
6. Add the displayed webhook URL in Paystack and subscribe to charge.success and refund.pending, refund.processing, refund.needs-attention, refund.failed, and refund.processed. For Flutterwave, use the V4 webhook signature configuration.
7. Complete docs/PHASE-1-TESTING.md before switching to live credentials.

== Security notes ==
* Secret keys are stored in a WordPress option and are never printed back into the settings form.
* Blank secret fields preserve the saved key.
* Payment metadata originates from the server-priced WPSS checkout intent.
* A browser return is not proof of payment; the plugin verifies the transaction directly with Paystack.
* Webhooks require a valid Paystack HMAC-SHA512 signature.
* Refund references and statuses are stored in a dedicated extension-owned table to prevent duplicate refund submissions.
* Refund webhooks use exact refund identifiers where available. Identifier-free events are matched only when one stored attempt uniquely matches the transaction and amount; ambiguous events do not change WPSS orders and require administrator review.

== Refund recovery notices ==
* Recovery results are displayed through WordPress admin notices, independently of dashboard-widget visibility.
* Only a short-lived, user-specific sanitized result message is retained. Customer account details are not stored in the notice.

== Needs-attention recovery safeguards ==
* The submitted bank ID is checked against all pages of Paystack's Nigerian bank list (up to 100 records per page) before the retry request is sent.
* Paystack API rejection messages and HTTP status are retained for the administrator when the existing refund remains unresolved.
* The locally stored status is re-read after a retry response; an unconfirmed database update is reported as requiring review.
* Uncertain network outcomes remain locked to prevent duplicate retry requests. Customer account details are not stored or logged.

== v0.2.8 refund bank selector ==
* The needs-attention recovery form loads the current environment's Nigerian banks from Paystack and displays bank names in a dropdown, submitting the corresponding numeric ID.
* The bank list is cached for six hours and follows Paystack pagination. If the list cannot be retrieved or is incomplete, the recovery retry control is withheld; administrators must not guess a bank ID.
* The customer account number is not stored or logged. The selected bank ID continues to be validated server-side before the existing refund is retried.

== v0.2.9 release hardening ==
* Align release metadata and installable ZIP naming with the plugin header version.
* Make CI derive the artifact name from the plugin version to prevent stale, hard-coded package labels.
* Protect processed refunds from delayed failed webhook events while allowing a later processed event to resolve an earlier failed state.
* Update the staging verification record and release checklist after the completed v0.2.8 refund lifecycle tests.

== v0.2.10 callback diagnostics ==
* The Paystack settings screen displays read-only diagnostics for the effective WordPress Home URL and Site URL, current request host, WP_HOME/WP_SITEURL constant status, permalink mode, callback source, and generated callback URL.
* Callback generation uses the WP Sell Services callback helper when available. The extension does not hardcode a website domain, change WordPress URL settings, or override webhook routing.
* Each installation must configure the generated callback URL and required webhook events in that website's own Paystack dashboard.
* Diagnostics are informational. Mapped domains, reverse proxies, and multisite configurations should be checked against the site's intended public URL.

== Release readiness ==
* Version 0.2.10 has passed repository automated checks and documented staging validation.
* Production deployment and live-mode use are separate decisions. Confirm the production site's URL configuration, matching Paystack webhook, live credentials, backup, rollback plan, and controlled verification before enabling live payments.


== Flutterwave V4 ==
* Uses Flutterwave V4 OAuth 2.0 Client ID and Client Secret credentials; V3 Secret Key authentication and V3 endpoints are not used.
* Uses the V4 Orchestration Direct Charge endpoint to create a hosted redirect checkout session. GABATA does not collect or store card details.
* Sandbox API base: https://developersandbox-api.flutterwave.com/ . Production API base: https://f4bexperience.flutterwave.com/ .
* OAuth access tokens are cached server-side and refreshed before their ten-minute expiry.
* V4 charge records are fetched and verified server-side before WPSS settlement. Redirect and webhook payloads alone are never treated as proof of payment.
* V4 webhooks are validated using the Flutterwave-Signature HMAC-SHA256 header and the environment-specific webhook secret hash.
* Refund requests use the V4 refunds endpoint, an idempotency key, and a persistent GABATA refund ledger. WPSS is updated only after the provider reports a final successful refund state.
* The Encryption Key is stored as an optional environment-specific setting for future direct-card capabilities. It is not required by the hosted redirect flow currently implemented.
* The gateway starts disabled and in sandbox mode. Live credentials must only be enabled after staging validation and explicit administrator configuration.

== v0.3.0 development status ==
* Flutterwave V4 implementation is under staging validation. Do not use this development build for production payments until the documented staging tests pass.
* Paystack remains the previously validated gateway and its implementation is unchanged by the Flutterwave V4 branch.
