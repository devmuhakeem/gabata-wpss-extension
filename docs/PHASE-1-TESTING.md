## v0.2.8 bank-name selector
- Open a needs-attention refund in Test mode and confirm the recovery form shows a bank-name dropdown populated from Paystack's Test Nigerian bank list.
- Confirm selecting a bank submits its matching numeric ID; no manual bank-ID field should be present.
- Confirm the list is cached per environment and that an unavailable/incomplete list disables the retry control with a clear notice.
- Confirm the customer account number is still submitted only to Paystack and is not saved or logged.
- Confirm the existing refund is retried only once and normal webhook reconciliation remains unchanged.

## v0.2.7 paginated bank-list validation
- Confirm the validator requests `perPage=100` and follows Paystack's reported `meta.pageCount` pages.
- Confirm a bank on a later page is accepted, while an unknown ID is rejected without sending a refund retry.
- Confirm bank-list API errors and incomplete pagination fail closed; no customer account details are sent.

## v0.2.7 needs-attention recovery diagnostics
- Confirm the bank ID is checked against Paystack's Nigerian bank list before a retry request is sent.
- Submit a deliberately unknown numeric bank ID in a controlled test and confirm the form reports that the ID was not found; confirm no retry request was sent and the refund remains needs-attention.
- With a valid bank ID, verify that the retry result reports Paystack's actual safe API rejection message and HTTP status when the request is rejected.
- If Paystack accepts the retry, confirm the local status is updated to pending or processing and re-read from the database before success is reported.
- If the POST outcome is uncertain, confirm the extension checks the same Paystack refund ID and does not send a second retry.
- Confirm no customer account number or bank details appear in logs, notices, or the extension database.

## v0.2.4 regression test: Paystack refund reference field
- Confirm the Paystack `refund.processed` payload includes `data.reference` and may set `data.refund_reference` to `null`.
- Confirm the webhook handler uses `data.reference` as the exact local refund reference when `refund_reference` is empty.
- Confirm matching remains constrained by transaction reference, amount, and environment; no weak fallback is used when an explicit identifier is supplied.
- After deployment, replay the same delivered `refund.processed` event only if needed for reconciliation; confirm the exact local refund attempt becomes `processed`, the WPSS order is refunded once, and the widget clears.

# Phase 1 — staging test checklist

**Target:** WP Sell Services 2.1.0, PHP 8.1+  
**Gateway:** Paystack hosted checkout, NGN only  
**Release:** 0.2.7 (recovery diagnostics; staging verification required)

## Before testing

- Use a staging site and Paystack test credentials only.
- Confirm WP Sell Services 2.1.0 is active.
- Confirm the Paystack option is saved and Test mode is selected.
- Confirm the extension has created its `gabata_paystack_refunds` table.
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
| Duplicate charge.success webhook | WPSS settlement remains idempotent; no duplicate order |
| Amount or currency mismatch | WPSS refuses settlement and the extension requests a full Paystack refund |
| Payment reference belonging to another buyer | WPSS refuses settlement; extension does not refund another buyer's transaction |
| Full refund accepted as pending | WPSS does not mark the order refunded; refund attempt is stored as pending |
| Partial refund accepted as pending | WPSS does not mark the order refunded; only the requested amount is tracked |
| Retry while refund is pending/processing | No second Paystack refund request is created |
| refund.pending / refund.processing webhook | Stored refund state is updated; order remains not refunded |
| refund.processed webhook | Original transaction is verified; WPSS records the refund and reverses vendor earnings exactly once |
| Duplicate refund.processed webhook | No duplicate refund amount or vendor-earnings reversal |
| refund.failed webhook | Attempt becomes retryable; order is not marked refunded |
| refund.needs-attention webhook | Attempt is held for administrator follow-up; no duplicate refund is submitted |
| Administrator resolves needs-attention refund | Existing Paystack refund ID is retried with customer-provided bank details; details are not stored; order remains unchanged until `refund.processed` |
| Uncertain create-refund HTTP response | Extension checks the saved unique reference before any retry; no duplicate request |
| Test secret blanked in settings | Previously saved secret remains stored |

## Refund lifecycle behavior

Paystack refunds are asynchronous. A response with `pending` or `processing` means the request was accepted, not completed. The extension records the attempt and returns a non-success result to WP Sell Services so its order and vendor ledger are not finalized prematurely. The `refund.processed` webhook is the completion signal and is reconciled through WP Sell Services' existing `wpss_gateway_refund_received` workflow. A `refund.failed` event makes a controlled retry possible; `refund.needs-attention` requires administrator action and must not be retried as a new refund. An uncertain network response remains locked against duplicate submission until it can be reconciled.

## Current limitations / release gates

- Only NGN is enabled in this first integration slice.
- The v0.2.1 asynchronous refund lifecycle was exercised successfully on GABATA staging with a test payment: the pending refund appeared in the admin dashboard, WPSS stayed unchanged while pending, and the processed webhook reconciled the refund and cleared the widget. The v0.2.2 reconciliation hardening changes have not yet been deployed to staging.
- The v0.2.3 recovery form is administrator-only and nonce-protected. Customer bank details are sent directly to Paystack and are not persisted. Uncertain retry outcomes remain locked as `retrying`; staging verification is required.
- v0.2.2's ambiguous-webhook matching safeguards have automated smoke coverage but still require staging verification with real Paystack test webhooks.
- Amount/currency mismatch, duplicate/out-of-order webhook replay, partial-refund sequencing, needs-attention recovery, and concurrency tests remain release gates. Do not enable live payments until those tests pass.

## Automated checks

- PHP syntax checks on the plugin bootstrap, gateway, refund store, refund-admin class, and contract smoke test.
- Refund reconciliation smoke checks cover unique and ambiguous fallback matching, unknown explicit identifiers, and persisted status.
- Gateway interface compatibility smoke test against the WPSS 2.1.0 public contract.
