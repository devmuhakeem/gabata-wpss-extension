<?php
/**
 * Flutterwave gateway implementation for WP Sell Services 2.1.0.
 * Intentionally not registered by the extension bootstrap until refund
 * reconciliation and the full automated test suite are complete.
 *
 * @package GABATA\WPSS\Gateways
 */
declare(strict_types=1);
namespace GABATA\WPSS\Gateways;

use WPSellServices\Checkout\CheckoutIntent;
use WPSellServices\Checkout\CheckoutIntentService;
use WPSellServices\Integrations\Gateways\AbstractPaymentGateway;
use WP_Error;
use WP_REST_Response;

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-gabata-flutterwave-refund-store.php';

final class FlutterwaveGateway extends AbstractPaymentGateway {
    private const ID = 'flutterwave';
    private const OPTION = 'wpss_flutterwave_settings';
    private const API = 'https://api.flutterwave.com/v3/';
    private array $settings;
    private int $pending_refund_order_id = 0;

    public function __construct() {
        $value = get_option(self::OPTION, array());
        $this->settings = is_array($value) ? $value : array();
    }

    public function get_id(): string { return self::ID; }
    public function get_name(): string { return __('Flutterwave', 'gabata-wpss-extensions'); }
    public function get_description(): string { return __('Pay securely through Flutterwave hosted checkout.', 'gabata-wpss-extensions'); }
    public function is_enabled(): bool { return !empty($this->settings['enabled']) && '' !== $this->secret_key() && '' !== $this->webhook_secret_hash(); }
    public function is_test_mode(): bool { return !empty($this->settings['test_mode']); }
    public function supports_currency(string $currency): bool { return 'NGN' === strtoupper($currency); }

    public function init(): void {
        FlutterwaveRefundStore::maybe_install();
        add_action('admin_init', array($this, 'register_settings'));
        add_action('wpss_gateway_settings_flutterwave', array($this, 'render_settings_fields'));
        add_filter('wpss_pre_process_gateway_refund', array($this, 'capture_refund_order_context'), 1, 4);
        add_action('wpss_order_refund_processed', array($this, 'record_wpss_refund_order'), 10, 3);
        add_action('wpss_payment_callback_flutterwave', array($this, 'handle_webhook_callback'));
        add_action('template_redirect', array($this, 'handle_return'), 1);
    }

    public function get_settings_fields(): array {
        return array(
            'enabled' => array('type' => 'checkbox', 'label' => __('Enable Flutterwave', 'gabata-wpss-extensions')),
            'test_mode' => array('type' => 'checkbox', 'label' => __('Test mode', 'gabata-wpss-extensions')),
            'test_secret_key' => array('type' => 'password', 'label' => __('Test secret key', 'gabata-wpss-extensions')),
            'live_secret_key' => array('type' => 'password', 'label' => __('Live secret key', 'gabata-wpss-extensions')),
            'test_webhook_secret_hash' => array('type' => 'password', 'label' => __('Test webhook secret hash', 'gabata-wpss-extensions')),
            'live_webhook_secret_hash' => array('type' => 'password', 'label' => __('Live webhook secret hash', 'gabata-wpss-extensions')),
        );
    }

    public function register_settings(): void {
        register_setting(self::OPTION, self::OPTION, array(
            'type' => 'array',
            'default' => array(),
            'sanitize_callback' => array($this, 'sanitize_settings'),
        ));
    }

    /** Render Flutterwave fields inside the WPSS Payments settings card. */
    public function render_settings_fields(): void {
        $fields = $this->get_settings_fields();
        echo '<table class="form-table">';
        $this->render_settings_rows(self::OPTION, $this->settings, $fields);
        echo '</table>';
    }

    public function sanitize_settings($input): array {
        $input = is_array($input) ? $input : array();
        $old = get_option(self::OPTION, array());
        $old = is_array($old) ? $old : array();
        $out = array('enabled' => empty($input['enabled']) ? 0 : 1, 'test_mode' => empty($input['test_mode']) ? 0 : 1);
        foreach (array('test_secret_key', 'live_secret_key', 'test_webhook_secret_hash', 'live_webhook_secret_hash') as $key) {
            $candidate = trim((string)($input[$key] ?? ''));
            $out[$key] = '' !== $candidate ? sanitize_text_field(wp_unslash($candidate)) : (string)($old[$key] ?? '');
        }
        return $out;
    }

    public function create_payment(float $amount, string $currency, array $metadata = array()): array {
        if (!$this->supports_currency($currency) || $amount <= 0) {
            return array('success' => false, 'error' => __('Flutterwave currently requires a positive NGN payment.', 'gabata-wpss-extensions'));
        }
        $customer = get_userdata((int)($metadata['customer_id'] ?? 0));
        if (!$customer || !is_email($customer->user_email)) {
            return array('success' => false, 'error' => __('A valid WPSS customer email is required.', 'gabata-wpss-extensions'));
        }
        $reference = 'gabata_fw_' . strtolower(wp_generate_uuid4());
        $wpss_metadata = $metadata;
        $wpss_metadata['amount'] = number_format($amount, 2, '.', '');
        $wpss_metadata['merchant_reference'] = $reference;
        $payload = array(
            'tx_ref' => $reference,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'NGN',
            'redirect_url' => add_query_arg('wpss_flutterwave_return', $reference, home_url('/')),
            'customer' => array('email' => $customer->user_email, 'name' => $customer->display_name),
            'meta' => array('integration' => 'gabata-wpss-extensions', 'wpss' => $wpss_metadata),
            'customizations' => array('title' => get_bloginfo('name'), 'description' => __('WP Sell Services payment', 'gabata-wpss-extensions')),
        );
        $response = $this->api_request('payments', $payload);
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = $response['data'] ?? array();
        if ('success' !== strtolower((string)($response['status'] ?? '')) || empty($data['link'])) {
            return array('success' => false, 'error' => __('Flutterwave did not return a valid hosted checkout link.', 'gabata-wpss-extensions'));
        }
        return array('success' => true, 'id' => $reference, 'authorization_url' => esc_url_raw((string)$data['link']));
    }

    /**
     * Verify by Flutterwave's numeric transaction ID. Never settle from the
     * browser redirect or webhook payload alone.
     */
    public function process_payment(string $payment_id): array {
        $payment_id = trim($payment_id);
        if ('' === $payment_id || !ctype_digit($payment_id) || (int)$payment_id <= 0) {
            return array('success' => false, 'error' => __('Invalid Flutterwave transaction ID.', 'gabata-wpss-extensions'));
        }
        $response = $this->api_request('transactions/' . rawurlencode($payment_id) . '/verify', array(), 'GET');
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = $response['data'] ?? array();
        $meta = $data['meta']['wpss'] ?? array();
        $amount = (float)($data['amount'] ?? 0);
        $expected = (float)($meta['amount'] ?? 0);
        if ('success' !== strtolower((string)($response['status'] ?? ''))
            || 'successful' !== strtolower((string)($data['status'] ?? ''))
            || !is_array($meta)
            || (int)($meta['customer_id'] ?? 0) <= 0
            || !preg_match('/^gabata_fw_[a-f0-9-]{36}$/i', (string)($data['tx_ref'] ?? ''))
            || !hash_equals((string)($meta['merchant_reference'] ?? ''), (string)($data['tx_ref'] ?? ''))
            || 'NGN' !== strtoupper((string)($data['currency'] ?? ''))
            || $amount <= 0
            || $expected <= 0
            || $amount + 0.00001 < $expected
            || !ctype_digit((string)($data['id'] ?? ''))
            || !hash_equals($payment_id, (string)$data['id'])) {
            return array('success' => false, 'error' => __('Flutterwave verification did not match the transaction ID, successful status, NGN currency, amount, and WPSS customer metadata.', 'gabata-wpss-extensions'));
        }
        return array(
            'success' => true,
            'transaction_id' => (string)$data['id'],
            'transaction_reference' => (string)$data['tx_ref'],
            // Flutterwave's flw_ref identifies the original payment in refund
            // records; preserve it separately from the merchant tx_ref.
            'flw_ref' => (string)($data['flw_ref'] ?? ''),
            'amount' => $amount,
            'currency' => 'NGN',
            'metadata' => $meta,
        );
    }

    /**
     * Fetch and validate a refund against the original verified payment.
     * Flutterwave's generic "completed" means initiated/pending disbursement,
     * not that the customer has received the funds.
     */
    public function verify_refund(string $refund_id, string $transaction_id, string $transaction_reference, int $amount_minor): array {
        if ('' === $refund_id || !ctype_digit($refund_id) || (int)$refund_id <= 0
            || '' === $transaction_id || !ctype_digit($transaction_id)
            || '' === $transaction_reference || $amount_minor <= 0) {
            return array('success' => false, 'error' => __('Invalid Flutterwave refund identity.', 'gabata-wpss-extensions'));
        }
        $response = $this->api_request('refunds/' . rawurlencode($refund_id), array(), 'GET');
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $returned_id = (string)($data['id'] ?? '');
        $returned_transaction_id = (string)($data['transaction_id'] ?? $data['tx_id'] ?? '');
        $returned_reference = (string)($data['flw_ref'] ?? $data['FlwRef'] ?? '');
        $returned_amount = (float)($data['amount_refunded'] ?? $data['AmountRefunded'] ?? 0);
        $returned_minor = (int)round($returned_amount * 100);
        if (!ctype_digit($returned_id) || !hash_equals($refund_id, $returned_id)
            || !ctype_digit($returned_transaction_id) || !hash_equals($transaction_id, $returned_transaction_id)
            || '' === $returned_reference || !hash_equals($transaction_reference, $returned_reference)
            || $returned_minor !== $amount_minor) {
            return array('success' => false, 'error' => __('Flutterwave refund details did not match the stored refund ID, original transaction, reference and amount.', 'gabata-wpss-extensions'));
        }
        $provider_status = strtolower((string)($data['status'] ?? ''));
        $status = $this->normalize_refund_status($provider_status);
        if ('unknown' === $status) {
            return array('success' => false, 'status' => 'needs-attention', 'error' => __('Flutterwave returned an unrecognized refund status. The refund remains unresolved.', 'gabata-wpss-extensions'));
        }
        return array(
            'success' => true,
            'refund_id' => $returned_id,
            'transaction_id' => $returned_transaction_id,
            'transaction_reference' => $returned_reference,
            'amount_minor' => $returned_minor,
            'provider_status' => $provider_status,
            'status' => $status,
        );
    }

    private function normalize_refund_status(string $status): string {
        $status = strtolower(trim($status));
        if ('completed-offline' === $status) {
            // Offline handling is not independently verifiable through the
            // provider's refund rail; require administrator reconciliation.
            return 'needs-attention';
        }
        if (in_array($status, array('completed-bank-transfer', 'completed-momo', 'completed-mpgs', 'completed-preauth'), true)) {
            return 'processed';
        }
        if (in_array($status, array('completed', 'processing', 'pending-momo', 'pending-bank-transfer', 'pending-mpgs', 'pending'), true)) {
            return 'processing';
        }
        if (in_array($status, array('failed', 'rejected', 'cancelled', 'canceled'), true)) {
            return 'failed';
        }
        return 'unknown';
    }

    /**
     * Capture the WPSS order before its gateway refund call. This filter is
     * observational only and never short-circuits WPSS.
     */
    public function capture_refund_order_context($handled, $order, $amount = null, $is_partial = false) {
        if (is_object($order)
            && self::ID === (string)($order->payment_method ?? '')
            && (int)($order->id ?? 0) > 0
            && '' !== (string)($order->transaction_id ?? '')) {
            $this->pending_refund_order_id = (int)$order->id;
        }
        return $handled;
    }

    /** Bind the local refund attempt to the WPSS order after its gateway call. */
    public function record_wpss_refund_order($order_id, $refund_result, $order): void {
        $this->pending_refund_order_id = 0;
        if (!is_array($refund_result) || !is_object($order)
            || self::ID !== (string)($order->payment_method ?? '')
            || (int)($order_id ?? 0) <= 0) return;
        $reference = (string)($refund_result['refund_id'] ?? $refund_result['refund_reference'] ?? '');
        if ('' === $reference) return;
        FlutterwaveRefundStore::bind_wpss_order(
            $reference,
            $this->is_test_mode() ? 'test' : 'live',
            (int)$order_id
        );
    }

    /**
     * Submit one refund only after reconciling the provider ledger with WPSS.
     * Flutterwave's generic "completed" status is pending disbursement, not a
     * completed customer refund; WPSS is updated only by a verified final event.
     */
    public function process_refund(string $transaction_id, ?float $amount = null, string $reason = ''): array {
        $environment = $this->is_test_mode() ? 'test' : 'live';
        $wpss_order_id = $this->pending_refund_order_id;
        $this->pending_refund_order_id = 0;
        if ('' === $transaction_id || !ctype_digit($transaction_id) || (int)$transaction_id <= 0) {
            return array('success' => false, 'error' => __('Invalid Flutterwave transaction ID.', 'gabata-wpss-extensions'));
        }
        if (!FlutterwaveRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            return array('success' => false, 'status' => 'processing', 'error' => __('Another refund operation is already being processed for this Flutterwave transaction. Wait for reconciliation; do not retry.', 'gabata-wpss-extensions'));
        }
        try {
            $verified = $this->process_payment($transaction_id);
            if (empty($verified['success']) || '' === (string)($verified['flw_ref'] ?? '')) {
                return array('success' => false, 'error' => (string)($verified['error'] ?? __('The original Flutterwave payment reference could not be verified. No refund was submitted.', 'gabata-wpss-extensions')));
            }
            $original_minor = (int)round((float)$verified['amount'] * 100);
            $processed_minor = FlutterwaveRefundStore::processed_total_minor($transaction_id, $environment);
            $wp_recorded_minor = $this->get_wpss_recorded_refund_minor($transaction_id);
            if (null === $processed_minor || null === $wp_recorded_minor || $processed_minor !== $wp_recorded_minor) {
                return array('success' => false, 'status' => 'reconciliation-pending', 'error' => __('The GABATA refund ledger and WP Sell Services refund total could not be reconciled. No refund was submitted.', 'gabata-wpss-extensions'));
            }
            $active = FlutterwaveRefundStore::find_active($transaction_id, $environment);
            if (false === $active) {
                return array('success' => false, 'status' => 'reconciliation-pending', 'error' => __('GABATA could not check for an existing Flutterwave refund. No new request was submitted.', 'gabata-wpss-extensions'));
            }
            if (is_array($active)) {
                return array('success' => false, 'status' => (string)$active['status'], 'refund_id' => (string)$active['refund_reference'], 'error' => __('A Flutterwave refund is already unresolved for this transaction. Reconcile it before submitting another request.', 'gabata-wpss-extensions'));
            }
            $refund_minor = null === $amount ? ($original_minor - $processed_minor) : (int)round($amount * 100);
            if ($original_minor <= 0 || $refund_minor <= 0 || ($processed_minor + $refund_minor) > $original_minor) {
                return array('success' => false, 'error' => __('Refund amount must be positive and cannot exceed the remaining verified transaction balance.', 'gabata-wpss-extensions'));
            }
            // Flutterwave's refund API enforces a NGN 100 minimum.
            if ($refund_minor < 10000) {
                return array('success' => false, 'error' => __('Flutterwave refunds must be at least NGN 100. No refund request was submitted.', 'gabata-wpss-extensions'));
            }
            $reference = 'gabata_fw_refund_' . strtolower(wp_generate_uuid4());
            if (!FlutterwaveRefundStore::create(array(
                'transaction_id' => $transaction_id,
                'transaction_reference' => (string)$verified['transaction_reference'],
                'flutterwave_ref' => (string)$verified['flw_ref'],
                'refund_reference' => $reference,
                'wpss_order_id' => $wpss_order_id,
                'amount_minor' => $refund_minor,
                'environment' => $environment,
            ))) {
                return array('success' => false, 'error' => __('Could not save the refund attempt safely. No Flutterwave refund request was sent.', 'gabata-wpss-extensions'));
            }
            $reason = substr(sanitize_text_field($reason), 0, 255);
            $payload = array('amount' => number_format($refund_minor / 100, 2, '.', ''));
            if ('' !== $reason) $payload['comments'] = $reason;
            $response = $this->api_request('transactions/' . rawurlencode($transaction_id) . '/refund', $payload);
            if (is_wp_error($response)) {
                // The provider may have accepted the POST before the connection failed.
                // Keep the attempt active; never blindly submit a second refund.
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => sprintf(__('Flutterwave did not confirm the refund response (%s). The attempt is held to prevent duplicate submission; reconcile it in Flutterwave before retrying.', 'gabata-wpss-extensions'), $response->get_error_message()));
            }
            $data = is_array($response['data'] ?? null) ? $response['data'] : array();
            $provider_id = (string)($data['id'] ?? '');
            $returned_tx_id = (string)($data['tx_id'] ?? $data['transaction_id'] ?? '');
            $returned_flw_ref = (string)($data['flw_ref'] ?? '');
            $returned_amount = (float)($data['amount_refunded'] ?? $data['AmountRefunded'] ?? 0);
            $returned_minor = (int)round($returned_amount * 100);
            if ('success' !== strtolower((string)($response['status'] ?? ''))
                || '' === $provider_id || !ctype_digit($provider_id)
                || !hash_equals($transaction_id, $returned_tx_id)
                || '' === $returned_flw_ref || !hash_equals((string)$verified['flw_ref'], $returned_flw_ref)
                || $returned_minor !== $refund_minor) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => __('Flutterwave returned refund details that did not match the stored transaction, original payment reference and amount. The attempt remains held for review.', 'gabata-wpss-extensions'));
            }
            $provider_status = strtolower((string)($data['status'] ?? ''));
            $status = $this->normalize_refund_status($provider_status);
            if ('unknown' === $status || !FlutterwaveRefundStore::update($reference, $environment, $status, $provider_id, $returned_flw_ref)) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => __('Flutterwave returned an unknown refund status or GABATA could not persist it. The attempt remains held for review.', 'gabata-wpss-extensions'));
            }
            $stored = FlutterwaveRefundStore::find_by_reference($reference, $environment);
            if (!is_array($stored) || (string)$stored['status'] !== $status) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => __('GABATA could not confirm the saved Flutterwave refund status. The attempt remains held for review.', 'gabata-wpss-extensions'));
            }
            if ('processed' === $status) {
                return array('success' => true, 'manual' => false, 'refund_id' => $reference, 'refund_reference' => $reference, 'transaction_id' => $transaction_id, 'status' => 'processed', 'amount' => $refund_minor / 100, 'currency' => 'NGN');
            }
            $message = 'failed' === $status
                ? __('Flutterwave reports that the refund failed. WP Sell Services has not been marked refunded.', 'gabata-wpss-extensions')
                : __('Flutterwave accepted the refund request, but it is not finally paid out. WP Sell Services will only be updated after final refund confirmation.', 'gabata-wpss-extensions');
            return array('success' => false, 'manual' => false, 'status' => $status, 'refund_id' => $reference, 'refund_reference' => $reference, 'error' => $message);
        } finally {
            FlutterwaveRefundStore::release_transaction_lock($transaction_id, $environment);
        }
    }

    public function handle_webhook(array $payload): array {
        $event = strtolower((string)($payload['event'] ?? ''));
        $data = $payload['data'] ?? array();
        if (!is_array($data)) return array('success' => false, 'error' => __('Flutterwave webhook payload is invalid.', 'gabata-wpss-extensions'));
        if (false !== strpos($event, 'refund') || isset($data['AmountRefunded']) || isset($data['amount_refunded'])) {
            return $this->handle_refund_webhook($data);
        }
        $id = (string)($data['id'] ?? '');
        if ('' === $id) return array('success' => false, 'error' => __('Flutterwave webhook did not include a transaction ID.', 'gabata-wpss-extensions'));
        $verified = $this->process_payment($id);
        if (empty($verified['success'])) return $verified;
        return $this->settle_verified_payment($verified);
    }

    private function handle_refund_webhook(array $data): array {
        $environment = $this->is_test_mode() ? 'test' : 'live';
        $refund_id = sanitize_text_field((string)($data['id'] ?? ''));
        if ('' === $refund_id || !ctype_digit($refund_id)) {
            return array('success' => false, 'error' => __('Flutterwave refund webhook is missing its refund ID.', 'gabata-wpss-extensions'));
        }
        $stored = FlutterwaveRefundStore::find_by_provider_id($refund_id, $environment);
        if (false === $stored) {
            return array('success' => false, 'retryable' => true, 'error' => __('GABATA could not query the local Flutterwave refund ledger. Retry this webhook.', 'gabata-wpss-extensions'));
        }
        if (null === $stored) {
            $event_tx = sanitize_text_field((string)($data['TransactionId'] ?? $data['transaction_id'] ?? $data['tx_id'] ?? ''));
            $event_flw_ref = sanitize_text_field((string)($data['FlwRef'] ?? $data['flw_ref'] ?? ''));
            $event_amount = (float)($data['AmountRefunded'] ?? $data['amount_refunded'] ?? 0);
            $event_minor = (int)round($event_amount * 100);
            if ('' !== $event_tx && '' !== $event_flw_ref && $event_minor > 0) {
                $stored = FlutterwaveRefundStore::find_unbound_attempt($event_tx, $environment, $event_flw_ref, $event_minor);
                if (false === $stored) {
                    return array('success' => false, 'retryable' => true, 'error' => __('GABATA could not query unbound Flutterwave refund attempts. Retry this webhook.', 'gabata-wpss-extensions'));
                }
            }
        }
        if (!is_array($stored)) {
            return array('success' => false, 'retryable' => true, 'error' => __('No unique local Flutterwave refund attempt matched this webhook. WP Sell Services was not changed.', 'gabata-wpss-extensions'));
        }
        $transaction_id = (string)$stored['transaction_id'];
        if (!FlutterwaveRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            return array('success' => false, 'retryable' => true, 'error' => __('The Flutterwave refund is currently being reconciled. Retry this webhook.', 'gabata-wpss-extensions'));
        }
        try {
            $expected_amount = (int)$stored['amount_minor'];
            $event_amount = (float)($data['AmountRefunded'] ?? $data['amount_refunded'] ?? 0);
            $event_minor = (int)round($event_amount * 100);
            $event_tx = (string)($data['TransactionId'] ?? $data['transaction_id'] ?? $data['tx_id'] ?? '');
            $event_flw_ref = (string)($data['FlwRef'] ?? $data['flw_ref'] ?? '');
            if ($event_minor !== $expected_amount || !hash_equals($transaction_id, $event_tx)
                || '' === $event_flw_ref || !hash_equals((string)$stored['flutterwave_ref'], $event_flw_ref)) {
                return array('success' => false, 'error' => __('Flutterwave refund webhook did not match the stored amount, original transaction and Flutterwave reference.', 'gabata-wpss-extensions'));
            }
            $verified = $this->verify_refund(
                $refund_id,
                $transaction_id,
                (string)$stored['flutterwave_ref'],
                $expected_amount
            );
            if (empty($verified['success'])) return $verified;
            $status = (string)$verified['status'];
            if (!FlutterwaveRefundStore::update(
                (string)$stored['refund_reference'],
                $environment,
                $status,
                $refund_id,
                (string)$stored['flutterwave_ref']
            )) {
                return array('success' => false, 'retryable' => true, 'error' => __('Verified Flutterwave refund status could not be persisted. Retry this webhook.', 'gabata-wpss-extensions'));
            }
            if ('processed' !== $status) {
                return array('success' => true, 'message' => sprintf(__('Flutterwave refund status is %s; WP Sell Services has not been marked refunded.', 'gabata-wpss-extensions'), $status));
            }
            $context = array('refund_id' => (string)$stored['refund_reference'], 'currency' => 'NGN');
            if ((int)$stored['wpss_order_id'] > 0) $context['order_id'] = (int)$stored['wpss_order_id'];
            if (!$this->dispatch_wpss_refund_received($transaction_id, $expected_amount / 100, $context)) {
                return array('success' => false, 'retryable' => true, 'error' => __('Flutterwave confirmed the refund, but WP Sell Services order reconciliation was deferred. Retry this webhook.', 'gabata-wpss-extensions'));
            }
            return array('success' => true, 'message' => __('Flutterwave refund was verified and reconciled with WP Sell Services.', 'gabata-wpss-extensions'));
        } finally {
            FlutterwaveRefundStore::release_transaction_lock($transaction_id, $environment);
        }
    }

    private function dispatch_wpss_refund_received(string $transaction_id, float $amount, array $context): bool {
        $class = '\\WPSellServices\\Services\\OrderService';
        if (!class_exists($class) || !method_exists($class, 'acquire_refund_lock') || !method_exists($class, 'release_refund_lock')) return false;
        global $wpdb;
        $order_ids = array();
        if ((int)($context['order_id'] ?? 0) > 0) {
            $order_ids = array((int)$context['order_id']);
        } else {
            $table = $wpdb->prefix . 'wpss_orders';
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table || !empty($wpdb->last_error)) return false;
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id FROM {$table} WHERE transaction_id = %s AND payment_method = %s ORDER BY id ASC",
                $transaction_id, self::ID
            ), ARRAY_A);
            if (!is_array($rows) || !empty($wpdb->last_error)) return false;
            foreach ($rows as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id <= 0) return false;
                $order_ids[] = $id;
            }
        }
        if (empty($order_ids)) {
            wpss_log('Flutterwave refund event did not match a WPSS order. Reconciliation was deferred.', 'warning');
            return false;
        }
        $locked = array();
        try {
            foreach ($order_ids as $id) {
                if (!$class::acquire_refund_lock($id)) return false;
                $locked[] = $id;
            }
            do_action('wpss_gateway_refund_received', self::ID, $transaction_id, $amount, $context);
            return true;
        } catch (\Throwable $e) {
            wpss_log('Flutterwave refund reconciliation could not acquire or dispatch WPSS refund locks: ' . $e->getMessage(), 'error');
            return false;
        } finally {
            foreach (array_reverse($locked) as $id) $class::release_refund_lock($id);
        }
    }

    public function rest_create_intent(CheckoutIntent $intent, array $request) {
        $result = $this->create_payment($intent->amount, $intent->currency, $intent->metadata);
        if (empty($result['success'])) return new WP_Error('flutterwave_initialize_failed', $result['error'] ?? __('Could not start Flutterwave checkout.', 'gabata-wpss-extensions'), array('status' => 400));
        return new WP_REST_Response(array('gateway' => self::ID, 'reference' => $result['id'], 'authorization_url' => $result['authorization_url']), 201);
    }

    public function rest_confirm_payment(array $params) {
        $raw_id = $params['payment_id'] ?? '';
        if (!is_string($raw_id)) return new WP_Error('flutterwave_invalid_payment_id', __('Invalid Flutterwave transaction ID.', 'gabata-wpss-extensions'), array('status' => 400));
        $verified = $this->process_payment(sanitize_text_field($raw_id));
        if (empty($verified['success'])) return new WP_Error('flutterwave_verification_failed', $verified['error'] ?? __('Could not verify Flutterwave payment.', 'gabata-wpss-extensions'), array('status' => 400));
        if ((int)$verified['metadata']['customer_id'] !== get_current_user_id()) {
            return new WP_Error('flutterwave_payment_not_yours', __('This payment does not belong to the current customer.', 'gabata-wpss-extensions'), array('status' => 403));
        }
        $result = $this->settle_verified_payment($verified);
        if (empty($result['success'])) return new WP_Error('flutterwave_settlement_failed', $result['error'] ?? __('Payment settlement is pending.', 'gabata-wpss-extensions'), array('status' => 409));
        return new WP_REST_Response(array('gateway' => self::ID, 'order_id' => (int)($result['order_id'] ?? 0), 'status' => 'paid'));
    }

    private function settle_verified_payment(array $verified): array {
        $meta = (array)($verified['metadata'] ?? array());
        return (new CheckoutIntentService())->settle_from_metadata(
            self::ID,
            (string)$verified['transaction_id'],
            (float)$verified['amount'],
            (string)$verified['currency'],
            $meta,
            (int)($meta['customer_id'] ?? 0)
        );
    }

    public function handle_webhook_callback(): void {
        $raw = file_get_contents('php://input');
        $provided = (string)($_SERVER['HTTP_VERIF_HASH'] ?? '');
        $expected = $this->webhook_secret_hash();
        if (!is_string($raw) || '' === $expected || '' === $provided || !hash_equals($expected, $provided)) {
            status_header(401); exit;
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) { status_header(400); exit; }
        $result = $this->handle_webhook($payload);
        status_header(!empty($result['success']) || !empty($result['ignored']) ? 200 : 500);
        exit;
    }

    public function handle_return(): void {
        if (!isset($_GET['wpss_flutterwave_return'])) return;
        $raw = $_GET['transaction_id'] ?? '';
        if (!is_string($raw)) { wp_safe_redirect(home_url('/')); exit; }
        $verified = $this->process_payment(sanitize_text_field(wp_unslash($raw)));
        if (!empty($verified['success'])
            && hash_equals(sanitize_text_field(wp_unslash((string)$_GET['wpss_flutterwave_return'])), (string)$verified['transaction_reference'])
            && (int)($verified['metadata']['customer_id'] ?? 0) === get_current_user_id()
            && is_user_logged_in()) {
            $this->settle_verified_payment($verified);
        }
        $url = function_exists('wpss_get_dashboard_url') ? wpss_get_dashboard_url('orders') : home_url('/');
        wp_safe_redirect($url);
        exit;
    }

    public function get_settings_card(): ?array {
        return array('title' => $this->get_name(), 'description' => $this->get_description(), 'option_group' => self::OPTION, 'order' => 40, 'test_mode' => $this->is_test_mode());
    }

    public function render_payment_form(float $amount, string $currency, int $order_id): string {
        if (!$this->is_enabled() || !$this->supports_currency($currency)) return '';
        return '<div class="wpss-flutterwave-payment"><p>' . esc_html__('You will be redirected to Flutterwave to complete your payment securely.', 'gabata-wpss-extensions') . '</p></div>';
    }

    /** Sum the WPSS refund ledger for every order attached to this charge. */
    private function get_wpss_recorded_refund_minor(string $transaction_id): ?int {
        global $wpdb;
        $table = $wpdb->prefix . 'wpss_orders';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table || !empty($wpdb->last_error)) {
            return null;
        }
        $amount = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(refunded_amount), 0) FROM {$table}
             WHERE transaction_id = %s AND payment_method = %s",
            $transaction_id,
            self::ID
        ));
        if (null === $amount || !empty($wpdb->last_error)) {
            return null;
        }
        return (int)round((float)$amount * 100);
    }

    private function secret_key(): string {
        $field = $this->is_test_mode() ? 'test_secret_key' : 'live_secret_key';
        return trim((string)($this->settings[$field] ?? ''));
    }

    private function webhook_secret_hash(): string {
        $field = $this->is_test_mode() ? 'test_webhook_secret_hash' : 'live_webhook_secret_hash';
        return trim((string)($this->settings[$field] ?? ''));
    }

    private function api_request(string $endpoint, array $body = array(), string $method = 'POST') {
        $key = $this->secret_key();
        if ('' === $key) return new WP_Error('flutterwave_missing_secret', __('Flutterwave secret key is not configured.', 'gabata-wpss-extensions'));
        $args = array(
            'method' => strtoupper($method),
            'timeout' => 30,
            'headers' => array('Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'),
        );
        if ('GET' !== strtoupper($method)) $args['body'] = wp_json_encode($body);
        $response = wp_remote_request(self::API . ltrim($endpoint, '/'), $args);
        if (is_wp_error($response)) return $response;
        $code = (int)wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string)wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($decoded)) {
            return new WP_Error('flutterwave_api_error', sprintf(__('Flutterwave API request failed (HTTP %d).', 'gabata-wpss-extensions'), $code));
        }
        return $decoded;
    }
}
