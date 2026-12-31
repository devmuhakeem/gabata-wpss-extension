<?php
/**
 * Paystack gateway for WP Sell Services 2.1.0.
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

final class PaystackGateway extends AbstractPaymentGateway {
    private const ID = 'paystack';
    private const OPTION = 'wpss_paystack_settings';
    private const API = 'https://api.paystack.co/';
    private array $settings;
    private int $pending_refund_order_id = 0;

    public function __construct() {
        $value = get_option(self::OPTION, array());
        $this->settings = is_array($value) ? $value : array();
    }

    public function get_id(): string { return self::ID; }
    public function get_name(): string { return __('Paystack', 'gabata-wpss-extensions'); }
    public function get_description(): string { return __('Pay securely through Paystack hosted checkout.', 'gabata-wpss-extensions'); }
    public function is_enabled(): bool { return !empty($this->settings['enabled']) && '' !== $this->secret_key(); }
    public function is_test_mode(): bool { return !empty($this->settings['test_mode']); }
    public function supports_currency(string $currency): bool { return 'NGN' === strtoupper($currency); }

    public function init(): void {
        PaystackRefundStore::maybe_install();
        add_action('admin_init', array($this, 'register_settings'));
        add_filter('wpss_pre_process_gateway_refund', array($this, 'capture_refund_order_context'), 1, 4);
        add_action('wpss_order_refund_processed', array($this, 'record_wpss_refund_order'), 10, 3);
        add_action('wpss_gateway_settings_paystack', array($this, 'render_settings_fields'));
        add_action('wpss_payment_callback_paystack', array($this, 'handle_webhook_callback'));
        add_action('template_redirect', array($this, 'handle_return'), 1);
        add_action('wp_ajax_wpss_paystack_process_payment', array($this, 'ajax_process_payment'));
    }

    public function get_settings_fields(): array {
        return array(
            'enabled' => array('type' => 'checkbox', 'label' => __('Enable Paystack', 'gabata-wpss-extensions'), 'description' => __('Allow customers to pay using Paystack.', 'gabata-wpss-extensions')),
            'test_mode' => array('type' => 'checkbox', 'label' => __('Test mode', 'gabata-wpss-extensions'), 'description' => __('Use Paystack test credentials.', 'gabata-wpss-extensions')),
            'test_secret_key' => array('type' => 'password', 'label' => __('Test secret key', 'gabata-wpss-extensions'), 'description' => __('Paystack test secret key.', 'gabata-wpss-extensions')),
            'live_secret_key' => array('type' => 'password', 'label' => __('Live secret key', 'gabata-wpss-extensions'), 'description' => __('Paystack live secret key.', 'gabata-wpss-extensions')),
            'test_webhook_signing_secret' => array('type' => 'password', 'label' => __('Test webhook signing secret', 'gabata-wpss-extensions'), 'description' => __('Paystack test webhook signing secret (whsec_...). Used to verify the Paystack-Signature header. Leave blank while using the legacy X-Paystack-Signature header.', 'gabata-wpss-extensions')),
            'live_webhook_signing_secret' => array('type' => 'password', 'label' => __('Live webhook signing secret', 'gabata-wpss-extensions'), 'description' => __('Paystack live webhook signing secret (whsec_...). Used to verify the Paystack-Signature header. Leave blank while using the legacy X-Paystack-Signature header.', 'gabata-wpss-extensions')),
        );
    }

    public function register_settings(): void {
        register_setting(self::OPTION, self::OPTION, array(
            'type' => 'array',
            'default' => array(),
            'sanitize_callback' => array($this, 'sanitize_settings'),
        ));
    }

    public function sanitize_settings($input): array {
        $input = is_array($input) ? $input : array();
        $old = get_option(self::OPTION, array());
        $old = is_array($old) ? $old : array();
        $out = array(
            'enabled' => empty($input['enabled']) ? 0 : 1,
            'test_mode' => empty($input['test_mode']) ? 0 : 1,
        );
        foreach (array('test_secret_key', 'live_secret_key', 'test_webhook_signing_secret', 'live_webhook_signing_secret') as $key) {
            $candidate = trim((string)($input[$key] ?? ''));
            $out[$key] = '' !== $candidate ? sanitize_text_field(wp_unslash($candidate)) : (string)($old[$key] ?? '');
        }
        return $out;
    }

    public function render_settings_fields(): void {
        echo '<table class="form-table"><tbody>';
        foreach ($this->get_settings_fields() as $key => $field) {
            $name = self::OPTION . '[' . $key . ']';
            $value = $this->settings[$key] ?? '';
            echo '<tr><th scope="row"><label for="wpss-paystack-' . esc_attr($key) . '">' . esc_html($field['label']) . '</label></th><td>';
            if ('checkbox' === $field['type']) {
                echo '<input type="checkbox" id="wpss-paystack-' . esc_attr($key) . '" name="' . esc_attr($name) . '" value="1" ' . checked(!empty($value), true, false) . '>';
            } else {
                echo '<input class="regular-text" type="password" autocomplete="new-password" id="wpss-paystack-' . esc_attr($key) . '" name="' . esc_attr($name) . '" value="">';
                if (!empty($value)) echo '<p class="description">' . esc_html__('A secret is saved. Leave blank to keep it.', 'gabata-wpss-extensions') . '</p>';
            }
            echo '<p class="description">' . esc_html($field['description']) . '</p></td></tr>';
        }
        $callback_helper_available = function_exists('wpss_get_payment_callback_url');
        $url = $callback_helper_available
            ? wpss_get_payment_callback_url(self::ID)
            : add_query_arg(array('wpss_payment_callback' => 1, 'wpss_gateway' => self::ID), home_url('/'));
        $home = home_url('/');
        $site = site_url('/');
        $callback_host = strtolower((string)wp_parse_url($url, PHP_URL_HOST));
        $home_host = strtolower((string)wp_parse_url($home, PHP_URL_HOST));
        $callback_scheme = strtolower((string)wp_parse_url($url, PHP_URL_SCHEME));
        $home_scheme = strtolower((string)wp_parse_url($home, PHP_URL_SCHEME));
        $request_host = strtolower((string)wp_parse_url(
            (is_ssl() ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? ''),
            PHP_URL_HOST
        ));
        $uses_pretty_permalinks = (bool)get_option('permalink_structure');
        echo '<tr><th>' . esc_html__('Paystack webhook URL', 'gabata-wpss-extensions') . '</th><td><code>' . esc_html($url) . '</code><p class="description">' . esc_html__('Register this exact URL in the matching Paystack environment. Subscribe to charge.success and all refund lifecycle events: refund.pending, refund.processing, refund.needs-attention, refund.failed, and refund.processed.', 'gabata-wpss-extensions') . '</p></td></tr>';
        echo '<tr><th>' . esc_html__('Callback URL diagnostics', 'gabata-wpss-extensions') . '</th><td>';
        echo '<p><strong>' . esc_html__('WordPress Home URL:', 'gabata-wpss-extensions') . '</strong> <code>' . esc_html($home) . '</code></p>';
        echo '<p><strong>' . esc_html__('WordPress Site URL:', 'gabata-wpss-extensions') . '</strong> <code>' . esc_html($site) . '</code></p>';
        echo '<p><strong>' . esc_html__('Current request host (informational):', 'gabata-wpss-extensions') . '</strong> <code>' . esc_html('' !== $request_host ? $request_host : __('Unavailable', 'gabata-wpss-extensions')) . '</code></p>';
        echo '<p><strong>' . esc_html__('URL constants:', 'gabata-wpss-extensions') . '</strong> ' . esc_html(defined('WP_HOME') ? 'WP_HOME is defined' : 'WP_HOME is not defined') . '; ' . esc_html(defined('WP_SITEURL') ? 'WP_SITEURL is defined' : 'WP_SITEURL is not defined') . '</p>';
        echo '<p><strong>' . esc_html__('Permalink routing:', 'gabata-wpss-extensions') . '</strong> ' . esc_html($uses_pretty_permalinks ? __('Pretty permalinks', 'gabata-wpss-extensions') : __('Plain permalinks', 'gabata-wpss-extensions')) . '</p>';
        echo '<p><strong>' . esc_html__('Callback source:', 'gabata-wpss-extensions') . '</strong> ' . esc_html($callback_helper_available ? __('WP Sell Services callback helper', 'gabata-wpss-extensions') : __('Extension fallback (WPSS helper unavailable)', 'gabata-wpss-extensions')) . '</p>';
        if (!$callback_helper_available) {
            echo '<p class="notice notice-warning inline">' . esc_html__('WP Sell Services callback helper was not available when this screen rendered. Confirm WP Sell Services is active and compatible.', 'gabata-wpss-extensions') . '</p>';
        } elseif ('' === $callback_host || $callback_host !== $home_host) {
            echo '<p class="notice notice-warning inline">' . esc_html__('The generated callback host does not match the configured Home URL host. Review the WordPress URL configuration before registering this webhook.', 'gabata-wpss-extensions') . '</p>';
        }
        if ('' !== $request_host && '' !== $home_host && $request_host !== $home_host) {
            echo '<p class="notice notice-warning inline">' . esc_html__('The current request host differs from the configured Home URL host. This can be intentional with domain aliases or reverse proxies, but confirm that the Home URL points to the intended public site before registering the webhook.', 'gabata-wpss-extensions') . '</p>';
        }
        if ('https' !== $callback_scheme || 'https' !== $home_scheme) {
            echo '<p class="notice notice-warning inline">' . esc_html__('The generated callback or Home URL is not using HTTPS. Configure HTTPS before using this callback for Paystack webhooks.', 'gabata-wpss-extensions') . '</p>';
        }
        echo '<p class="description">' . esc_html__('These values are read-only diagnostics. The extension does not change WordPress URLs or force a domain. On mapped domains, reverse-proxy setups, or multisite installations, confirm the intended public Home URL with your hosting configuration.', 'gabata-wpss-extensions') . '</p>';
        echo '</td></tr>';
        echo '</tbody></table>';
    }

    public function create_payment(float $amount, string $currency, array $metadata = array()): array {
        if (!$this->supports_currency($currency)) return array('success' => false, 'error' => __('Paystack is initially enabled for NGN only.', 'gabata-wpss-extensions'));
        $user = get_userdata((int)($metadata['customer_id'] ?? get_current_user_id()));
        if (!$user || !is_email($user->user_email) || $amount <= 0) return array('success' => false, 'error' => __('A valid customer email and amount are required.', 'gabata-wpss-extensions'));

        $reference = 'gabata_' . wp_generate_uuid4();
        $payload = array(
            'email' => $user->user_email,
            'amount' => (string)(int)round($amount * 100),
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => add_query_arg('wpss_paystack_return', $reference, home_url('/')),
            'metadata' => array('integration' => 'gabata-wpss-extensions', 'wpss' => $metadata),
        );
        $response = $this->api_request('transaction/initialize', $payload);
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = $response['data'] ?? array();
        if (empty($data['authorization_url']) || empty($data['reference'])) return array('success' => false, 'error' => __('Paystack did not return a valid checkout session.', 'gabata-wpss-extensions'));
        return array('success' => true, 'id' => (string)$data['reference'], 'authorization_url' => esc_url_raw($data['authorization_url']));
    }

    public function process_payment(string $payment_id): array {
        if (!preg_match('/^gabata_[a-f0-9-]{36}$/i', $payment_id)) return array('success' => false, 'error' => __('Invalid Paystack reference.', 'gabata-wpss-extensions'));
        $response = $this->api_request('transaction/verify/' . rawurlencode($payment_id), array(), 'GET');
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = $response['data'] ?? array();
        $meta = $data['metadata']['wpss'] ?? array();
        $expected_domain = $this->is_test_mode() ? 'test' : 'live';
        $returned_reference = (string)($data['reference'] ?? '');
        $returned_domain = strtolower((string)($data['domain'] ?? ''));
        $amount_minor = (int)($data['amount'] ?? 0);
        if ('success' !== strtolower((string)($data['status'] ?? ''))
            || !is_array($meta)
            || !isset($meta['customer_id'])
            || (int)$meta['customer_id'] <= 0
            || !hash_equals($payment_id, $returned_reference)
            || 'NGN' !== strtoupper((string)($data['currency'] ?? ''))
            || $amount_minor <= 0
            || $expected_domain !== $returned_domain
            || empty($data['id'])
            || !ctype_digit((string)$data['id'])) {
            return array('success' => false, 'error' => __('Paystack transaction verification did not match the expected reference, NGN currency, configured environment, positive amount, and WPSS customer metadata.', 'gabata-wpss-extensions'));
        }
        return array(
            'success' => true,
            'transaction_id' => (string)$data['id'],
            'transaction_reference' => $returned_reference,
            'amount_minor' => $amount_minor,
            'environment' => $expected_domain,
            'amount' => (float)$amount_minor / 100,
            'currency' => 'NGN',
            'metadata' => $meta,
        );
    }

    /**
     * Retry an existing needs-attention refund. Customer bank details are sent
     * directly to Paystack and are never written to the local database or logs.
     */
    public function retry_needs_attention_refund(string $refund_reference, string $account_number, string $bank_id): array {
        $environment = $this->is_test_mode() ? 'test' : 'live';
        $account_number = trim($account_number);
        $bank_id = trim($bank_id);
        if (!preg_match('/^[0-9]{10}$/', $account_number) || !preg_match('/^[0-9]{1,10}$/', $bank_id)) {
            return array('success' => false, 'error' => __('Enter a valid 10-digit customer account number and Paystack bank ID.', 'gabata-wpss-extensions'));
        }

        $bank_check = $this->validate_paystack_bank_id($bank_id);
        if (is_wp_error($bank_check)) {
            return array('success' => false, 'error' => $bank_check->get_error_message());
        }

        $attempt = PaystackRefundStore::find_by_reference($refund_reference, $environment);
        if (!is_array($attempt) || 'needs-attention' !== (string)($attempt['status'] ?? '')) {
            return array('success' => false, 'error' => __('This refund is not available for recovery in the currently selected Paystack environment.', 'gabata-wpss-extensions'));
        }
        $paystack_refund_id = (string)($attempt['paystack_refund_id'] ?? '');
        if ('' === $paystack_refund_id || !ctype_digit($paystack_refund_id) || (int)$paystack_refund_id <= 0) {
            return array('success' => false, 'error' => __('The stored Paystack refund ID is missing or invalid. No retry was sent.', 'gabata-wpss-extensions'));
        }

        $transaction_id = (string)$attempt['transaction_id'];
        if (!PaystackRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            return array('success' => false, 'error' => __('Another refund operation is running for this transaction. Reload and check its status.', 'gabata-wpss-extensions'));
        }

        try {
            $attempt = PaystackRefundStore::find_by_reference($refund_reference, $environment);
            if (!is_array($attempt) || 'needs-attention' !== (string)($attempt['status'] ?? '')) {
                return array('success' => false, 'error' => __('This refund has already changed state. Reload the dashboard before taking further action.', 'gabata-wpss-extensions'));
            }
            if (!PaystackRefundStore::update($refund_reference, $environment, 'retrying', $paystack_refund_id)) {
                return array('success' => false, 'error' => __('Could not lock this refund attempt safely. No retry was sent.', 'gabata-wpss-extensions'));
            }
            $locked_attempt = PaystackRefundStore::find_by_reference($refund_reference, $environment);
            if (!is_array($locked_attempt) || 'retrying' !== (string)($locked_attempt['status'] ?? '')) {
                return array('success' => false, 'error' => __('The refund changed state before the retry could be sent. No retry was submitted.', 'gabata-wpss-extensions'));
            }

            $endpoint = 'refund/retry_with_customer_details/' . rawurlencode($paystack_refund_id);
            $payload = array('refund_account_details' => array(
                'currency' => 'NGN',
                'account_number' => $account_number,
                'bank_id' => $bank_id,
            ));
            $response = $this->api_request($endpoint, $payload, 'POST');
            $recovered_by_lookup = false;
            $retry_error_message = '';
            $retry_http_status = 0;
            if (is_wp_error($response)) {
                // Preserve the actual rejection for the administrator, but first
                // inspect the same refund ID because a timeout can happen after
                // Paystack accepted the request. Never submit a second POST.
                $retry_error_message = $response->get_error_message();
                $error_data = $response->get_error_data();
                $retry_http_status = is_array($error_data) ? (int)($error_data['http_status'] ?? 0) : 0;
                $response = $this->api_request('refund/' . rawurlencode($paystack_refund_id), array(), 'GET');
                $recovered_by_lookup = true;
                if (is_wp_error($response)) {
                    return array('success' => false, 'status' => 'retrying', 'error' => __('Paystack’s retry outcome is unknown. The attempt remains locked against duplicate submission; check Paystack before taking further action.', 'gabata-wpss-extensions'));
                }
            }

            $data = $response['data'] ?? array();
            $returned_id = (string)($data['id'] ?? '');
            $returned_amount = (int)($data['amount'] ?? 0);
            $returned_currency = strtoupper((string)($data['currency'] ?? ''));
            $returned_domain = strtolower((string)($data['domain'] ?? ''));
            $expected_domain = 'test' === $environment ? 'test' : 'live';
            if (!is_array($data)
                || $returned_id !== $paystack_refund_id
                || $returned_amount !== (int)$attempt['amount_minor']
                || 'NGN' !== $returned_currency
                || ('' !== $returned_domain && $returned_domain !== $expected_domain)) {
                return array('success' => false, 'status' => 'retrying', 'error' => __('Paystack returned details that did not match the stored refund. The attempt remains locked for manual review.', 'gabata-wpss-extensions'));
            }

            $status = sanitize_key((string)($data['status'] ?? ''));
            if (!in_array($status, array('pending', 'processing', 'needs-attention', 'failed', 'processed'), true)) {
                return array('success' => false, 'status' => 'retrying', 'error' => __('Paystack returned an unrecognized refund status. The attempt remains locked for review.', 'gabata-wpss-extensions'));
            }
            if (!PaystackRefundStore::update($refund_reference, $environment, $status, $paystack_refund_id, true)) {
                return array('success' => false, 'status' => 'retrying', 'error' => __('Paystack returned a status, but GABATA could not persist it. The refund remains locked for administrator review.', 'gabata-wpss-extensions'));
            }
            $persisted_attempt = PaystackRefundStore::find_by_reference($refund_reference, $environment);
            if (!is_array($persisted_attempt) || $status !== (string)($persisted_attempt['status'] ?? '')) {
                return array('success' => false, 'status' => 'retrying', 'error' => __('Paystack returned a status, but the local refund record did not confirm the update. The attempt remains locked for review.', 'gabata-wpss-extensions'));
            }

            if ('needs-attention' === $status || 'failed' === $status) {
                $diagnostic = '' !== $retry_error_message
                    ? sprintf(__('Paystack rejected the retry (HTTP %1$s): %2$s. Its latest refund status is %3$s.', 'gabata-wpss-extensions'), $retry_http_status > 0 ? (string)$retry_http_status : __('unknown', 'gabata-wpss-extensions'), $retry_error_message, $status)
                    : __('Paystack has not accepted the refund for processing. Review its status before another attempt.', 'gabata-wpss-extensions');
                return array('success' => false, 'status' => $status, 'error' => $diagnostic);
            }
            return array(
                'success' => true,
                'status' => $status,
                'recovered_by_lookup' => $recovered_by_lookup,
                'message' => __('Paystack accepted the existing refund retry. WP Sell Services will only be updated after refund.processed is reconciled.', 'gabata-wpss-extensions'),
            );
        } finally {
            PaystackRefundStore::release_transaction_lock($transaction_id, $environment);
        }
    }

    /**
     * Capture the WPSS order before its gateway refund call.
     * The filter is observational only and never short-circuits WPSS.
     *
     * @param mixed $handled Existing refund short-circuit result.
     * @param mixed $order   WPSS order object.
     * @return mixed Unchanged short-circuit result.
     */
    public function capture_refund_order_context($handled, $order, $amount = null, $is_partial = false) {
        if (is_object($order)
            && 'paystack' === (string)($order->payment_method ?? '')
            && (int)($order->id ?? 0) > 0
            && '' !== (string)($order->transaction_id ?? '')) {
            $this->pending_refund_order_id = (int)$order->id;
        }
        return $handled;
    }

    /**
     * Bind the attempt to the originating WPSS order once the gateway call returns.
     * This also clears request-local context if another extension short-circuited.
     */
    public function record_wpss_refund_order($order_id, $refund_result, $order): void {
        $this->pending_refund_order_id = 0;
        if (!is_array($refund_result) || !is_object($order)
            || 'paystack' !== (string)($order->payment_method ?? '')
            || (int)($order_id ?? 0) <= 0) {
            return;
        }
        $refund_reference = (string)($refund_result['refund_id'] ?? $refund_result['refund_reference'] ?? '');
        if ('' === $refund_reference) {
            return;
        }
        PaystackRefundStore::bind_wpss_order(
            $refund_reference,
            $this->is_test_mode() ? 'test' : 'live',
            (string)($order->transaction_id ?? ''),
            (int)$order_id
        );
    }

    /**
     * Initiate a full or partial Paystack refund.
     *
     * Paystack queues refunds asynchronously. A successful API response means
     * the request was accepted, not that the customer's bank has completed it.
     */
    public function process_refund(string $transaction_id, ?float $amount = null, string $reason = ''): array {
        $environment = $this->is_test_mode() ? 'test' : 'live';
        $wpss_order_id = $this->pending_refund_order_id;
        $this->pending_refund_order_id = 0;
        if (!PaystackRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            return array('success' => false, 'error' => __('Another refund request for this Paystack transaction is already being processed. Please wait for its webhook confirmation.', 'gabata-wpss-extensions'));
        }

        try {
            $processed_minor = PaystackRefundStore::processed_total_minor($transaction_id, $environment);
            $wp_recorded_minor = $this->get_wpss_recorded_refund_minor($transaction_id);
            if (null === $processed_minor || null === $wp_recorded_minor) {
                return array(
                    'success' => false,
                    'status' => 'reconciliation-pending',
                    'error' => __('GABATA could not read both refund ledgers reliably. No new refund was submitted; restore database access and reconcile the records before retrying.', 'gabata-wpss-extensions'),
                );
            }
            if ($processed_minor !== $wp_recorded_minor) {
                return array(
                    'success' => false,
                    'status' => 'reconciliation-pending',
                    'error' => __('The Paystack processed-refund total and the WP Sell Services recorded-refund total do not match. No new refund will be submitted until the records are reconciled.', 'gabata-wpss-extensions'),
                );
            }

            $active = PaystackRefundStore::find_active($transaction_id, $environment);
            if (false === $active) {
                return array(
                    'success' => false,
                    'status' => 'reconciliation-pending',
                    'error' => __('GABATA could not reliably check for an existing refund attempt. No new Paystack refund was submitted; restore database access before retrying.', 'gabata-wpss-extensions'),
                );
            }
            if ($active) {
                $status = (string)$active['status'];
                $message = 'needs-attention' === $status
                    ? __('Paystack requires additional customer bank details for this refund. Do not submit another refund request.', 'gabata-wpss-extensions')
                    : __('A Paystack refund for this transaction is already pending or processing. Wait for its webhook confirmation; do not retry it.', 'gabata-wpss-extensions');
                return array('success' => false, 'status' => $status, 'refund_id' => (string)$active['refund_reference'], 'error' => $message);
            }

            $lookup_endpoint = ctype_digit($transaction_id)
                ? 'transaction/' . rawurlencode($transaction_id)
                : 'transaction/verify/' . rawurlencode($transaction_id);
            $verified = $this->api_request($lookup_endpoint, array(), 'GET');
            if (is_wp_error($verified)) {
                return array('success' => false, 'error' => $verified->get_error_message());
            }
            $original = $verified['data'] ?? array();
            if (!is_array($original)) {
                return array('success' => false, 'error' => __('Paystack returned an invalid original transaction record. No refund was submitted.', 'gabata-wpss-extensions'));
            }
            $expected_domain = 'test' === $environment ? 'test' : 'live';
            $original_id = (string)($original['id'] ?? '');
            $original_reference = (string)($original['reference'] ?? '');
            $original_domain = strtolower((string)($original['domain'] ?? ''));
            $requested_identity_matches = ctype_digit($transaction_id)
                ? ctype_digit($original_id) && hash_equals($transaction_id, $original_id)
                : hash_equals($transaction_id, $original_reference);
            if (!is_array($original)
                || !in_array(strtolower((string)($original['status'] ?? '')), array('success', 'reversed'), true)
                || 'NGN' !== strtoupper((string)($original['currency'] ?? ''))
                || '' === $original_reference
                || !ctype_digit($original_id)
                || !$requested_identity_matches
                || $expected_domain !== $original_domain) {
                return array('success' => false, 'error' => __('The original Paystack transaction did not match its requested ID/reference, NGN currency, successful status, and configured environment. No refund was submitted.', 'gabata-wpss-extensions'));
            }

            $original_minor = (int)($original['amount'] ?? 0);
            $refund_minor = null === $amount ? $original_minor : (int)round($amount * 100);
            if ($original_minor <= 0 || $refund_minor <= 0 || ($processed_minor + $refund_minor) > $original_minor) {
                return array('success' => false, 'error' => __('Refund amount must be greater than zero and cannot exceed the remaining verified transaction balance.', 'gabata-wpss-extensions'));
            }

            // Persist the unique reference before contacting Paystack. If the HTTP
            // request times out after Paystack accepted it, the same reference can
            // be looked up rather than creating a second refund.
            $refund_reference = 'gabata_refund_' . substr(hash('sha256', wp_generate_uuid4() . '|' . $transaction_id), 0, 32);
            if (!PaystackRefundStore::create(array(
                'transaction_id' => $transaction_id,
                'transaction_reference' => (string)$original['reference'],
                'refund_reference' => $refund_reference,
                'wpss_order_id' => $wpss_order_id,
                'amount_minor' => $refund_minor,
                'environment' => $environment,
            ))) {
                return array('success' => false, 'error' => __('Could not save the refund attempt safely. No refund request was sent.', 'gabata-wpss-extensions'));
            }

            $refund_result = $this->request_refund($transaction_id, $amount, $reason, $refund_reference);
            if (is_wp_error($refund_result) || (empty($refund_result['success']) && empty($refund_result['status']))) {
                $original_error = is_wp_error($refund_result)
                    ? $refund_result->get_error_message()
                    : (string)($refund_result['error'] ?? __('Paystack did not confirm the refund request.', 'gabata-wpss-extensions'));
                $found = $this->fetch_refund_by_reference($refund_reference);
                if (is_wp_error($found)) {
                    // The request outcome is unknown. Keep the attempt active so
                    // Retry cannot issue a second refund while Paystack is checked.
                    return array('success' => false, 'status' => 'initiating', 'refund_id' => $refund_reference, 'error' => sprintf(__('Paystack’s response could not be confirmed (%s). The attempt is held safely to prevent a duplicate refund. Check Paystack before taking further action.', 'gabata-wpss-extensions'), $original_error));
                }
                if (null === $found) {
                    // The create request may have reached Paystack even when its
                    // lookup has not become visible yet. Keep this attempt locked
                    // rather than risking a second payout to the same customer.
                    return array('success' => false, 'status' => 'initiating', 'refund_id' => $refund_reference, 'error' => sprintf(__('The refund outcome is still unknown (%s). The attempt remains locked against duplicate submission; check Paystack before retrying.', 'gabata-wpss-extensions'), $original_error));
                }
                $refund_result = array(
                    'success' => true,
                    'status' => strtolower((string)($found['status'] ?? 'pending')),
                    'refund_id' => (string)($found['reference'] ?? $refund_reference),
                    'paystack_refund_id' => (string)($found['id'] ?? ''),
                    'amount' => (float)((int)($found['amount'] ?? 0)) / 100,
                    'amount_minor' => (int)($found['amount'] ?? 0),
                    'currency' => strtoupper((string)($found['currency'] ?? '')),
                    'refund_reference' => (string)($found['reference'] ?? ''),
                    'transaction_reference' => (string)($found['transaction_reference'] ?? ($found['transaction']['reference'] ?? '')),
                    'transaction_id' => is_array($found['transaction'] ?? null)
                        ? (string)($found['transaction']['id'] ?? '')
                        : (string)($found['transaction'] ?? ''),
                    'domain' => strtolower((string)($found['domain'] ?? '')),
                    'message' => __('Existing Paystack refund recovered by its unique reference.', 'gabata-wpss-extensions'),
                );
            }

            // Never let an API response or reference lookup settle WPSS unless
            // every monetary and transaction identifier matches the stored attempt.
            $returned_amount_minor = isset($refund_result['amount_minor'])
                ? (int)$refund_result['amount_minor']
                : (int)round((float)($refund_result['amount'] ?? 0) * 100);
            $expected_domain = 'test' === $environment ? 'test' : 'live';
            $returned_transaction_reference = (string)($refund_result['transaction_reference'] ?? '');
            $returned_transaction_id = (string)($refund_result['transaction_id'] ?? '');
            $transaction_matches = '' !== $returned_transaction_reference
                ? hash_equals((string)$original['reference'], $returned_transaction_reference)
                : ('' !== $returned_transaction_id && hash_equals((string)$original['id'], $returned_transaction_id));
            if ((string)($refund_result['refund_reference'] ?? '') !== $refund_reference
                || !$transaction_matches
                || $returned_amount_minor !== $refund_minor
                || 'NGN' !== strtoupper((string)($refund_result['currency'] ?? ''))
                || empty($refund_result['paystack_refund_id'])
                || !ctype_digit((string)$refund_result['paystack_refund_id'])
                || (int)$refund_result['paystack_refund_id'] <= 0
                || ('' !== (string)($refund_result['domain'] ?? '') && strtolower((string)$refund_result['domain']) !== $expected_domain)) {
                return array(
                    'success' => false,
                    'status' => 'initiating',
                    'refund_id' => $refund_reference,
                    'error' => __('Paystack returned a refund that did not match the stored reference, transaction, amount, currency, refund ID, or environment. The attempt remains locked for administrator review.', 'gabata-wpss-extensions'),
                );
            }

            $status = strtolower((string)($refund_result['status'] ?? 'pending'));
            if (!in_array($status, array('pending', 'processing', 'needs-attention', 'failed', 'processed'), true)) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $refund_reference, 'error' => __('Paystack returned an unrecognized refund status. The attempt remains locked for administrator review.', 'gabata-wpss-extensions'));
            }
            // A webhook may have persisted a newer terminal state while the
            // create-refund request was in flight. Re-read the database rather
            // than trusting the older API response or a zero-row UPDATE result.
            PaystackRefundStore::update(
                $refund_reference,
                $environment,
                $status,
                (string)($refund_result['paystack_refund_id'] ?? '')
            );
            $persisted_refund = PaystackRefundStore::find_by_reference($refund_reference, $environment);
            if (!is_array($persisted_refund)) {
                return array(
                    'success' => false,
                    'status' => 'initiating',
                    'refund_id' => $refund_reference,
                    'error' => __('Paystack returned a refund status, but GABATA could not confirm the stored attempt. The attempt remains held for administrator review.', 'gabata-wpss-extensions'),
                );
            }
            $persisted_status = (string)($persisted_refund['status'] ?? '');
            if ('processed' === $persisted_status) {
                $status = 'processed';
                $refund_result['amount'] = (float)((int)$persisted_refund['amount_minor']) / 100;
            } elseif ($persisted_status !== $status) {
                return array(
                    'success' => false,
                    'status' => $persisted_status,
                    'refund_id' => $refund_reference,
                    'error' => __('The refund status changed while the request was completing. GABATA is preserving the newer stored status; review the refund before taking further action.', 'gabata-wpss-extensions'),
                );
            }

            if ('processed' === $status) {
                return array(
                    'success' => true,
                    'manual' => false,
                    'refund_id' => $refund_reference,
                    'transaction_id' => $refund_reference,
                    'status' => $status,
                    'amount' => (float)($refund_result['amount'] ?? ($refund_minor / 100)),
                    'currency' => 'NGN',
                    'message' => __('Paystack confirmed that the refund has been processed.', 'gabata-wpss-extensions'),
                );
            }

            $message = 'needs-attention' === $status
                ? __('Paystack requires additional customer bank details before this refund can proceed. The order has not been marked refunded.', 'gabata-wpss-extensions')
                : ('failed' === $status
                    ? __('Paystack could not process this refund. The order has not been marked refunded.', 'gabata-wpss-extensions')
                    : __('Paystack accepted the refund request, but it is still pending/processing. The order will only be marked refunded after Paystack confirms refund.processed.', 'gabata-wpss-extensions'));

            // WPSS treats success=true as final settlement. Pending/processing
            // must therefore take its failure/pending path until the processed
            // webhook records the refund at the rail.
            return array(
                'success' => false,
                'manual' => false,
                'status' => $status,
                'refund_id' => $refund_reference,
                'error' => $message,
            );
        } finally {
            PaystackRefundStore::release_transaction_lock($transaction_id, $environment);
        }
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

    /** Look up a refund after an uncertain create-refund API response. */
    private function fetch_refund_by_reference(string $refund_reference) {
        $response = $this->api_request('refund?reference=' . rawurlencode($refund_reference), array(), 'GET');
        if (is_wp_error($response)) {
            return $response;
        }
        $rows = $response['data'] ?? array();
        return (is_array($rows) && !empty($rows[0]) && is_array($rows[0])) ? $rows[0] : null;
    }

    /**
     * Create a refund after verifying the original successful transaction.
     * A supplied reference makes automatic unsettled-payment refunds safe to retry.
     */
    private function request_refund(string $transaction_id, ?float $amount, string $reason, string $refund_reference = ''): array {
        $transaction_id = trim($transaction_id);
        if ('' === $transaction_id || !preg_match('/^(?:[0-9]+|gabata_[a-f0-9-]{36})$/i', $transaction_id)) {
            return array('success' => false, 'error' => __('Invalid Paystack transaction identifier.', 'gabata-wpss-extensions'));
        }

        // WPSS stores Paystack's numeric transaction ID from process_payment().
        // Paystack's verify endpoint accepts references only; numeric IDs must use
        // GET /transaction/{id}. Both endpoints return the same transaction shape.
        $lookup_endpoint = ctype_digit($transaction_id)
            ? 'transaction/' . rawurlencode($transaction_id)
            : 'transaction/verify/' . rawurlencode($transaction_id);
        $verified = $this->api_request($lookup_endpoint, array(), 'GET');
        if (is_wp_error($verified)) return array('success' => false, 'error' => $verified->get_error_message());
        $original = $verified['data'] ?? array();
        if (!is_array($original)) {
            return array('success' => false, 'error' => __('Paystack returned an invalid original transaction record. No refund was submitted.', 'gabata-wpss-extensions'));
        }
        $original_id = (string)($original['id'] ?? '');
        $original_reference = (string)($original['reference'] ?? '');
        $original_domain = strtolower((string)($original['domain'] ?? ''));
        $requested_identity_matches = ctype_digit($transaction_id)
            ? ctype_digit($original_id) && hash_equals($transaction_id, $original_id)
            : hash_equals($transaction_id, $original_reference);
        $expected_domain = $this->is_test_mode() ? 'test' : 'live';
        if (!in_array(strtolower((string)($original['status'] ?? '')), array('success', 'reversed'), true)
            || 'NGN' !== strtoupper((string)($original['currency'] ?? ''))
            || '' === $original_reference
            || !ctype_digit($original_id)
            || !$requested_identity_matches
            || $expected_domain !== $original_domain) {
            return array('success' => false, 'error' => __('The refund lookup did not match the requested Paystack transaction ID and configured environment. No refund was submitted.', 'gabata-wpss-extensions'));
        }

        $original_minor = (int)($original['amount'] ?? 0);
        if ($original_minor <= 0) return array('success' => false, 'error' => __('Paystack returned an invalid original transaction amount.', 'gabata-wpss-extensions'));

        $payload = array(
            'transaction' => (string)($original['id'] ?? $transaction_id),
            'currency' => 'NGN',
        );

        if (null !== $amount) {
            $refund_minor = (int)round($amount * 100);
            if ($refund_minor <= 0 || $refund_minor > $original_minor) {
                return array('success' => false, 'error' => __('Refund amount must be greater than zero and cannot exceed the original payment.', 'gabata-wpss-extensions'));
            }
            $payload['amount'] = $refund_minor;
        }

        $reason = sanitize_text_field($reason);
        if ('' !== $reason) {
            $payload['customer_note'] = substr($reason, 0, 255);
            $payload['merchant_note'] = substr('GABATA WPSS: ' . $reason, 0, 255);
        }

        if ('' !== $refund_reference) {
            $payload['reference'] = $refund_reference;
        }

        $response = $this->api_request('refund', $payload);
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());

        $refund = $response['data'] ?? array();
        $status = strtolower((string)($refund['status'] ?? 'pending'));
        if (!in_array($status, array('pending', 'processing', 'needs-attention', 'failed', 'processed'), true)) {
            return array(
                'success' => false,
                'error' => sprintf(__('Paystack returned an unrecognized refund status: %s.', 'gabata-wpss-extensions'), $status),
            );
        }

        return array(
            'success' => true,
            'manual' => false,
            'refund_id' => (string)($refund['reference'] ?? ''),
            'transaction_id' => (string)($refund['reference'] ?? ''),
            'refund_reference' => (string)($refund['reference'] ?? ''),
            'status' => $status,
            'message' => (string)($response['message'] ?? __('Refund request accepted by Paystack.', 'gabata-wpss-extensions')),
            'amount' => (float)((int)($refund['amount'] ?? 0)) / 100,
            'amount_minor' => (int)($refund['amount'] ?? 0),
            'currency' => strtoupper((string)($refund['currency'] ?? '')),
            'paystack_refund_id' => (string)($refund['id'] ?? ''),
            'transaction_reference' => (string)($refund['transaction_reference'] ?? ($refund['transaction']['reference'] ?? '')),
            'transaction_id' => is_array($refund['transaction'] ?? null)
                ? (string)($refund['transaction']['id'] ?? '')
                : (string)($refund['transaction'] ?? ''),
            'domain' => strtolower((string)($refund['domain'] ?? '')),
        );
    }

    /**
     * Settle a verified payment, or safely refund it if WPSS refuses settlement.
     * WPSS's refund_unsettled lock prevents refunding a charge that already paid
     * an order and prevents a late webhook from settling a refunded charge.
     */
    /** Serialize every settlement decision with refund creation and webhook reconciliation. */
    private function settle_or_refund(array $verified): array {
        $transaction_id = (string)($verified['transaction_id'] ?? '');
        $environment = (string)($verified['environment'] ?? '');
        if ('' === $transaction_id || !ctype_digit($transaction_id)
            || !in_array($environment, array('test', 'live'), true)) {
            return $this->settle_or_refund_under_lock($verified);
        }
        if (!PaystackRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            wpss_log(sprintf('Paystack transaction %s settlement deferred because its GABATA transaction lock is busy.', $transaction_id), 'warning');
            return array(
                'success' => false,
                'retryable' => true,
                'error' => __('Another payment or refund operation is reconciling this transaction. Paystack may retry the notification; no settlement or refund action was started.', 'gabata-wpss-extensions'),
            );
        }
        try {
            return $this->settle_or_refund_under_lock($verified);
        } finally {
            PaystackRefundStore::release_transaction_lock($transaction_id, $environment);
        }
    }

    private function settle_or_refund_under_lock(array $verified): array {
        $transaction_id = (string)($verified['transaction_id'] ?? '');
        $transaction_reference = (string)($verified['transaction_reference'] ?? '');
        $metadata = (array)($verified['metadata'] ?? array());
        $buyer_id = (int)($metadata['customer_id'] ?? 0);
        $environment = (string)($verified['environment'] ?? '');
        $amount_minor = (int)($verified['amount_minor'] ?? 0);
        if ('' === $transaction_id || !ctype_digit($transaction_id)
            || '' === $transaction_reference || $buyer_id <= 0
            || !in_array($environment, array('test', 'live'), true) || $amount_minor <= 0) {
            return array('success' => false, 'error' => __('Verified payment is missing its WPSS transaction, reference, buyer, amount, or environment details.', 'gabata-wpss-extensions'));
        }

        $refund_reference = 'gabata_unsettled_' . substr(hash('sha256', self::ID . '|' . $transaction_id), 0, 32);
        $existing_refund = PaystackRefundStore::find_by_reference($refund_reference, $environment);
        if (false === $existing_refund) {
            return array(
                'success' => false,
                'retryable' => true,
                'error' => __('GABATA could not reliably check for an existing automatic refund. No settlement or new Paystack refund was started; restore database access before retrying.', 'gabata-wpss-extensions'),
            );
        }

        // A previously initiated automatic refund takes precedence over settlement.
        // This persistent check survives transient expiry and protects replays.
        if (is_array($existing_refund)) {
            $existing_status = (string)($existing_refund['status'] ?? '');
            if (in_array($existing_status, array('initiating', 'pending', 'processing', 'needs-attention', 'retrying', 'processed'), true)) {
                return array(
                    'success' => true,
                    'refunded' => true,
                    'refund_status' => $existing_status,
                    'message' => __('An automatic refund attempt already exists for this payment. GABATA will not attempt settlement or submit another refund.', 'gabata-wpss-extensions'),
                );
            }
            if ('failed' === $existing_status) {
                // A failed rail refund is not permission to issue another automatic
                // refund. Settlement may still succeed; otherwise an administrator
                // must review the failed attempt.
                $failed_attempt_exists = true;
            } else {
                $failed_attempt_exists = false;
            }
        } else {
            $failed_attempt_exists = false;
        }

        $service = new CheckoutIntentService();
        $result = $service->settle_from_metadata(
            self::ID,
            $transaction_id,
            (float)$verified['amount'],
            (string)$verified['currency'],
            $metadata,
            $buyer_id
        );

        if (!empty($result['success']) || CheckoutIntentService::PAYMENT_NOT_YOURS === ($result['code'] ?? '')) {
            return $result;
        }

        if ($failed_attempt_exists) {
            return array(
                'success' => false,
                'error' => __('The previous automatic Paystack refund failed. No duplicate refund was submitted; administrator review is required.', 'gabata-wpss-extensions'),
                'settlement_error' => (string)($result['error'] ?? ''),
            );
        }

        $refund_result = null;
        $refund_completed = false;
        $refund_attempt_created = false;
        $service->refund_unsettled(
            self::ID,
            $transaction_id,
            function () use (
                $transaction_id,
                $transaction_reference,
                $amount_minor,
                $environment,
                $refund_reference,
                &$refund_result,
                &$refund_completed,
                &$refund_attempt_created
            ): bool {
                // Persist the deterministic attempt BEFORE the Paystack POST.
                if (!PaystackRefundStore::create(array(
                    'transaction_id' => $transaction_id,
                    'transaction_reference' => $transaction_reference,
                    'refund_reference' => $refund_reference,
                    'amount_minor' => $amount_minor,
                    'environment' => $environment,
                ))) {
                    $existing = PaystackRefundStore::find_by_reference($refund_reference, $environment);
                    if (!is_array($existing)) {
                        $refund_result = array('success' => false, 'error' => __('Could not persist the automatic refund attempt. No Paystack request was sent.', 'gabata-wpss-extensions'));
                        return false;
                    }
                    $refund_result = array(
                        'success' => false,
                        'status' => (string)($existing['status'] ?? 'initiating'),
                        'error' => __('An automatic refund attempt already exists. No second Paystack request was sent.', 'gabata-wpss-extensions'),
                    );
                    return false;
                }
                $refund_attempt_created = true;

                $refund_result = $this->request_refund(
                    $transaction_id,
                    null,
                    __('Automatic refund: verified payment could not be matched to a valid WP Sell Services checkout.', 'gabata-wpss-extensions'),
                    $refund_reference
                );

                if (empty($refund_result['success'])) {
                    // A timeout can occur after Paystack accepted the POST.
                    // Look up the same deterministic merchant reference; never
                    // submit a second create-refund request.
                    $lookup = $this->fetch_refund_by_reference($refund_reference);
                    if (is_array($lookup)) {
                        $lookup_transaction = $lookup['transaction'] ?? array();
                        $refund_result = array(
                            'success' => true,
                            'refund_reference' => (string)($lookup['reference'] ?? ''),
                            'transaction_reference' => (string)($lookup['transaction_reference'] ?? (is_array($lookup_transaction) ? ($lookup_transaction['reference'] ?? '') : '')),
                            'amount_minor' => (int)($lookup['amount'] ?? 0),
                            'currency' => strtoupper((string)($lookup['currency'] ?? '')),
                            'domain' => strtolower((string)($lookup['domain'] ?? '')),
                            'paystack_refund_id' => (string)($lookup['id'] ?? ''),
                            'status' => strtolower((string)($lookup['status'] ?? '')),
                            'message' => __('Recovered the existing Paystack refund by its original reference after an uncertain create response.', 'gabata-wpss-extensions'),
                        );
                    } else {
                        // Null means no matching refund was found; WP_Error means
                        // Paystack could not be checked. Both remain unresolved.
                        // A later replay sees the durable record and will not POST.
                        return false;
                    }
                }

                $response_reference = (string)($refund_result['refund_reference'] ?? '');
                $response_transaction_reference = (string)($refund_result['transaction_reference'] ?? '');
                $response_amount_minor = (int)($refund_result['amount_minor'] ?? 0);
                $response_currency = strtoupper((string)($refund_result['currency'] ?? ''));
                $response_domain = (string)($refund_result['domain'] ?? '');
                $paystack_refund_id = (string)($refund_result['paystack_refund_id'] ?? '');
                $status = (string)($refund_result['status'] ?? '');

                if (!hash_equals($refund_reference, $response_reference)
                    || !hash_equals($transaction_reference, $response_transaction_reference)
                    || $response_amount_minor !== $amount_minor
                    || 'NGN' !== $response_currency
                    || ('' !== $response_domain && $response_domain !== $environment)
                    || '' === $paystack_refund_id || !ctype_digit($paystack_refund_id)
                    || !in_array($status, array('pending', 'processing', 'needs-attention', 'failed', 'processed'), true)) {
                    $refund_result = array('success' => false, 'status' => 'initiating', 'error' => __('Paystack response did not match the persisted automatic refund attempt. The attempt is held for manual review.', 'gabata-wpss-extensions'));
                    return false;
                }

                if (!PaystackRefundStore::update($refund_reference, $environment, $status, $paystack_refund_id)) {
                    $refund_result = array('success' => false, 'status' => 'initiating', 'error' => __('Paystack responded, but GABATA could not persist the refund status. The attempt is held for manual review.', 'gabata-wpss-extensions'));
                    return false;
                }
                $persisted = PaystackRefundStore::find_by_reference($refund_reference, $environment);
                if (!is_array($persisted) || $status !== (string)($persisted['status'] ?? '')) {
                    $refund_result = array('success' => false, 'status' => 'initiating', 'error' => __('GABATA could not confirm the persisted automatic refund status. Manual review is required.', 'gabata-wpss-extensions'));
                    return false;
                }

                // WPSS only sets its own refunded-unsettled guard when this
                // callback returns true. Therefore only Paystack "processed"
                // may return true here; pending/processing are not completion.
                $refund_completed = 'processed' === $status;
                return $refund_completed;
            }
        );

        if ($refund_completed) {
            return array(
                'success' => true,
                'refunded' => true,
                'refund_status' => 'processed',
                'message' => __('Paystack confirmed the automatic refund as processed.', 'gabata-wpss-extensions'),
                'refund' => $refund_result,
            );
        }

        if ($refund_attempt_created && is_array($refund_result) && !empty($refund_result['success'])
            && in_array((string)($refund_result['status'] ?? ''), array('pending', 'processing', 'needs-attention'), true)) {
            return array(
                'success' => true,
                'refunded' => true,
                'refund_status' => (string)$refund_result['status'],
                'message' => __('The automatic refund is tracked by GABATA but is not yet complete. WPSS settlement is blocked while the refund is unresolved.', 'gabata-wpss-extensions'),
                'refund' => $refund_result,
            );
        }

        wpss_log(
            sprintf('Paystack transaction %s could not be settled and its automatic refund is not confirmed processed. Manual review may be required. Settlement error: %s', $transaction_id, (string)($result['error'] ?? 'unknown')),
            'error'
        );

        return array(
            'success' => false,
            'error' => __('Payment could not be matched to the checkout. The automatic refund is unresolved or failed; administrator review is required.', 'gabata-wpss-extensions'),
            'settlement_error' => (string)($result['error'] ?? ''),
            'refund_error' => (string)($refund_result['error'] ?? ''),
        );
    }

    public function handle_webhook(array $payload): array {
        $event = (string)($payload['event'] ?? '');
        if (0 === strpos($event, 'refund.')) {
            return $this->handle_refund_webhook($event, (array)($payload['data'] ?? array()));
        }
        if ('charge.success' !== $event) return array('success' => true, 'ignored' => true);

        $verified = $this->process_payment((string)($payload['data']['reference'] ?? ''));
        if (empty($verified['success'])) return $verified;
        return $this->settle_or_refund($verified);
    }

    /** Reconcile Paystack's asynchronous refund lifecycle with WPSS. */
    /**
     * Resolve the stored attempt first, then serialize every lifecycle update
     * with settlement, refund creation, and administrator retry operations.
     */
    private function handle_refund_webhook(string $event, array $data): array {
        $transaction_reference = sanitize_text_field((string)($data['transaction_reference'] ?? ''));
        $status = 0 === strpos($event, 'refund.') ? strtolower(substr($event, 7)) : strtolower((string)($data['status'] ?? ''));
        $amount_minor = (int)($data['amount'] ?? 0);
        $environment = $this->is_test_mode() ? 'test' : 'live';
        $event_reference = sanitize_text_field((string)($data['refund_reference'] ?? $data['reference'] ?? ''));
        $paystack_refund_id = sanitize_text_field((string)($data['id'] ?? ''));

        if ('' === $transaction_reference || $amount_minor <= 0
            || 'NGN' !== strtoupper((string)($data['currency'] ?? ''))) {
            return $this->handle_refund_webhook_under_lock($event, $data);
        }

        $attempt = PaystackRefundStore::find_for_event_identifiers(
            $transaction_reference,
            $amount_minor,
            $environment,
            $event_reference,
            $paystack_refund_id
        );
        if (false === $attempt) {
            wpss_log(sprintf('Paystack refund webhook lookup failed for transaction %s; returning a retryable response.', $transaction_reference), 'error');
            return array(
                'success' => false,
                'retryable' => true,
                'error' => __('GABATA could not read its refund records. Retry this webhook; no local refund state was changed.', 'gabata-wpss-extensions'),
            );
        }
        if (!is_array($attempt) && '' !== $event_reference) {
            // An explicit merchant reference may identify the lock owner even
            // when another supplied identifier conflicts. The locked handler
            // still performs the full strict match and will reject the event.
            $attempt = PaystackRefundStore::find_by_reference($event_reference, $environment);
            if (false === $attempt) {
                wpss_log(sprintf('Paystack refund reference lookup failed for transaction %s; returning a retryable response.', $transaction_reference), 'error');
                return array(
                    'success' => false,
                    'retryable' => true,
                    'error' => __('GABATA could not read the referenced refund record. Retry this webhook; no local refund state was changed.', 'gabata-wpss-extensions'),
                );
            }
        }
        if (!is_array($attempt)) {
            // Do not let an event arriving before its local attempt is visible
            // mutate a record that may be created concurrently after this lookup.
            wpss_log(sprintf('Paystack refund webhook for transaction %s did not match a stored attempt; no local state was changed.', $transaction_reference), 'warning');
            return array(
                'success' => true,
                'unmatched' => true,
                'message' => __('Paystack refund event did not match a stored refund attempt. No local state was changed; administrator review may be required.', 'gabata-wpss-extensions'),
            );
        }

        $transaction_id = (string)($attempt['transaction_id'] ?? '');
        if ('' === $transaction_id || !ctype_digit($transaction_id)
            || !PaystackRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            wpss_log(sprintf('Paystack refund webhook for transaction %s was deferred because its GABATA transaction lock is busy.', $transaction_reference), 'warning');
            return array(
                'success' => false,
                'retryable' => true,
                'error' => __('Another payment or refund operation is reconciling this transaction. Retry this webhook; no refund state or WPSS order was changed.', 'gabata-wpss-extensions'),
            );
        }

        try {
            // The handler repeats the strict identifier match while the lock is
            // held, so stale pre-lock lookup data is never trusted for a write.
            return $this->handle_refund_webhook_under_lock($event, $data);
        } finally {
            PaystackRefundStore::release_transaction_lock($transaction_id, $environment);
        }
    }

    /**
     * Identify a definite merchant-reference / Paystack-ID conflict separately
     * from a database persistence failure, so genuine conflicts are acknowledged
     * while transient storage failures remain retryable.
     */
    private function has_conflicting_refund_id(
        string $transaction_reference,
        int $amount_minor,
        string $environment,
        string $event_reference,
        string $paystack_refund_id
    ): bool {
        if ('' === $event_reference || '' === $paystack_refund_id) {
            return false;
        }
        $stored = PaystackRefundStore::find_by_reference($event_reference, $environment);
        if (!is_array($stored)) {
            return false;
        }
        $stored_id = (string)($stored['paystack_refund_id'] ?? '');
        return (string)($stored['transaction_reference'] ?? '') === $transaction_reference
            && (int)($stored['amount_minor'] ?? 0) === $amount_minor
            && '' !== $stored_id
            && !hash_equals($stored_id, $paystack_refund_id);
    }

    private function handle_refund_webhook_under_lock(string $event, array $data): array {
        $transaction_reference = sanitize_text_field((string)($data['transaction_reference'] ?? ''));
        if ('' === $transaction_reference) {
            wpss_log('Paystack refund webhook did not include transaction_reference.', 'warning');
            return array('success' => false, 'error' => __('Refund webhook is missing its transaction reference.', 'gabata-wpss-extensions'));
        }

        $status = 0 === strpos($event, 'refund.') ? strtolower(substr($event, 7)) : strtolower((string)($data['status'] ?? ''));
        $currency = strtoupper((string)($data['currency'] ?? ''));
        $amount_minor = (int)($data['amount'] ?? 0);
        $expected_environment = $this->is_test_mode() ? 'test' : 'live';
        $event_domain = strtolower((string)($data['domain'] ?? ''));
        // The webhook signature is checked with the configured environment's
        // secret. If Paystack supplies a domain, it must agree with that secret.
        if ('' !== $event_domain && $event_domain !== $expected_environment) {
            wpss_log('Paystack refund webhook domain did not match the configured credential environment.', 'error');
            return array('success' => false, 'error' => __('Paystack refund webhook belongs to a different environment. No local refund state was changed.', 'gabata-wpss-extensions'));
        }
        $environment = $expected_environment;
        // Paystack's refund webhook uses `reference` for the merchant-supplied
        // refund reference; `refund_reference` is not consistently populated.
        // Prefer the explicit field when present, then accept Paystack's `reference`.
        $event_reference = sanitize_text_field((string)($data['refund_reference'] ?? $data['reference'] ?? ''));
        $paystack_refund_id = sanitize_text_field((string)($data['id'] ?? ''));

        if ('NGN' !== $currency || $amount_minor <= 0) {
            return array('success' => false, 'error' => __('Paystack refund webhook has an invalid currency or amount.', 'gabata-wpss-extensions'));
        }

        if (in_array($status, array('pending', 'processing', 'needs-attention', 'failed'), true)) {
            $updated = PaystackRefundStore::update_for_event(
                $transaction_reference,
                $amount_minor,
                $environment,
                $status,
                $event_reference,
                $paystack_refund_id
            );
            if (!is_array($updated)) {
                wpss_log(
                    sprintf('Paystack refund event %s for transaction %s could not be persisted. Returning a retryable response.', $event, $transaction_reference),
                    'error'
                );
                return array(
                    'success' => false,
                    'retryable' => true,
                    'error' => __('Paystack refund status could not be saved locally. Retry this webhook; no WP Sell Services order was changed.', 'gabata-wpss-extensions'),
                );
            }
        }

        if (in_array($status, array('pending', 'processing'), true)) {
            wpss_log(sprintf('Paystack refund for transaction %s is %s; WP Sell Services will not mark the order refunded until processing completes.', $transaction_reference, $status), 'info');
            return array('success' => true, 'message' => sprintf(__('Paystack refund status received: %s.', 'gabata-wpss-extensions'), $status));
        }

        if ('needs-attention' === $status || 'failed' === $status) {
            wpss_log(
                sprintf('Paystack refund for transaction %s entered status "%s". The refund is not complete; administrator follow-up is required.', $transaction_reference, $status),
                'error'
            );
            return array('success' => true, 'message' => sprintf(__('Paystack refund requires follow-up: %s.', 'gabata-wpss-extensions'), $status));
        }

        if ('refund.processed' !== $event && 'processed' !== $status) {
            return array('success' => true, 'ignored' => true);
        }

        $verified = $this->api_request('transaction/verify/' . rawurlencode($transaction_reference), array(), 'GET');
        if (is_wp_error($verified)) {
            return array('success' => false, 'error' => $verified->get_error_message());
        }
        $transaction = $verified['data'] ?? array();
        if (empty($transaction['id'])
            || !ctype_digit((string)$transaction['id'])
            || !hash_equals($transaction_reference, (string)($transaction['reference'] ?? ''))
            || $environment !== strtolower((string)($transaction['domain'] ?? ''))
            || !in_array(strtolower((string)($transaction['status'] ?? '')), array('success', 'reversed'), true)
            || 'NGN' !== strtoupper((string)($transaction['currency'] ?? ''))) {
            return array('success' => false, 'error' => __('Could not verify the original successful NGN transaction for the processed refund.', 'gabata-wpss-extensions'));
        }

        if ($this->has_conflicting_refund_id(
            $transaction_reference,
            $amount_minor,
            $environment,
            $event_reference,
            $paystack_refund_id
        )) {
            wpss_log(
                sprintf('Paystack refund event for transaction %s carried a refund ID that conflicts with the stored merchant reference. No local state was changed.', $transaction_reference),
                'warning'
            );
            return array(
                'success' => true,
                'unmatched' => true,
                'message' => __('Paystack refund identifiers conflict with the stored attempt. No local state was changed; administrator review may be required.', 'gabata-wpss-extensions'),
            );
        }

        $stored = PaystackRefundStore::update_for_event(
            $transaction_reference,
            $amount_minor,
            $environment,
            'processed',
            $event_reference,
            $paystack_refund_id
        );

        if (!is_array($stored) || 'processed' !== (string)($stored['status'] ?? '')) {
            // Do not reconcile an ambiguous or unmatched webhook into WPSS.
            // The refund remains visible as unresolved for administrator review.
            wpss_log(
                sprintf(
                    'Paystack reported a processed refund for transaction %s, but the event could not be matched to one unique stored refund attempt. WP Sell Services was not changed.',
                    $transaction_reference
                ),
                'error'
            );
            return array(
                'success' => false,
                'retryable' => true,
                'unmatched' => true,
                'error' => __('Paystack reported a processed refund, but GABATA could not persist a unique matching refund attempt. Retry this webhook; WP Sell Services was not changed.', 'gabata-wpss-extensions'),
            );
        }

        $refund_id = '' !== $event_reference
            ? $event_reference
            : (string)$stored['refund_reference'];
        if ('' === $refund_id) {
            // Stable for repeated delivery of the same payload if Paystack omits
            // refund_reference; WPSS also deduplicates this identifier per order.
            $refund_id = 'gabata_evt_' . substr(hash('sha256', $transaction_reference . '|' . $amount_minor . '|' . wp_json_encode($data)), 0, 32);
        }

        if (0 === strpos((string)$stored['refund_reference'], 'gabata_unsettled_')) {
            set_transient('wpss_unsettled_' . md5(self::ID . '|' . (string)$transaction['id']), 1, WEEK_IN_SECONDS);
        }

        $wpss_context = array(
            'refund_id' => $refund_id,
            'currency' => 'NGN',
        ) + ((int)($stored['wpss_order_id'] ?? 0) > 0
            ? array('order_id' => (int)$stored['wpss_order_id'])
            : array());

        if (!$this->dispatch_wpss_refund_received(
            (string)$transaction['id'],
            (float)$amount_minor / 100,
            $wpss_context
        )) {
            wpss_log(
                sprintf('Processed Paystack refund for transaction %s could not safely acquire all WPSS order refund locks. WPSS reconciliation was deferred.', (string)$transaction['id']),
                'warning'
            );
            return array(
                'success' => false,
                'retryable' => true,
                'error' => __('Paystack confirmed the refund, but WP Sell Services order locks could not be acquired safely. Retry this webhook; WP Sell Services was not changed by this attempt.', 'gabata-wpss-extensions'),
            );
        }

        return array('success' => true, 'message' => __('Processed Paystack refund reconciled with WP Sell Services.', 'gabata-wpss-extensions'));
    }

    /**
     * Run WPSS refund reconciliation while holding its own order-level locks.
     *
     * WPSS acquires these same locks internally. Its OrderService lock is
     * re-entrant on the same database connection, so WPSS can safely nest
     * its hold while this outer hold prevents its deferred unlocked fallback.
     */
    private function dispatch_wpss_refund_received(string $transaction_id, float $amount, array $context): bool {
        if (!class_exists('\WPSellServices\Services\OrderService')
            || !method_exists('\WPSellServices\Services\OrderService', 'acquire_refund_lock')
            || !method_exists('\WPSellServices\Services\OrderService', 'release_refund_lock')) {
            return false;
        }

        global $wpdb;
        $order_ids = array();
        $explicit_order_id = (int)($context['order_id'] ?? 0);

        if ($explicit_order_id > 0) {
            $order_ids = array($explicit_order_id);
        } else {
            if (!is_object($wpdb) || !method_exists($wpdb, 'prepare')
                || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'get_results')) {
                return false;
            }

            $table = $wpdb->prefix . 'wpss_orders';
            $like = method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($table) : addcslashes($table, '_%\\\\');
            $found_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like));
            if ((string)$found_table !== $table || !empty($wpdb->last_error)) {
                return false;
            }

            $transaction_ids = array($transaction_id);
            $charge_id = sanitize_text_field((string)($context['charge_id'] ?? ''));
            if ('' !== $charge_id && !in_array($charge_id, $transaction_ids, true)) {
                $transaction_ids[] = $charge_id;
            }
            $placeholders = implode(', ', array_fill(0, count($transaction_ids), '%s'));
            $sql = $wpdb->prepare(
                "SELECT id FROM {$table} WHERE transaction_id IN ({$placeholders}) ORDER BY id ASC",
                $transaction_ids
            );
            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (!is_array($rows) || !empty($wpdb->last_error)) {
                return false;
            }

            foreach ($rows as $row) {
                $id = (int)(is_array($row) ? ($row['id'] ?? 0) : ($row->id ?? 0));
                if ($id <= 0) {
                    return false;
                }
                $order_ids[] = $id;
            }
            $order_ids = array_values(array_unique($order_ids));
            sort($order_ids, SORT_NUMERIC);
        }

        $locked_ids = array();
        try {
            foreach ($order_ids as $order_id) {
                if (!\WPSellServices\Services\OrderService::acquire_refund_lock($order_id)) {
                    return false;
                }
                $locked_ids[] = $order_id;
            }

            do_action('wpss_gateway_refund_received', self::ID, $transaction_id, $amount, $context);
            return true;
        } catch (\Throwable $error) {
            wpss_log('WPSS refund reconciliation raised an exception while GABATA held the order locks: ' . $error->getMessage(), 'error');
            return false;
        } finally {
            foreach (array_reverse($locked_ids) as $order_id) {
                \WPSellServices\Services\OrderService::release_refund_lock($order_id);
            }
        }
    }

    public function handle_webhook_callback(): void {
        $raw = file_get_contents('php://input');
        $paystack_signature = (string)($_SERVER['HTTP_PAYSTACK_SIGNATURE'] ?? '');
        $legacy_signature = (string)($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '');
        if (!is_string($raw) || !$this->verify_webhook_signature($raw, $paystack_signature, $legacy_signature)) {
            status_header(401); exit;
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) { status_header(400); exit; }
        $result = $this->handle_webhook($payload);
        status_header(!empty($result['success']) || !empty($result['ignored']) ? 200 : 500);
        exit;
    }

    public function handle_return(): void {
        if (empty($_GET['wpss_paystack_return'])) return;
        $raw_reference = $_GET['wpss_paystack_return'];
        if (!is_string($raw_reference)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
        $reference = sanitize_text_field(wp_unslash($raw_reference));
        $verified = $this->process_payment($reference);
        if (!empty($verified['success'])) {
            // A return URL is customer-facing, not a signed settlement webhook.
            // Bind it to the authenticated customer just like REST confirmation.
            $verified_customer_id = (int)($verified['metadata']['customer_id'] ?? 0);
            if (!is_user_logged_in() || $verified_customer_id !== get_current_user_id()) {
                wp_safe_redirect(home_url('/'));
                exit;
            }
            $result = $this->settle_or_refund($verified);
            if (empty($result['success'])) {
                wpss_log('Paystack return could not settle payment: ' . (string)($result['error'] ?? 'unknown error'), 'error');
            }
        }
        $orders_url = function_exists('wpss_get_dashboard_url') ? wpss_get_dashboard_url('orders') : '';
        wp_safe_redirect('' !== $orders_url ? $orders_url : home_url('/'));
        exit;
    }

    public function rest_create_intent(CheckoutIntent $intent, array $request) {
        $result = $this->create_payment($intent->amount, $intent->currency, $intent->metadata);
        if (empty($result['success'])) return new WP_Error('paystack_initialize_failed', $result['error'] ?? __('Could not start Paystack checkout.', 'gabata-wpss-extensions'), array('status' => 400));
        return new WP_REST_Response(array('gateway' => self::ID, 'reference' => $result['id'], 'authorization_url' => $result['authorization_url']), 201);
    }

    public function rest_confirm_payment(array $params) {
        $raw_payment_id = $params['payment_id'] ?? '';
        if (!is_string($raw_payment_id)) {
            return new WP_Error('paystack_invalid_payment_reference', __('Invalid Paystack payment reference.', 'gabata-wpss-extensions'), array('status' => 400));
        }
        $verified = $this->process_payment(sanitize_text_field($raw_payment_id));
        if (empty($verified['success'])) return new WP_Error('paystack_verification_failed', $verified['error'] ?? __('Could not verify Paystack payment.', 'gabata-wpss-extensions'), array('status' => 400));
        $meta = (array)$verified['metadata'];
        if ((int)($meta['customer_id'] ?? 0) !== get_current_user_id()) return new WP_Error('paystack_payment_not_yours', __('This payment does not belong to the current customer.', 'gabata-wpss-extensions'), array('status' => 403));
        $result = $this->settle_or_refund($verified);
        if (empty($result['success'])) return new WP_Error('paystack_settlement_failed', $result['error'] ?? __('Payment verified but settlement is pending.', 'gabata-wpss-extensions'), array('status' => 409));
        if (!empty($result['refunded'])) {
            return new WP_REST_Response(array('gateway' => self::ID, 'status' => 'refund_initiated', 'refund_status' => $result['refund_status'] ?? 'pending', 'message' => $result['message'] ?? ''), 200);
        }
        return new WP_REST_Response(array('gateway' => self::ID, 'order_id' => (int)($result['order_id'] ?? 0), 'status' => 'paid'));
    }

    public function get_settings_card(): ?array {
        return array('title' => $this->get_name(), 'description' => $this->get_description(), 'option_group' => self::OPTION, 'order' => 30, 'test_mode' => $this->is_test_mode());
    }

    public function render_payment_form(float $amount, string $currency, int $order_id): string {
        if (!$this->is_enabled() || !$this->supports_currency($currency)) return '';
        return '<div class="wpss-paystack-payment"><p>' . esc_html__('You will be redirected to Paystack to complete your payment securely.', 'gabata-wpss-extensions') . '</p><input type="hidden" name="wpss_paystack_nonce" value="' . esc_attr(wp_create_nonce('wpss_paystack_payment')) . '"></div>';
    }

    /** Start hosted checkout from the standard WPSS website checkout form. */
    public function ajax_process_payment(): void {
        $raw_nonce = $_POST['nonce'] ?? '';
        $nonce = is_string($raw_nonce) ? sanitize_text_field(wp_unslash($raw_nonce)) : '';
        if (!wp_verify_nonce($nonce, 'wpss_paystack_payment') && !wp_verify_nonce($nonce, 'wpss_checkout')) {
            wp_send_json_error(array('message' => __('Security check failed.', 'gabata-wpss-extensions')));
        }
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => __('Please sign in to continue.', 'gabata-wpss-extensions')));
        }
        wpss_gateway_require_enabled($this);
        if (function_exists('wpss_save_billing_from_request')) wpss_save_billing_from_request($_POST);
        $request = CheckoutIntentService::request_from_post($_POST);
        $intent = (new CheckoutIntentService())->resolve($request, get_current_user_id());
        if (is_wp_error($intent)) {
            wp_send_json_error(array('message' => $intent->get_error_message()));
        }
        $payment = $this->create_payment($intent->amount, $intent->currency, $intent->metadata);
        if (empty($payment['success']) || empty($payment['authorization_url'])) {
            wp_send_json_error(array('message' => $payment['error'] ?? __('Could not start Paystack checkout.', 'gabata-wpss-extensions')));
        }
        wp_send_json_success(array('redirect_url' => $payment['authorization_url']));
    }

    private function secret_key(): string {
        $field = $this->is_test_mode() ? 'test_secret_key' : 'live_secret_key';
        return trim((string)($this->settings[$field] ?? ''));
    }

    private function webhook_signing_secret(): string {
        $field = $this->is_test_mode() ? 'test_webhook_signing_secret' : 'live_webhook_signing_secret';
        return trim((string)($this->settings[$field] ?? ''));
    }

    /**
     * Verify Paystack's current timestamped signing-secret header, or its
     * legacy raw-body signature while the signing-secret migration is pending.
     * A present but invalid current header never falls back to the legacy one.
     */
    private function verify_webhook_signature(string $raw, string $paystack_signature, string $legacy_signature): bool {
        if ('' !== trim($paystack_signature)) {
            $secret = $this->webhook_signing_secret();
            if ('' === $secret) {
                return false;
            }

            $timestamp = null;
            $signatures = array();
            foreach (explode(',', $paystack_signature) as $part) {
                $separator = strpos($part, '=');
                if (false === $separator) {
                    continue;
                }
                $key = trim(substr($part, 0, $separator));
                $value = trim(substr($part, $separator + 1));
                if ('t' === $key) {
                    if (null !== $timestamp || !ctype_digit($value)) {
                        return false;
                    }
                    $timestamp = (int)$value;
                } elseif ('v1' === $key) {
                    $colon = strpos($value, ':');
                    if (false === $colon) {
                        continue;
                    }
                    $key_id = substr($value, 0, $colon);
                    $signature = substr($value, $colon + 1);
                    if (preg_match('/^whk_[A-Za-z0-9_-]+$/', $key_id)
                        && preg_match('/^[a-f0-9]{128}$/i', $signature)) {
                        $signatures[] = strtolower($signature);
                    }
                }
            }

            if (null === $timestamp || abs(time() - $timestamp) > 300 || empty($signatures)) {
                return false;
            }

            $expected = hash_hmac('sha512', (string)$timestamp . '.' . $raw, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
            return false;
        }

        $secret = $this->secret_key();
        if ('' === $secret || !preg_match('/^[a-f0-9]{128}$/i', $legacy_signature)) {
            return false;
        }
        return hash_equals(hash_hmac('sha512', $raw, $secret), strtolower($legacy_signature));
    }

    private function api_request(string $endpoint, array $data = array(), string $method = 'POST') {
        $secret = $this->secret_key();
        if ('' === $secret) return new WP_Error('paystack_missing_secret', __('Paystack secret key is not configured.', 'gabata-wpss-extensions'));
        $args = array(
            'method' => $method, 'timeout' => 30, 'redirection' => 0,
            'headers' => array('Authorization' => 'Bearer ' . $secret, 'Content-Type' => 'application/json', 'Accept' => 'application/json'),
        );
        if ('GET' !== $method) $args['body'] = wp_json_encode($data);
        $response = wp_safe_remote_request(self::API . ltrim($endpoint, '/'), $args);
        if (is_wp_error($response)) return new WP_Error('paystack_http_error', __('Could not connect to Paystack. The request outcome may be unknown; check the refund in Paystack before retrying.', 'gabata-wpss-extensions'));
        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($body) || empty($body['status'])) {
            $message = is_array($body) && !empty($body['message']) ? sanitize_text_field((string)$body['message']) : __('Unexpected Paystack response.', 'gabata-wpss-extensions');
            $error = new WP_Error('paystack_api_error', $message);
            $error->add_data(array('http_status' => $status), 'paystack_api_error');
            return $error;
        }
        return $body;
    }

    /**
     * Return the current environment's Nigerian banks for an administrator dropdown.
     * Results are cached briefly; account details are never part of this request.
     */
    public function get_nigerian_banks() {
        $environment = $this->is_test_mode() ? 'test' : 'live';
        $cache_key = 'gabata_paystack_ng_banks_' . $environment;
        $cached = get_transient($cache_key);
        if (is_array($cached)) return $cached;

        $banks = array();
        $page = 1;
        $reported_pages = 1;
        $max_pages = 20;
        do {
            $endpoint = 'bank?country=nigeria&use_cursor=false&perPage=100&page=' . $page;
            $response = $this->api_request($endpoint, array(), 'GET');
            if (is_wp_error($response)) {
                return new WP_Error('paystack_bank_list_unavailable', sprintf(
                    __('Could not load Paystack Nigerian banks: %s', 'gabata-wpss-extensions'),
                    $response->get_error_message()
                ));
            }
            if (!isset($response['data']) || !is_array($response['data'])) {
                return new WP_Error('paystack_bank_list_invalid', __('Paystack returned an invalid Nigerian bank list.', 'gabata-wpss-extensions'));
            }
            foreach ($response['data'] as $bank) {
                if (!is_array($bank) || !isset($bank['id'], $bank['name'])) continue;
                $id = (string)$bank['id'];
                $name = sanitize_text_field((string)$bank['name']);
                if (ctype_digit($id) && '' !== $name) $banks[$id] = array('id' => $id, 'name' => $name);
            }
            $meta = $response['meta'] ?? array();
            $reported_pages = is_array($meta) ? max(1, (int)($meta['pageCount'] ?? 1)) : 1;
            if ($reported_pages > $max_pages) {
                return new WP_Error('paystack_bank_list_incomplete', __('Paystack returned more Nigerian bank-list pages than GABATA safely loads. No bank options were offered.', 'gabata-wpss-extensions'));
            }
            $page++;
        } while ($page <= $reported_pages);

        if (empty($banks)) return new WP_Error('paystack_bank_list_empty', __('Paystack returned no usable Nigerian bank options.', 'gabata-wpss-extensions'));
        uasort($banks, static function (array $left, array $right): int {
            return strcasecmp($left['name'], $right['name']);
        });
        $banks = array_values($banks);
        set_transient($cache_key, $banks, 6 * HOUR_IN_SECONDS);
        return $banks;
    }

    /**
     * Confirm that the supplied numeric ID belongs to a Nigerian bank in Paystack.
     * The bank-list response is read-only; no customer account details are sent.
     */
    private function validate_paystack_bank_id(string $bank_id) {
        // Paystack defaults to 50 records per page. Request 100 and inspect
        // every reported page so valid banks are not rejected merely because
        // they appear after the first page.
        $page = 1;
        $page_count = 1;
        $max_pages = 20;

        do {
            $endpoint = 'bank?country=nigeria&use_cursor=false&perPage=100&page=' . $page;
            $response = $this->api_request($endpoint, array(), 'GET');
            if (is_wp_error($response)) {
                return new WP_Error('paystack_bank_lookup_failed', sprintf(
                    __('Could not verify the bank ID with Paystack: %s', 'gabata-wpss-extensions'),
                    $response->get_error_message()
                ));
            }

            $banks = $response['data'] ?? null;
            if (!is_array($banks)) {
                return new WP_Error('paystack_bank_list_invalid', __('Paystack returned an invalid Nigerian bank list. No refund retry was sent.', 'gabata-wpss-extensions'));
            }

            foreach ($banks as $bank) {
                if (is_array($bank) && (string)($bank['id'] ?? '') === $bank_id) {
                    return true;
                }
            }

            $meta = $response['meta'] ?? array();
            $reported_pages = is_array($meta) ? (int)($meta['pageCount'] ?? 1) : 1;
            $page_count = max(1, min($max_pages, $reported_pages));
            $page++;
        } while ($page <= $page_count);

        if ($reported_pages > $max_pages) {
            return new WP_Error('paystack_bank_list_incomplete', __('Paystack returned more bank-list pages than GABATA safely checks. No refund retry was sent; administrator review is required.', 'gabata-wpss-extensions'));
        }

        return new WP_Error('paystack_bank_id_invalid', __('The supplied bank ID was not found in the complete Nigerian bank list returned by Paystack. No refund retry was sent.', 'gabata-wpss-extensions'));
    }
}
