# Phase 1 — staging test checklist

**Target:** WP Sell Services 2.1.0, PHP 8.1+, WordPress 6.9+  
**Gateway:** Paystack hosted checkout, NGN only  
**Release:** 0.1.0 (development; not approved for live payments)

## Before testing

- Use a staging site and Paystack test credentials only.
- Confirm WP Sell Services 2.1.0 is active.
- Confirm the Paystack option is saved and Test mode is selected.
- Configure the displayed callback URL in Paystack and subscribe to charge.success.
- Keep a database backup and browser/network logs for each test.

## Required cases

| Case | Expected result |
|---|---|
| Extension activated without WP Sell Services | Admin warning; no fatal error |
| Extension activated with WP Sell Services 2.1.0 | Paystack appears in the payment method registry |
| Gateway disabled | Paystack cannot be selected |
| Missing test secret | Gateway remains unavailable; no API call |
| NGN browser checkout | Standard WPSS checkout AJAX handler creates a Paystack hosted authorization URL and redirects the buyer |
| NGN REST checkout | Server creates a Paystack hosted authorization URL |
| Unsupported currency | Checkout initialization is refused before contacting Paystack |
| Successful transaction | Server verifies the reference with Paystack and WPSS settles the original server-priced intent |
| Browser return without successful charge | No order is marked paid |
| Forged webhook signature | HTTP 401; no settlement |
| Valid charge.success webhook | Server independently verifies transaction, then invokes WPSS settlement |
| Duplicate webhook | WPSS settlement remains idempotent; no duplicate order |
| Amount or currency mismatch | WPSS settlement rejects the transaction |
| Payment reference belonging to another buyer | WPSS refuses settlement |
| Test secret blanked in settings | Previously saved secret remains stored |
| Refund requested through WPSS | Explicit unsupported response; no false success |

## Current limitations / release gates

- Only NGN is enabled in this first integration slice.
- Refund creation and refund-webhook reconciliation are not implemented.
- Paystack test and live credentials have not been exercised against GABATA staging from this development environment.
- The plugin has not passed a real end-to-end staging payment, webhook replay, or concurrency test. Do not enable live payments until those tests pass.

## Automated checks

- PHP syntax checks on the plugin bootstrap and gateway class.
- Gateway interface compatibility smoke test against the WPSS 2.1.0 public contract.
