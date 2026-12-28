# Phase 1 — staging test checklist

**Target:** WP Sell Services 2.1.0, PHP 8.1+, WordPress 6.9+  
**Gateway:** Paystack hosted checkout, NGN only  
**Release:** 0.1.0 (development; not approved for live payments)

## Before testing

- Use a staging site and Paystack test credentials only.
- Confirm WP Sell Services 2.1.0 is active.
- Confirm the Paystack option is saved and Test mode is selected.
- Configure the displayed callback URL in Paystack and subscribe to charge.success and the refund lifecycle events (refund.pending, refund.processing, refund.needs-attention, refund.failed, refund.processed).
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
| Amount or currency mismatch | WPSS refuses settlement and the extension requests a full Paystack refund |
| Payment reference belonging to another buyer | WPSS refuses settlement; extension does not refund another buyer's transaction |
| Full refund through WPSS | Paystack accepts a full refund request; WPSS reports the accepted request |
| Partial refund through WPSS | Paystack accepts only the requested amount; it cannot exceed the verified original charge |
| refund.processed webhook | Original transaction is resolved and the processed refund is reconciled through WPSS |
| refund.failed / refund.needs-attention | Event is acknowledged and an error is written to the WPSS log for administrator follow-up |
| Test secret blanked in settings | Previously saved secret remains stored |

## Refund lifecycle note

Paystack refunds are asynchronous. An API response with pending or processing means the refund request was accepted; it does not prove the customer's bank has completed the refund. A later refund.processed event is used to reconcile the completed refund in WPSS. A refund.failed or refund.needs-attention event requires administrator follow-up. Do not treat an accepted refund request as proof that funds have reached the customer.

## Current limitations / release gates

- Only NGN is enabled in this first integration slice.
- Paystack test and live refund flows have not yet been exercised against GABATA staging.
- Refund failures and needs-attention states are logged; a fully automated recovery workflow for those exceptional states remains a hardening item.
- The plugin has not passed the full end-to-end refund, amount/currency mismatch, webhook replay, or concurrency tests. Do not enable live payments until those tests pass.

## Automated checks

- PHP syntax checks on the plugin bootstrap and gateway class.
- Gateway interface compatibility smoke test against the WPSS 2.1.0 public contract.
