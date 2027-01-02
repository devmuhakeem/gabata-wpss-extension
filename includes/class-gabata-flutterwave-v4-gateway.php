<?php
/**
 * Flutterwave V4 gateway for WP Sell Services 2.1.0.
 *
 * Uses OAuth client credentials and V4 Orchestration hosted redirect flows.
 *
 * @package GABATA\\WPSS\\Gateways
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
    private const TOKEN_URL = 'https://idp.flutterwave.com/realms/flutterwave/protocol/openid-connect/token';
    private const TEST_API = 'https://developersandbox-api.flutterwave.com/';
    private const LIVE_API = 'https://f4bexperience.flutterwave.com/';
    private array $settings;
    private int $pending_refund_order_id = 0;

    public function __construct() {
        $value = get_option(self::OPTION, array());
        $this->settings = is_array($value) ? $value : array();
    }

    public function get_id(): string { return self::ID; }
    public function get_name(): string { return __('Flutterwave', 'gabata-wpss-extensions'); }
    public function get_description(): string { return __('Pay securely through Flutterwave V4 hosted checkout.', 'gabata-wpss-extensions'); }
    public function is_test_mode(): bool {
        // Safe default: a newly configured gateway starts in sandbox mode.
        return !array_key_exists('test_mode', $this->settings) || !empty($this->settings['test_mode']);
    }
    public function supports_currency(string $currency): bool { return 'NGN' === strtoupper($currency); }
    public function is_enabled(): bool {
        return !empty($this->settings['enabled'])
            && '' !== $this->client_id()
            && '' !== $this->client_secret()\n            && '' !== $this->webhook_secret_hash();
    }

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
            'test_mode' => array('type' => 'checkbox', 'label' => __('Use V4 sandbox credentials', 'gabata-wpss-extensions')),
            'test_client_id' => array('type' => 'password', 'label' => __('V4 sandbox Client ID', 'gabata-wpss-extensions')),
            'test_client_secret' => array('type' => 'password', 'label' => __('V4 sandbox Client Secret', 'gabata-wpss-extensions')),
            'test_encryption_key' => array('type' => 'password', 'label' => __('V4 sandbox Encryption Key (optional)', 'gabata-wpss-extensions')),
            'test_webhook_secret_hash' => array('type' => 'password', 'label' => __('Sandbox Webhook Secret Hash', 'gabata-wpss-extensions')),
            'live_client_id' => array('type' => 'password', 'label' => __('V4 live Client ID', 'gabata-wpss-extensions')),
            'live_client_secret' => array('type' => 'password', 'label' => __('V4 live Client Secret', 'gabata-wpss-extensions')),
            'live_encryption_key' => array('type' => 'password', 'label' => __('V4 live Encryption Key (optional)', 'gabata-wpss-extensions')),
            'live_webhook_secret_hash' => array('type' => 'password', 'label' => __('Live Webhook Secret Hash', 'gabata-wpss-extensions')),
        );
    }

    public function register_settings(): void {
        register_setting(self::OPTION, self::OPTION, array(
            'type' => 'array',
            'default' => array('test_mode' => 1),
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
        foreach (array(
            'test_client_id','test_client_secret','test_encryption_key','test_webhook_secret_hash',
            'live_client_id','live_client_secret','live_encryption_key','live_webhook_secret_hash'
        ) as $key) {
            $candidate = trim((string)($input[$key] ?? ''));
            $out[$key] = '' !== $candidate
                ? sanitize_text_field(wp_unslash($candidate))
                : (string)($old[$key] ?? '');
        }
        return $out;
    }

    public function render_settings_fields(): void {
        echo '<table class="form-table"><tbody>';
        foreach ($this->get_settings_fields() as $key => $field) {
            $name = self::OPTION . '[' . $key . ']';
            $value = $this->settings[$key] ?? '';
            echo '<tr><th scope="row"><label for="wpss-flutterwave-' . esc_attr($key) . '">' . esc_html($field['label']) . '</label></th><td>';
            if ('checkbox' === $field['type']) {
                echo '<input type="checkbox" id="wpss-flutterwave-' . esc_attr($key) . '" name="' . esc_attr($name) . '" value="1" ' . checked(!empty($value) || ('test_mode' === $key && !array_key_exists('test_mode', $this->settings)), true, false) . '>';
            } else {
                echo '<input class="regular-text" type="password" autocomplete="new-password" id="wpss-flutterwave-' . esc_attr($key) . '" name="' . esc_attr($name) . '" value="">';
                if ('' !== (string)$value) echo '<p class="description">' . esc_html__('A value is saved. Leave blank to keep it.', 'gabata-wpss-extensions') . '</p>';
            }
            echo '</td></tr>';
        }
        $callback = function_exists('wpss_get_payment_callback_url')
            ? wpss_get_payment_callback_url(self::ID)
            : add_query_arg(array('wpss_payment_callback' => 1, 'wpss_gateway' => self::ID), home_url('/'));
        echo '<tr><th>' . esc_html__('V4 webhook URL', 'gabata-wpss-extensions') . '</th><td><code>' . esc_html($callback) . '</code><p class="description">' . esc_html__('Register this URL in the matching Flutterwave V4 environment. Configure the V4 webhook secret hash below; V3 verif-hash is not used.', 'gabata-wpss-extensions') . '</p></td></tr>';
        echo '<tr><th>' . esc_html__('API version', 'gabata-wpss-extensions') . '</th><td><strong>Flutterwave V4</strong><p class="description">' . esc_html__('Uses OAuth 2.0 Client ID and Client Secret. The access token is cached server-side and refreshed before expiry. The Encryption Key is retained for future direct-card features; this hosted redirect flow does not collect or store card details on this site.', 'gabata-wpss-extensions') . '</p></td></tr>';
        echo '</tbody></table>';
    }

    private function credential(string $name): string {
        $key = ($this->is_test_mode() ? 'test_' : 'live_') . $name;
        return trim((string)($this->settings[$key] ?? ''));
    }
    private function client_id(): string { return $this->credential('client_id'); }
    private function client_secret(): string { return $this->credential('client_secret'); }
    private function webhook_secret_hash(): string { return $this->credential('webhook_secret_hash'); }
    private function api_base(): string { return $this->is_test_mode() ? self::TEST_API : self::LIVE_API; }
    private function environment(): string { return $this->is_test_mode() ? 'test' : 'live'; }

    /** Obtain and cache an OAuth access token, refreshing 60 seconds before expiry. */
    private function access_token() {
        $client_id = $this->client_id();
        $client_secret = $this->client_secret();
        if ('' === $client_id || '' === $client_secret) {
            return new WP_Error('flutterwave_v4_missing_credentials', __('Flutterwave V4 Client ID and Client Secret are required.', 'gabata-wpss-extensions'));
        }
        $cache_key = 'gabata_flw_v4_token_' . substr(hash('sha256', $this->environment() . '|' . $client_id . '|' . hash('sha256', $client_secret)), 0, 24);
        $cached = get_transient($cache_key);
        if (is_string($cached) && '' !== $cached) return $cached;

        $response = wp_remote_post(self::TOKEN_URL, array(
            'timeout' => 25,
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'),
            'body' => array(
                'client_id' => $client_id,
                'client_secret' => $client_secret,
                'grant_type' => 'client_credentials',
            ),
        ));
        if (is_wp_error($response)) return $response;
        $code = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode((string)wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($body) || empty($body['access_token'])) {
            return new WP_Error('flutterwave_v4_auth_failed', sprintf(__('Flutterwave V4 OAuth authentication failed (HTTP %d). Check the selected environment credentials.', 'gabata-wpss-extensions'), $code));
        }
        $expires = max(120, (int)($body['expires_in'] ?? 600) - 60);
        set_transient($cache_key, (string)$body['access_token'], $expires);
        return (string)$body['access_token'];
    }

    private function api_request(string $endpoint, array $body = array(), string $method = 'POST', array $extra_headers = array()) {
        $token = $this->access_token();
        if (is_wp_error($token)) return $token;
        $headers = array_merge(array(
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Trace-Id' => wp_generate_uuid4(),
        ), $extra_headers);
        $args = array('method' => strtoupper($method), 'timeout' => 35, 'headers' => $headers);
        if ('GET' !== strtoupper($method)) $args['body'] = wp_json_encode($body);
        $response = wp_remote_request($this->api_base() . ltrim($endpoint, '/'), $args);
        if (is_wp_error($response)) return $response;
        $code = (int)wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string)wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($decoded)) {
            return new WP_Error('flutterwave_v4_api_error', sprintf(__('Flutterwave V4 API request failed (HTTP %d).', 'gabata-wpss-extensions'), $code));
        }
        return $decoded;
    }

    public function create_payment(float $amount, string $currency, array $metadata = array()): array {
        if (!$this->supports_currency($currency) || $amount <= 0) {
            return array('success' => false, 'error' => __('Flutterwave currently supports positive NGN payments only.', 'gabata-wpss-extensions'));
        }
        $customer = get_userdata((int)($metadata['customer_id'] ?? 0));
        if (!$customer || !is_email($customer->user_email)) {
            return array('success' => false, 'error' => __('A valid WPSS customer email is required for Flutterwave checkout.', 'gabata-wpss-extensions'));
        }
        $reference = 'gfw-' . strtolower(wp_generate_uuid4());
        $wpss_metadata = $metadata;
        $wpss_metadata['amount'] = number_format($amount, 2, '.', '');
        $wpss_metadata['merchant_reference'] = $reference;
        $first_name = trim((string)get_user_meta($customer->ID, 'first_name', true));
        $last_name = trim((string)get_user_meta($customer->ID, 'last_name', true));
        $full_name = trim($first_name . ' ' . $last_name);
        if ('' === $full_name) $full_name = trim((string)$customer->display_name);

        $payload = array(
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'NGN',
            'reference' => $reference,
            'customer' => array(
                'email' => $customer->user_email,
                'name' => array_filter(array('first' => $first_name, 'last' => $last_name), static function($v) { return '' !== $v; }),
            ),
            'payment_method' => array('type' => 'card'),
            'redirect_url' => add_query_arg(array('wpss_flutterwave_return' => $reference), home_url('/')),
            'meta' => array('integration' => 'gabata-wpss-extensions', 'wpss' => $wpss_metadata),
        );
        if ('' === $first_name && '' === $last_name) {
            $payload['customer']['name'] = array('first' => $full_name);
        }
        $idempotency = 'gfw-checkout-' . substr(hash('sha256', $reference), 0, 40);
        $response = $this->api_request('orchestration/direct-charges', $payload, 'POST', array('X-Idempotency-Key' => $idempotency));
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = is_array($response['data'] ?? null) ? $response['data'] : array();
        $redirect = (string)($data['next_action']['redirect_url']['url'] ?? '');
        $charge_id = (string)($data['id'] ?? '');
        if ('success' !== strtolower((string)($response['status'] ?? '')) || '' === $charge_id || '' === $redirect) {
            return array('success' => false, 'error' => __('Flutterwave V4 did not return a valid charge ID and hosted redirect URL.', 'gabata-wpss-extensions'));
        }
        return array('success' => true, 'id' => $charge_id, 'reference' => $reference, 'authorization_url' => esc_url_raw($redirect));
    }

    /** Find a V4 charge by merchant reference when the browser redirect has no charge ID. */
    private function find_charge_by_reference(string $reference) {
        $response = $this->api_request('charges?' . http_build_query(array('reference' => $reference, 'page' => 1, 'size' => 10)), array(), 'GET');
        if (is_wp_error($response)) return $response;
        $rows = $response['data'] ?? array();
        if (!is_array($rows)) return new WP_Error('flutterwave_v4_charge_lookup_invalid', __('Flutterwave returned an invalid charge lookup response.', 'gabata-wpss-extensions'));
        $matches = array_values(array_filter($rows, static function($row) use ($reference) {
            return is_array($row) && hash_equals($reference, (string)($row['reference'] ?? ''));
        }));
        if (1 !== count($matches)) return new WP_Error('flutterwave_v4_charge_lookup_ambiguous', __('Flutterwave could not identify one unique charge for this payment reference.', 'gabata-wpss-extensions'));
        return (string)($matches[0]['id'] ?? '');
    }

    /** Verify the authoritative V4 charge record. Never trust redirect/webhook fields alone. */
    public function process_payment(string $payment_id): array {
        $payment_id = trim($payment_id);
        if (preg_match('/^gfw-[a-f0-9-]{36}$/i', $payment_id)) {
            $found = $this->find_charge_by_reference($payment_id);
            if (is_wp_error($found)) return array('success' => false, 'error' => $found->get_error_message());
            $payment_id = $found;
        }
        if (!preg_match('/^chg_[A-Za-z0-9_-]+$/', $payment_id)) {
            return array('success' => false, 'error' => __('Invalid Flutterwave V4 charge ID.', 'gabata-wpss-extensions'));
        }
        $response = $this->api_request('charges/' . rawurlencode($payment_id), array(), 'GET');
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = is_array($response['data'] ?? null) ? $response['data'] : array();
        $meta = $data['meta']['wpss'] ?? array();
        $reference = (string)($data['reference'] ?? '');
        $expected = (float)($meta['amount'] ?? 0);
        $actual = (float)($data['amount'] ?? 0);
        if ('success' !== strtolower((string)($response['status'] ?? ''))
            || !is_array($meta)
            || 'succeeded' !== strtolower((string)($data['status'] ?? ''))
            || !hash_equals($payment_id, (string)($data['id'] ?? ''))
            || !preg_match('/^gfw-[a-f0-9-]{36}$/i', $reference)
            || !hash_equals($reference, (string)($meta['merchant_reference'] ?? ''))
            || (int)($meta['customer_id'] ?? 0) <= 0
            || 'NGN' !== strtoupper((string)($data['currency'] ?? ''))
            || $expected <= 0 || $actual + 0.00001 < $expected) {
            return array('success' => false, 'error' => __('Flutterwave V4 verification did not match the charge ID, successful status, reference, NGN currency, amount and WPSS customer metadata.', 'gabata-wpss-extensions'));
        }
        return array(
            'success' => true,
            'transaction_id' => $payment_id,
            'transaction_reference' => $reference,
            'amount' => $actual,
            'currency' => 'NGN',
            'metadata' => $meta,
        );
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

    public function rest_create_intent(CheckoutIntent $intent, array $request) {
        $result = $this->create_payment($intent->amount, $intent->currency, $intent->metadata);
        if (empty($result['success'])) return new WP_Error('flutterwave_v4_initialize_failed', $result['error'] ?? __('Could not start Flutterwave V4 checkout.', 'gabata-wpss-extensions'), array('status' => 400));
        return new WP_REST_Response(array('gateway' => self::ID, 'reference' => $result['reference'], 'payment_id' => $result['id'], 'authorization_url' => $result['authorization_url']), 201);
    }

    public function rest_confirm_payment(array $params) {
        $raw_id = $params['payment_id'] ?? '';
        if (!is_string($raw_id)) return new WP_Error('flutterwave_v4_invalid_payment_id', __('Invalid Flutterwave V4 payment ID.', 'gabata-wpss-extensions'), array('status' => 400));
        $verified = $this->process_payment(sanitize_text_field($raw_id));
        if (empty($verified['success'])) return new WP_Error('flutterwave_v4_verification_failed', $verified['error'] ?? __('Could not verify Flutterwave V4 payment.', 'gabata-wpss-extensions'), array('status' => 400));
        if ((int)$verified['metadata']['customer_id'] !== get_current_user_id()) {
            return new WP_Error('flutterwave_v4_payment_not_yours', __('This payment does not belong to the current customer.', 'gabata-wpss-extensions'), array('status' => 403));
        }
        $result = $this->settle_verified_payment($verified);
        if (empty($result['success'])) return new WP_Error('flutterwave_v4_settlement_failed', $result['error'] ?? __('Payment settlement is pending.', 'gabata-wpss-extensions'), array('status' => 409));
        return new WP_REST_Response(array('gateway' => self::ID, 'order_id' => (int)($result['order_id'] ?? 0), 'status' => 'paid'));
    }

    public function handle_webhook(array $payload): array {
        $type = strtolower((string)($payload['type'] ?? ''));
        $data = $payload['data'] ?? array();
        if (!is_array($data)) return array('success' => false, 'error' => __('Flutterwave V4 webhook payload is invalid.', 'gabata-wpss-extensions'));
        if (false !== strpos($type, 'refund')) return $this->handle_refund_webhook($data);
        if (false === strpos($type, 'charge')) return array('success' => true, 'ignored' => true);
        $id = (string)($data['id'] ?? '');
        if ('' === $id) return array('success' => false, 'error' => __('Flutterwave V4 charge webhook is missing its charge ID.', 'gabata-wpss-extensions'));
        $verified = $this->process_payment($id);
        if (empty($verified['success'])) return $verified;
        return $this->settle_verified_payment($verified);
    }

    public function handle_webhook_callback(): void {
        $raw = file_get_contents('php://input');
        $provided = (string)($_SERVER['HTTP_FLUTTERWAVE_SIGNATURE'] ?? '');
        $secret = $this->webhook_secret_hash();
        if (!is_string($raw) || '' === $secret || '' === $provided) { status_header(401); exit; }
        $expected = base64_encode(hash_hmac('sha256', $raw, $secret, true));
        if (!hash_equals($expected, $provided)) { status_header(401); exit; }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) { status_header(400); exit; }
        $result = $this->handle_webhook($payload);
        status_header(!empty($result['success']) || !empty($result['ignored']) ? 200 : 500);
        exit;
    }

    public function handle_return(): void {
        if (!isset($_GET['wpss_flutterwave_return'])) return;
        $raw_reference = $_GET['wpss_flutterwave_return'];
        if (!is_string($raw_reference)) { wp_safe_redirect(home_url('/')); exit; }
        $reference = sanitize_text_field(wp_unslash($raw_reference));
        $verified = $this->process_payment($reference);
        if (!empty($verified['success'])
            && hash_equals($reference, (string)$verified['transaction_reference'])
            && is_user_logged_in()
            && (int)($verified['metadata']['customer_id'] ?? 0) === get_current_user_id()) {
            $this->settle_verified_payment($verified);
        }
        $url = function_exists('wpss_get_dashboard_url') ? wpss_get_dashboard_url('orders') : home_url('/');
        wp_safe_redirect($url);
        exit;
    }

    /** Capture the WPSS order before its gateway refund call. */
    public function capture_refund_order_context($handled, $order, $amount = null, $is_partial = false) {
        if (is_object($order) && self::ID === (string)($order->payment_method ?? '')
            && (int)($order->id ?? 0) > 0 && '' !== (string)($order->transaction_id ?? '')) {
            $this->pending_refund_order_id = (int)$order->id;
        }
        return $handled;
    }

    public function record_wpss_refund_order($order_id, $refund_result, $order): void {
        $this->pending_refund_order_id = 0;
        if (!is_array($refund_result) || !is_object($order) || self::ID !== (string)($order->payment_method ?? '')
            || (int)($order_id ?? 0) <= 0) return;
        $reference = (string)($refund_result['refund_id'] ?? $refund_result['refund_reference'] ?? '');
        if ('' !== $reference) FlutterwaveRefundStore::bind_wpss_order($reference, $this->environment(), (int)$order_id);
    }

    private function normalize_refund_status(string $status): string {
        $status = strtolower(trim($status));
        if (in_array($status, array('succeeded','completed'), true)) return 'processed';
        if (in_array($status, array('new','pending','requires_action'), true)) return 'processing';
        if (in_array($status, array('failed','cancelled'), true)) return 'failed';
        return 'needs-attention';
    }

    public function verify_refund(string $refund_id, string $charge_id, int $amount_minor): array {
        if (!preg_match('/^rfd_[A-Za-z0-9_-]+$/', $refund_id)
            || !preg_match('/^chg_[A-Za-z0-9_-]+$/', $charge_id) || $amount_minor <= 0) {
            return array('success' => false, 'error' => __('Invalid Flutterwave V4 refund identity.', 'gabata-wpss-extensions'));
        }
        $response = $this->api_request('refunds/' . rawurlencode($refund_id), array(), 'GET');
        if (is_wp_error($response)) return array('success' => false, 'error' => $response->get_error_message());
        $data = is_array($response['data'] ?? null) ? $response['data'] : array();
        $returned_amount = (int)round((float)($data['amount_refunded'] ?? 0) * 100);
        if ('success' !== strtolower((string)($response['status'] ?? ''))
            || !hash_equals($refund_id, (string)($data['id'] ?? ''))
            || !hash_equals($charge_id, (string)($data['charge_id'] ?? ''))
            || $returned_amount !== $amount_minor) {
            return array('success' => false, 'error' => __('Flutterwave V4 refund details did not match the stored refund ID, charge ID and amount.', 'gabata-wpss-extensions'));
        }
        $provider_status = strtolower((string)($data['status'] ?? ''));
        return array(
            'success' => true,
            'refund_id' => $refund_id,
            'charge_id' => $charge_id,
            'amount_minor' => $returned_amount,
            'provider_status' => $provider_status,
            'status' => $this->normalize_refund_status($provider_status),
        );
    }

    public function process_refund(string $transaction_id, ?float $amount = null, string $reason = ''): array {
        $environment = $this->environment();
        $wpss_order_id = $this->pending_refund_order_id;
        $this->pending_refund_order_id = 0;
        if (!preg_match('/^chg_[A-Za-z0-9_-]+$/', $transaction_id)) {
            return array('success' => false, 'error' => __('Invalid Flutterwave V4 charge ID.', 'gabata-wpss-extensions'));
        }
        if (!FlutterwaveRefundStore::acquire_transaction_lock($transaction_id, $environment)) {
            return array('success' => false, 'status' => 'processing', 'error' => __('A refund operation is already running for this Flutterwave charge. Reconcile it before retrying.', 'gabata-wpss-extensions'));
        }
        try {
            $verified = $this->process_payment($transaction_id);
            if (empty($verified['success'])) return array('success' => false, 'error' => (string)($verified['error'] ?? __('The original charge could not be verified. No refund was submitted.', 'gabata-wpss-extensions')));
            $original_minor = (int)round((float)$verified['amount'] * 100);
            $processed_minor = FlutterwaveRefundStore::processed_total_minor($transaction_id, $environment);
            $wp_minor = $this->get_wpss_recorded_refund_minor($transaction_id);
            if (null === $processed_minor || null === $wp_minor || $processed_minor !== $wp_minor) {
                return array('success' => false, 'status' => 'reconciliation-pending', 'error' => __('The GABATA refund ledger and WP Sell Services refund totals do not reconcile. No refund was submitted.', 'gabata-wpss-extensions'));
            }
            $active = FlutterwaveRefundStore::find_active($transaction_id, $environment);
            if (false === $active) return array('success' => false, 'status' => 'reconciliation-pending', 'error' => __('GABATA could not check for an existing refund. No new request was submitted.', 'gabata-wpss-extensions'));
            if (is_array($active)) return array('success' => false, 'status' => (string)$active['status'], 'refund_id' => (string)$active['refund_reference'], 'error' => __('An unresolved refund already exists for this charge. Reconcile it before submitting another.', 'gabata-wpss-extensions'));
            $refund_minor = null === $amount ? ($original_minor - $processed_minor) : (int)round($amount * 100);
            if ($refund_minor <= 0 || $original_minor <= 0 || $processed_minor + $refund_minor > $original_minor) {
                return array('success' => false, 'error' => __('Refund amount must be positive and cannot exceed the remaining verified charge balance.', 'gabata-wpss-extensions'));
            }
            $reference = 'gfw-rfd-' . strtolower(wp_generate_uuid4());
            if (!FlutterwaveRefundStore::create(array(
                'transaction_id' => $transaction_id,
                'transaction_reference' => (string)$verified['transaction_reference'],
                'flutterwave_ref' => $transaction_id,
                'refund_reference' => $reference,
                'wpss_order_id' => $wpss_order_id,
                'amount_minor' => $refund_minor,
                'environment' => $environment,
            ))) return array('success' => false, 'error' => __('Could not persist the refund attempt safely. No Flutterwave request was sent.', 'gabata-wpss-extensions'));
            $reason_text = strtolower(trim($reason));
            $provider_reason = 'requested_by_customer';
            if (in_array($reason_text, array('duplicate','fraudulent','expired_uncaptured_charge'), true)) $provider_reason = $reason_text;
            $payload = array(
                'charge_id' => $transaction_id,
                'amount' => number_format($refund_minor / 100, 2, '.', ''),
                'reason' => $provider_reason,
                'meta' => array('gabata_refund_reference' => $reference, 'wpss_order_id' => $wpss_order_id),
            );
            $idempotency = 'gfw-refund-' . substr(hash('sha256', $reference), 0, 40);
            $response = $this->api_request('refunds', $payload, 'POST', array('X-Idempotency-Key' => $idempotency));
            if (is_wp_error($response)) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => __('Flutterwave did not confirm the refund response. The attempt is held to prevent duplicate submission; reconcile it before retrying.', 'gabata-wpss-extensions'));
            }
            $data = is_array($response['data'] ?? null) ? $response['data'] : array();
            $provider_id = (string)($data['id'] ?? '');
            $returned_charge = (string)($data['charge_id'] ?? '');
            $returned_minor = (int)round((float)($data['amount_refunded'] ?? 0) * 100);
            if ('success' !== strtolower((string)($response['status'] ?? ''))
                || !preg_match('/^rfd_[A-Za-z0-9_-]+$/', $provider_id)
                || !hash_equals($transaction_id, $returned_charge) || $returned_minor !== $refund_minor) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => __('Flutterwave returned refund details that did not match the saved charge and amount. The attempt remains held for review.', 'gabata-wpss-extensions'));
            }
            $status = $this->normalize_refund_status((string)($data['status'] ?? ''));
            if ('needs-attention' === $status || !FlutterwaveRefundStore::update($reference, $environment, $status, $provider_id, $transaction_id)) {
                return array('success' => false, 'status' => 'initiating', 'refund_id' => $reference, 'error' => __('Flutterwave returned an unknown refund state or GABATA could not persist it. The attempt remains held for review.', 'gabata-wpss-extensions'));
            }
            if ('processed' === $status) {
                return array('success' => true, 'manual' => false, 'refund_id' => $reference, 'refund_reference' => $reference, 'transaction_id' => $transaction_id, 'status' => 'processed', 'amount' => $refund_minor / 100, 'currency' => 'NGN');
            }
            return array('success' => false, 'manual' => false, 'status' => $status, 'refund_id' => $reference, 'refund_reference' => $reference, 'error' => __('Flutterwave accepted the refund request, but it is not yet confirmed as completed. WP Sell Services will only be updated after final confirmation.', 'gabata-wpss-extensions'));
        } finally {
            FlutterwaveRefundStore::release_transaction_lock($transaction_id, $environment);
        }
    }

    private function handle_refund_webhook(array $data): array {
        $environment = $this->environment();
        $provider_id = (string)($data['id'] ?? '');
        if (!preg_match('/^rfd_[A-Za-z0-9_-]+$/', $provider_id)) return array('success' => false, 'error' => __('Flutterwave V4 refund event is missing a valid refund ID.', 'gabata-wpss-extensions'));
        $stored = FlutterwaveRefundStore::find_by_provider_id($provider_id, $environment);
        if (false === $stored) return array('success' => false, 'retryable' => true, 'error' => __('Could not query the GABATA refund ledger. Retry this webhook.', 'gabata-wpss-extensions'));
        if (!is_array($stored)) {
            // Recover an initiation whose HTTP response was lost: require one
            // unique pending local attempt matching both charge and amount.
            $event_charge_id = (string)($data['charge_id'] ?? '');
            $event_amount_minor = (int)round((float)($data['amount_refunded'] ?? $data['amount'] ?? 0) * 100);
            if (preg_match('/^chg_[A-Za-z0-9_-]+$/', $event_charge_id) && $event_amount_minor > 0) {
                $stored = FlutterwaveRefundStore::find_unbound_attempt(
                    $event_charge_id,
                    $environment,
                    $event_charge_id,
                    $event_amount_minor
                );
            }
        }
        if (false === $stored) return array('success' => false, 'retryable' => true, 'error' => __('Could not reconcile the unbound refund attempt. Retry this webhook.', 'gabata-wpss-extensions'));
        if (!is_array($stored)) return array('success' => false, 'retryable' => true, 'error' => __('No unique GABATA refund attempt matched this event. WPSS was not changed.', 'gabata-wpss-extensions'));
        $charge_id = (string)$stored['transaction_id'];
        if (!FlutterwaveRefundStore::acquire_transaction_lock($charge_id, $environment)) return array('success' => false, 'retryable' => true, 'error' => __('This refund is currently being reconciled. Retry the webhook.', 'gabata-wpss-extensions'));
        try {
            $verified = $this->verify_refund($provider_id, $charge_id, (int)$stored['amount_minor']);
            if (empty($verified['success'])) return $verified;
            $status = (string)$verified['status'];
            if (!FlutterwaveRefundStore::update((string)$stored['refund_reference'], $environment, $status, $provider_id, $charge_id)) {
                return array('success' => false, 'retryable' => true, 'error' => __('Verified refund state could not be saved. Retry this webhook.', 'gabata-wpss-extensions'));
            }
            if ('processed' !== $status) return array('success' => true, 'message' => __('Refund is not in a final successful state; WP Sell Services was not updated.', 'gabata-wpss-extensions'));
            $context = array('refund_id' => (string)$stored['refund_reference'], 'currency' => 'NGN');
            if ((int)$stored['wpss_order_id'] > 0) $context['order_id'] = (int)$stored['wpss_order_id'];
            if (!$this->dispatch_wpss_refund_received($charge_id, (int)$stored['amount_minor'] / 100, $context)) {
                return array('success' => false, 'retryable' => true, 'error' => __('Flutterwave confirmed the refund, but WP Sell Services reconciliation was deferred. Retry this webhook.', 'gabata-wpss-extensions'));
            }
            return array('success' => true, 'message' => __('Flutterwave V4 refund was verified and reconciled with WP Sell Services.', 'gabata-wpss-extensions'));
        } finally {
            FlutterwaveRefundStore::release_transaction_lock($charge_id, $environment);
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
        if (empty($order_ids)) return false;
        $locked = array();
        try {
            foreach ($order_ids as $id) {
                if (!$class::acquire_refund_lock($id)) return false;
                $locked[] = $id;
            }
            do_action('wpss_gateway_refund_received', self::ID, $transaction_id, $amount, $context);
            return true;
        } catch (\Throwable $e) {
            if (function_exists('wpss_log')) wpss_log('Flutterwave V4 refund reconciliation failed: ' . $e->getMessage(), 'error');
            return false;
        } finally {
            foreach (array_reverse($locked) as $id) $class::release_refund_lock($id);
        }
    }

    private function get_wpss_recorded_refund_minor(string $transaction_id): ?int {
        global $wpdb;
        $table = $wpdb->prefix . 'wpss_orders';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table || !empty($wpdb->last_error)) return null;
        $amount = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(refunded_amount), 0) FROM {$table} WHERE transaction_id = %s AND payment_method = %s",
            $transaction_id, self::ID
        ));
        if (null === $amount || !empty($wpdb->last_error)) return null;
        return (int)round((float)$amount * 100);
    }

    public function get_settings_card(): ?array {
        return array('title' => $this->get_name(), 'description' => $this->get_description(), 'option_group' => self::OPTION, 'order' => 40, 'test_mode' => $this->is_test_mode());
    }

    public function render_payment_form(float $amount, string $currency, int $order_id): string {
        if (!$this->is_enabled() || !$this->supports_currency($currency)) return '';
        return '<div class="wpss-flutterwave-payment"><p>' . esc_html__('You will be redirected to Flutterwave to complete your payment securely.', 'gabata-wpss-extensions') . '</p></div>';
    }
}
