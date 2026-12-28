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
        add_action('admin_init', array($this, 'register_settings'));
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
        foreach (array('test_secret_key', 'live_secret_key') as $key) {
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
                if (!empty($value)) echo '<p class="description">' . esc_html__('A key is saved. Leave blank to keep it.', 'gabata-wpss-extensions') . '</p>';
            }
            echo '<p class="description">' . esc_html($field['description']) . '</p></td></tr>';
        }
        $url = function_exists('wpss_get_payment_callback_url') ? wpss_get_payment_callback_url(self::ID) : home_url('/?wpss_payment_callback=1&wpss_gateway=paystack');
        echo '<tr><th>' . esc_html__('Webhook URL', 'gabata-wpss-extensions') . '</th><td><code>' . esc_html($url) . '</code><p class="description">' . esc_html__('Subscribe to the charge.success event in Paystack.', 'gabata-wpss-extensions') . '</p></td></tr>';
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
        if ('success' !== ($data['status'] ?? '') || !is_array($meta) || empty($meta['customer_id'])) {
            return array('success' => false, 'error' => __('Paystack has not verified a successful payment with valid WPSS metadata.', 'gabata-wpss-extensions'));
        }
        return array(
            'success' => true,
            'transaction_id' => (string)($data['id'] ?? $payment_id),
            'amount' => (float)($data['amount'] ?? 0) / 100,
            'currency' => strtoupper((string)($data['currency'] ?? '')),
            'metadata' => $meta,
        );
    }

    public function process_refund(string $transaction_id, ?float $amount = null, string $reason = ''): array {
        return array('success' => false, 'error' => __('Refunds are not implemented in this release. Use Paystack Dashboard and reconcile the refund manually.', 'gabata-wpss-extensions'));
    }

    public function handle_webhook(array $payload): array {
        if ('charge.success' !== ($payload['event'] ?? '')) return array('success' => true, 'ignored' => true);
        $verified = $this->process_payment((string)($payload['data']['reference'] ?? ''));
        if (empty($verified['success'])) return $verified;
        return (new CheckoutIntentService())->settle_from_metadata(
            self::ID,
            (string)$verified['transaction_id'],
            (float)$verified['amount'],
            (string)$verified['currency'],
            (array)$verified['metadata'],
            (int)$verified['metadata']['customer_id']
        );
    }

    public function handle_webhook_callback(): void {
        $raw = file_get_contents('php://input');
        $signature = (string)($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '');
        $secret = $this->secret_key();
        if ('' === $secret || '' === $signature || !is_string($raw) || !hash_equals(hash_hmac('sha512', $raw, $secret), $signature)) {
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
        $reference = sanitize_text_field(wp_unslash($_GET['wpss_paystack_return']));
        $verified = $this->process_payment($reference);
        if (!empty($verified['success'])) {
            (new CheckoutIntentService())->settle_from_metadata(
                self::ID, (string)$verified['transaction_id'], (float)$verified['amount'],
                (string)$verified['currency'], (array)$verified['metadata'], (int)$verified['metadata']['customer_id']
            );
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
        $verified = $this->process_payment(sanitize_text_field((string)($params['payment_id'] ?? '')));
        if (empty($verified['success'])) return new WP_Error('paystack_verification_failed', $verified['error'] ?? __('Could not verify Paystack payment.', 'gabata-wpss-extensions'), array('status' => 400));
        $meta = (array)$verified['metadata'];
        if ((int)($meta['customer_id'] ?? 0) !== get_current_user_id()) return new WP_Error('paystack_payment_not_yours', __('This payment does not belong to the current customer.', 'gabata-wpss-extensions'), array('status' => 403));
        $result = (new CheckoutIntentService())->settle_from_metadata(self::ID, (string)$verified['transaction_id'], (float)$verified['amount'], (string)$verified['currency'], $meta, get_current_user_id());
        if (empty($result['success'])) return new WP_Error('paystack_settlement_failed', $result['error'] ?? __('Payment verified but settlement is pending.', 'gabata-wpss-extensions'), array('status' => 409));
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
        $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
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

    private function api_request(string $endpoint, array $data = array(), string $method = 'POST') {
        $secret = $this->secret_key();
        if ('' === $secret) return new WP_Error('paystack_missing_secret', __('Paystack secret key is not configured.', 'gabata-wpss-extensions'));
        $args = array(
            'method' => $method, 'timeout' => 30, 'redirection' => 0,
            'headers' => array('Authorization' => 'Bearer ' . $secret, 'Content-Type' => 'application/json', 'Accept' => 'application/json'),
        );
        if ('GET' !== $method) $args['body'] = wp_json_encode($data);
        $response = wp_safe_remote_request(self::API . ltrim($endpoint, '/'), $args);
        if (is_wp_error($response)) return new WP_Error('paystack_http_error', __('Could not connect to Paystack. Please retry.', 'gabata-wpss-extensions'));
        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($body) || empty($body['status'])) {
            $message = is_array($body) && !empty($body['message']) ? sanitize_text_field((string)$body['message']) : __('Unexpected Paystack response.', 'gabata-wpss-extensions');
            return new WP_Error('paystack_api_error', $message);
        }
        return $body;
    }
}
