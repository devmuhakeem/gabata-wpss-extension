## GABATA – WP Sell Services Extensions

**Current version: 0.2.10**

Version 0.2.10 adds read-only Paystack callback diagnostics. The settings screen displays the effective WordPress Home URL and Site URL, current request host, URL-constant status, permalink mode, callback source, and generated callback URL, with warnings for configuration mismatches. Callback generation continues to use the WP Sell Services callback helper when available. No website domain is hardcoded, WordPress URLs are not changed, and webhook routing is not overridden.

Earlier releases added persistent refund lifecycle tracking, duplicate-submission safeguards, administrator recovery for Paystack `needs-attention` refunds, and a Paystack-sourced Nigerian bank selector with paginated validation. Customer bank account details required for recovery are sent to Paystack and are not persisted by the extension.

A separate extension plugin for WP Sell Services 2.1.0. The original WP Sell Services plugin remains untouched.

## Phase roadmap

- **Phase 1:** extension foundation and Paystack hosted checkout (NGN), signed webhook verification, WPSS settlement integration, and asynchronous Paystack refund lifecycle tracking.
- **Phase 2:** staging validation, webhook replay/idempotency, failure handling, refund recovery, and callback diagnostics. The documented staging scenarios and automated checks have passed; production configuration and controlled live-mode verification remain separate release gates.
- **Phase 3:** Flutterwave, Monnify, and AlatPay integrations.
- **Phase 4:** additional integrations and production hardening.

## Release status

Version 0.2.10 is the current development release. It has passed repository CI checks and the documented staging validation in `docs/PHASE-1-TESTING.md`. This does **not** mean production deployment is authorized or that live-mode verification has been completed. Before enabling live payments, the site administrator must review the production environment, configure the matching Paystack webhook URL and event subscriptions, verify live credentials securely, and complete a controlled production-readiness checklist with a current backup and rollback plan.

Paystack refunds are asynchronous: pending/processing does not mean refunded. Only Paystack's verified `refund.processed` webhook completes WPSS refund reconciliation.

## Portability and callback configuration

The extension does not contain a GABATA-specific callback domain. It obtains the callback URL from the installed site's WP Sell Services callback helper, which uses that site's WordPress URL and routing configuration. The read-only diagnostics help administrators confirm the effective values and identify mismatches. Each website must configure the corresponding generated callback URL and required webhook events in its own Paystack dashboard.

See `readme.txt`, `CHANGELOG.md`, and `docs/PHASE-1-TESTING.md`.
