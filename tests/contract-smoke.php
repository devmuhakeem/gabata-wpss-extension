<?php
/** Lightweight WP Sell Services 2.1.0 gateway, refund-store, and refund-admin smoke test. */
namespace {
    define('ABSPATH', __DIR__);
    define('ARRAY_A', 'ARRAY_A');
    function get_option($key, $default = false) {
        if ('wpss_flutterwave_settings' === $key) return array('enabled' => 1, 'test_mode' => 1, 'test_secret_key' => 'sk_test_runtime', 'test_webhook_secret_hash' => 'whsec_runtime');
        return $default;
    }
    function is_wp_error($value) { return $value instanceof \WP_Error; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_remote_request($url, $args = array()) {
        $GLOBALS['flutterwave_http_requests'][] = array($url, $args);
        if (empty($GLOBALS['flutterwave_http_queue'])) return new \WP_Error('no_mock', 'No mocked Flutterwave response.');
        return array('response' => array('code' => 200), 'body' => json_encode(array_shift($GLOBALS['flutterwave_http_queue'])));
    }
    function wp_remote_retrieve_response_code($response) { return (int)($response['response']['code'] ?? 0); }
    function wp_remote_retrieve_body($response) { return (string)($response['body'] ?? ''); }
    function __($text, $domain = null) { return $text; }
    function current_time($type, $gmt = false) { return '2026-12-29 00:00:00'; }
    function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string)$value)); }
    function sanitize_text_field($value) { return trim(strip_tags((string)$value)); }

    final class RefundStoreTestDb {
        public string $prefix = 'wp_';
        public array $results = array();
        public array $row_sequence = array();
        public array $rows = array();
        public int $get_results_calls = 0;
        public int $query_calls = 0;
        public string $last_query = '';
        public function prepare($query, ...$args) {
            if (1 === count($args) && is_array($args[0])) $args = $args[0];
            $index = 0;
            return preg_replace_callback('/%[sd]/', function ($match) use (&$index, $args) {
                $value = $args[$index++] ?? '';
                return '%d' === $match[0] ? (string)(int)$value : "'" . addslashes((string)$value) . "'";
            }, $query);
        }
        public function get_results($query, $format = null) {
            $this->get_results_calls++;
            return $this->results;
        }
        public function get_row($query, $format = null) {
            return count($this->row_sequence) ? array_shift($this->row_sequence) : null;
        }
        public function query($query) {
            $this->query_calls++;
            $this->last_query = $query;
            if (!preg_match("/SET status = '([^']+)'/", $query, $status_match)
                || !preg_match("/WHERE refund_reference = '([^']+)' AND environment = '([^']+)'/", $query, $key_match)) {
                return 0;
            }
            $reference = $key_match[1];
            if (!isset($this->rows[$reference])) return 0;
            foreach (array('processed', 'failed', 'retrying') as $terminal) {
                if (strpos($query, "status <> '{$terminal}'") !== false
                    && $this->rows[$reference]['status'] === $terminal) {
                    return 0;
                }
            }
            $this->rows[$reference]['status'] = $status_match[1];
            return 1;
        }
    }
    $GLOBALS['flutterwave_http_queue'] = array();
    $GLOBALS['flutterwave_http_requests'] = array();
    class WP_Error { public function __construct(...$args) {} }
    class WP_REST_Response { public function __construct(...$args) {} }
}
namespace WPSellServices\Checkout {
    class CheckoutIntent { public float $amount = 100; public string $currency = 'NGN'; public array $metadata = array(); }
    class CheckoutIntentService {
        public function settle_from_metadata(string $gateway_id, string $transaction_id, float $amount, string $currency, array $metadata, int $buyer_id): array { return array('success' => true); }
    }
}
namespace WPSellServices\Integrations\Contracts {
    interface PaymentGatewayInterface {
        public function get_id(): string;
        public function get_name(): string;
        public function get_description(): string;
        public function is_enabled(): bool;
        public function supports_currency(string $currency): bool;
        public function init(): void;
        public function create_payment(float $amount, string $currency, array $metadata = array()): array;
        public function process_payment(string $payment_id): array;
        public function process_refund(string $transaction_id, ?float $amount = null, string $reason = ''): array;
        public function handle_webhook(array $payload): array;
        public function get_settings_fields(): array;
        public function render_payment_form(float $amount, string $currency, int $order_id): string;
        public function rest_create_intent(\WPSellServices\Checkout\CheckoutIntent $intent, array $request);
        public function rest_confirm_payment(array $params);
        public function get_settings_card(): ?array;
    }
}
namespace WPSellServices\Integrations\Gateways {
    abstract class AbstractPaymentGateway implements \WPSellServices\Integrations\Contracts\PaymentGatewayInterface {
        public static function gateway_in_test_mode(object $gateway): bool {
            return is_callable(array($gateway, 'is_test_mode')) && (bool)$gateway->is_test_mode();
        }
    }
}
namespace {
    require_once __DIR__ . '/../includes/class-gabata-paystack-refund-store.php';
    require_once __DIR__ . '/../includes/class-gabata-paystack-refund-admin.php';
    require_once __DIR__ . '/../includes/class-gabata-paystack-gateway.php';
    require_once __DIR__ . '/../includes/class-gabata-flutterwave-gateway.php';

    $gateway_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-gateway.php');
    if (strpos($gateway_source, 'if (!is_user_logged_in() || $verified_customer_id !== get_current_user_id())') === false
        || strpos($gateway_source, 'verified_customer_id = (int)') === false) {
        throw new \RuntimeException('The Paystack customer return handler must bind settlement to the authenticated payment owner.');
    }
    foreach (array('returned_reference', 'returned_domain', 'expected_domain', 'amount_minor', 'hash_equals', 'strtoupper', 'currency', 'ctype_digit', 'returned_amount_minor', 'refund_reference', 'transaction_reference', 'transaction_matches', 'transaction_id', 'processed_minor !== $wp_recorded_minor', 'expected_environment', 'event_domain', 'different environment', '$transaction[\'reference\']', '$transaction[\'domain\']', 'is_string($raw_nonce)', 'is_string($raw_payment_id)', 'requested_identity_matches', 'configured environment. No refund was submitted.', 'The refund lookup did not match the requested Paystack transaction ID and configured environment. No refund was submitted.', 'Paystack returned a refund that did not match the stored reference') as $required) {
        if (strpos($gateway_source, $required) === false) {
            throw new \RuntimeException('Payment verification must bind the returned reference, currency, environment, positive amount, and numeric Paystack transaction ID.');
        }
    }

    $gateway = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackGateway::class);
    if (!$gateway->isInstantiable()) throw new \RuntimeException('Gateway is not instantiable.');
    foreach (array('init', 'process_refund', 'handle_webhook', 'rest_create_intent', 'rest_confirm_payment', 'handle_webhook_callback', 'handle_return', 'is_test_mode', 'get_nigerian_banks') as $method) {
        if (!$gateway->hasMethod($method)) throw new \RuntimeException('Missing gateway method: ' . $method);
    }

    $admin = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackRefundAdmin::class);
    foreach (array('init', 'register_dashboard_widget', 'render_dashboard_widget', 'render_recovery_notice', 'redirect_with_notice', 'format_order_ids') as $method) {
        if (!$admin->hasMethod($method)) throw new \RuntimeException('Missing refund-admin method: ' . $method);
    }
    $format_orders = $admin->getMethod('format_order_ids');
    $format_orders->setAccessible(true);
    $formatted_orders = $format_orders->invoke(null, '101, 102, 102, invalid, 103');
    if ($formatted_orders !== '#101, #102, #103') {
        throw new \RuntimeException('Refund admin did not format multiple linked order IDs correctly.');
    }
    $admin_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-refund-admin.php');
    foreach (array('is_string($raw_reference)', 'is_string($raw_account_number)', 'is_string($raw_bank_id)') as $required) {
        if (strpos($admin_source, $required) === false) {
            throw new \RuntimeException('Refund admin handler must reject malformed array inputs safely.');
        }
    }
    if (strpos($admin_source, 'GROUP_CONCAT(DISTINCT o.id ORDER BY o.id SEPARATOR') === false
        || strpos($admin_source, 'GROUP BY r.id') === false) {
        throw new \RuntimeException('Refund admin query must aggregate matching WPSS orders into one refund row.');
    }

    $store_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-refund-store.php');
    if (strpos($store_source, "'retrying'") === false
        || strpos($store_source, "status <> 'retrying'") === false
        || strpos($store_source, 'account_number') !== false) {
        throw new \RuntimeException('Refund store must lock uncertain retries, ignore stale needs-attention events, and never persist customer account numbers.');
    }

    $store = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackRefundStore::class);
    foreach (array('install', 'maybe_install', 'acquire_transaction_lock', 'release_transaction_lock', 'find_active', 'find_by_reference', 'find_for_event', 'processed_total_minor', 'create', 'update', 'update_for_event') as $method) {
        if (!$store->hasMethod($method)) throw new \RuntimeException('Missing refund-store method: ' . $method);
    }

    // Exercise the reconciliation matching rules without a live WordPress database.
    $wpdb = new RefundStoreTestDb();
    $GLOBALS['wpdb'] = $wpdb;
    $wpdb->results = array(
        array('refund_reference' => 'attempt_a', 'transaction_reference' => 'tx_1', 'amount_minor' => 5000, 'environment' => 'test', 'status' => 'processed'),
        array('refund_reference' => 'attempt_b', 'transaction_reference' => 'tx_1', 'amount_minor' => 5000, 'environment' => 'test', 'status' => 'pending'),
    );
    if (null !== \GABATA\WPSS\Gateways\PaystackRefundStore::find_for_event('tx_1', 5000, 'test')) {
        throw new \RuntimeException('Ambiguous transaction+amount webhook matching must return null.');
    }

    $wpdb->results = array(
        array('refund_reference' => 'attempt_a', 'transaction_reference' => 'tx_1', 'amount_minor' => 5000, 'environment' => 'test', 'status' => 'pending'),
    );
    $unique = \GABATA\WPSS\Gateways\PaystackRefundStore::find_for_event('tx_1', 5000, 'test');
    if (!is_array($unique) || 'attempt_a' !== $unique['refund_reference']) {
        throw new \RuntimeException('A single unambiguous transaction+amount match should be accepted.');
    }

    // A supplied but unknown unique identifier must not fall back to weak matching.
    $wpdb->row_sequence = array(null);
    $before_fallback_calls = $wpdb->get_results_calls;
    $unmatched = \GABATA\WPSS\Gateways\PaystackRefundStore::update_for_event('tx_1', 5000, 'test', 'processed', 'unknown_reference', '');
    if (null !== $unmatched || $wpdb->get_results_calls !== $before_fallback_calls) {
        throw new \RuntimeException('Unknown explicit refund references must not trigger fallback matching.');
    }

    // Simulate persisted state transitions, not merely SQL-string construction.
    $wpdb->rows['attempt_a'] = array('status' => 'processed');
    \GABATA\WPSS\Gateways\PaystackRefundStore::update('attempt_a', 'test', 'failed');
    if ('processed' !== $wpdb->rows['attempt_a']['status']) {
        throw new \RuntimeException('A delayed failed event must not downgrade a processed refund.');
    }
    \GABATA\WPSS\Gateways\PaystackRefundStore::update('attempt_a', 'test', 'pending');
    if ('processed' !== $wpdb->rows['attempt_a']['status']) {
        throw new \RuntimeException('A delayed pending event must not downgrade a processed refund.');
    }
    $wpdb->rows['attempt_a']['status'] = 'failed';
    \GABATA\WPSS\Gateways\PaystackRefundStore::update('attempt_a', 'test', 'pending');
    if ('failed' !== $wpdb->rows['attempt_a']['status']) {
        throw new \RuntimeException('A pending event must not overwrite a failed refund.');
    }
    \GABATA\WPSS\Gateways\PaystackRefundStore::update('attempt_a', 'test', 'processed');
    if ('processed' !== $wpdb->rows['attempt_a']['status']) {
        throw new \RuntimeException('A later authoritative processed event must resolve an earlier failed state.');
    }

    // A uniquely matched event returns the persisted state after the update.
    $wpdb->results = array(
        array('refund_reference' => 'attempt_a', 'transaction_reference' => 'tx_1', 'amount_minor' => 5000, 'environment' => 'test', 'status' => 'pending'),
    );
    $wpdb->row_sequence = array(
        array('refund_reference' => 'attempt_a', 'transaction_reference' => 'tx_1', 'amount_minor' => 5000, 'environment' => 'test', 'status' => 'processed'),
    );
    $updated = \GABATA\WPSS\Gateways\PaystackRefundStore::update_for_event('tx_1', 5000, 'test', 'processed');
    if (!is_array($updated) || 'processed' !== $updated['status'] || 0 === $wpdb->query_calls) {
        throw new \RuntimeException('Refund event reconciliation must return the persisted status.');
    }

    if (!$gateway->hasMethod('retry_needs_attention_refund')) {
        throw new \RuntimeException('Missing needs-attention recovery method.');
    }
    $admin_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-refund-admin.php');
    foreach (array("add_action('admin_notices'", 'render_recovery_notice', 'set_transient', 'get_transient', 'delete_transient', 'redirect_with_notice', '5 * MINUTE_IN_SECONDS') as $required) {
        if (strpos($admin_source, $required) === false) throw new \RuntimeException('Recovery results must use one-time global admin notices.');
    }
    if (strpos($admin_source, 'account_number') === false || strpos($admin_source, 'preg_replace') === false) {
        throw new \RuntimeException('Recovery notice handling must redact potential account details.');
    }
    foreach (array('admin_post_gabata_retry_paystack_refund', 'current_user_can', 'check_admin_referer', 'Retry Existing Refund') as $required) {
        if (strpos($admin_source, $required) === false) {
            throw new \RuntimeException('Missing secure refund recovery control: ' . $required);
        }
    }
    if (strpos($admin_source, 'name="bank_id"') === false
        || strpos($admin_source, 'get_bank_options') === false
        || strpos($admin_source, 'Select the customer bank') === false
        || strpos($admin_source, 'Paystack bank ID') !== false) {
        throw new \RuntimeException('Refund recovery must offer Paystack bank names with mapped IDs, not a manually typed bank ID.');
    }
    // Automatic unsettled refunds must be persisted before the Paystack request,
    // checked before replay settlement, and only count as complete when processed.
    foreach (array(
        "'transaction_reference' => \$returned_reference",
        "'amount_minor' => \$amount_minor",
        "'environment' => \$expected_domain",
        "PaystackRefundStore::find_by_reference(\$refund_reference, \$environment)",
        "PaystackRefundStore::create(array(",
        "\$this->fetch_refund_by_reference(\$refund_reference)",
        "same deterministic merchant reference",
        "return false;",
        "An automatic refund attempt already exists",
        "return \$refund_completed;",
        "\$refund_completed = 'processed' === \$status",
        "array('pending', 'processing', 'needs-attention'), true)",
        "The automatic refund is tracked by GABATA but is not yet complete",
        "wpss_unsettled_' . md5(self::ID . '|' . (string)\$transaction['id'])",
        "WPSS settlement is blocked"
    ) as $required) {
        if (strpos($gateway_source, $required) === false) {
            throw new \RuntimeException('Automatic unsettled-refund persistence or completion guard is missing: ' . $required);
        }
    }
    if (strpos($gateway_source, "gabata_paystack_unsettled_' . md5(\$transaction_id)") !== false) {
        throw new \RuntimeException('Automatic unsettled refunds must not rely on the old seven-day GABATA transient.');
    }

    $gateway_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-gateway.php');
    if (strpos($gateway_source, 'gabata_paystack_ng_banks_') === false
        || strpos($gateway_source, '6 * HOUR_IN_SECONDS') === false
        || strpos($gateway_source, 'perPage=100&page=') === false) {
        throw new \RuntimeException('Paystack bank selector must use cached, paginated bank data.');
    }
    $gateway_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-gateway.php');
    if (strpos($gateway_source, "\$data['refund_reference'] ?? \$data['reference'] ?? ''") === false) {
        throw new \RuntimeException('Paystack webhook must accept its merchant refund identifier from data.reference when refund_reference is null.');
    }
    if (strpos($gateway_source, 'refund/retry_with_customer_details/') === false
        || strpos($gateway_source, "'retrying'") === false
        || strpos($gateway_source, 'refund_account_details') === false) {
        throw new \RuntimeException('Needs-attention recovery endpoint or duplicate-protection logic is missing.');
    }
    foreach (array('validate_paystack_bank_id', 'bank?country=nigeria&use_cursor=false&perPage=100&page=', 'get_error_data', 'http_status', 'local refund record did not confirm the update', 'pageCount', 'complete Nigerian bank list') as $required) {
        if (strpos($gateway_source, $required) === false) {
            throw new \RuntimeException('Missing recovery diagnostics or bank validation safeguard: ' . $required);
        }
    }
    if (strpos($gateway_source, 'Paystack rejected the retry (HTTP') === false) {
        throw new \RuntimeException('The actual Paystack retry rejection must be preserved for administrator diagnostics.');
    }
    // Release metadata and CI package naming must follow the plugin header version.
    $plugin_header = file_get_contents(__DIR__ . '/../gabata-wpss-extension.php');
    $readme = file_get_contents(__DIR__ . '/../readme.txt');
    $workflow = file_get_contents(__DIR__ . '/../.github/workflows/php-checks.yml');
    if (!preg_match('/^\s*\* Version:\s*([0-9]+\.[0-9]+\.[0-9]+)/m', $plugin_header, $version_match)) {
        throw new \RuntimeException('Plugin header version is missing or invalid.');
    }
    $plugin_version = $version_match[1];
    if (strpos($plugin_header, "GABATA_WPSS_EXT_VERSION', '{$plugin_version}'") === false
        || strpos($readme, 'Stable tag: ' . $plugin_version) === false) {
        throw new \RuntimeException('Plugin header, runtime constant, and readme stable tag versions must match.');
    }
    foreach (array('PLUGIN_VERSION=$VERSION', 'gabata-wpss-extension-v${PLUGIN_VERSION}.zip', 'gabata-wpss-extension-v${{ env.PLUGIN_VERSION }}.zip') as $required) {
        if (strpos($workflow, $required) === false) {
            throw new \RuntimeException('CI package naming must be derived from the plugin version: ' . $required);
        }
    }
    if (strpos($workflow, 'gabata-wpss-extension-v0.2.7.zip') !== false) {
        throw new \RuntimeException('CI workflow contains a stale hard-coded plugin package version.');
    }

    $flutterwave_store = new \ReflectionClass(\GABATA\WPSS\Gateways\FlutterwaveRefundStore::class);
    foreach (array('install', 'maybe_install', 'acquire_transaction_lock', 'release_transaction_lock', 'find_by_reference', 'find_by_provider_id', 'find_unbound_attempt', 'find_active', 'processed_total_minor', 'create', 'update', 'bind_wpss_order') as $method) {
        if (!$flutterwave_store->hasMethod($method)) throw new \RuntimeException('Missing Flutterwave refund-store method: ' . $method);
    }
    $flutterwave_store_source = file_get_contents(__DIR__ . '/../includes/class-gabata-flutterwave-refund-store.php');
    foreach (array('gabata_flutterwave_refunds', 'environment_refund', 'flutterwave_refund_id', "status = 'processed'", 'GET_LOCK', 'RELEASE_LOCK') as $required) {
        if (strpos($flutterwave_store_source, $required) === false) throw new \RuntimeException('Flutterwave refund ledger is missing a persistence or idempotency safeguard: ' . $required);
    }
    if (strpos($flutterwave_store_source, "status NOT IN ('processed','failed')") === false) {
        throw new \RuntimeException('Flutterwave refund terminal outcomes must not be reversed by delayed or duplicate events.');
    }

    $flutterwave = new \ReflectionClass(\GABATA\WPSS\Gateways\FlutterwaveGateway::class);
    foreach (array('verify_refund', 'normalize_refund_status', 'get_wpss_recorded_refund_minor') as $method) {
        if (!$flutterwave->hasMethod($method)) throw new \RuntimeException('Missing Flutterwave refund verification method: ' . $method);
    }
    $flutterwave_gateway_source = file_get_contents(__DIR__ . '/../includes/class-gabata-flutterwave-gateway.php');
    foreach (array('completed-bank-transfer', 'completed-momo', 'completed-mpgs', 'completed-preauth', "'completed'", 'Flutterwave refunds must be at least NGN 100', 'SUM(refunded_amount)') as $required) {
        if (strpos($flutterwave_gateway_source, $required) === false) throw new \RuntimeException('Flutterwave refund final-status mapping is incomplete: ' . $required);
    }

    $flutterwave_instance = new \GABATA\WPSS\Gateways\FlutterwaveGateway();
    $GLOBALS['flutterwave_http_queue'] = array();
    $GLOBALS['flutterwave_http_requests'] = array();
    $normalize_refund = $flutterwave->getMethod('normalize_refund_status');
    $normalize_refund->setAccessible(true);
    foreach (array('completed' => 'processing', 'completed-momo' => 'processed', 'completed-bank-transfer' => 'processed', 'failed' => 'failed') as $provider_status => $expected_status) {
        if ($normalize_refund->invoke($flutterwave_instance, $provider_status) !== $expected_status) {
            throw new \RuntimeException('Flutterwave refund status mapping failed for ' . $provider_status);
        }
    }
    $GLOBALS['flutterwave_http_queue'][] = array('status' => 'success', 'data' => array(
        'id' => '9001', 'tx_id' => '456', 'flw_ref' => 'original_flw_ref',
        'amount_refunded' => 100, 'status' => 'completed'
    ));
    $refund_check = $flutterwave_instance->verify_refund('9001', '456', 'original_flw_ref', 10000);
    if (empty($refund_check['success']) || 'processing' !== ($refund_check['status'] ?? '')) {
        throw new \RuntimeException('Flutterwave refund verification must treat generic completed as pending disbursement.');
    }
    $last_http = end($GLOBALS['flutterwave_http_requests']);
    if (false === strpos((string)$last_http[0], '/refunds/9001') || 'GET' !== ($last_http[1]['method'] ?? '')) {
        throw new \RuntimeException('Flutterwave refund verification must fetch the authoritative provider refund record.');
    }
    $GLOBALS['flutterwave_http_queue'][] = array('status' => 'success', 'data' => array(
        'id' => '9002', 'tx_id' => '456', 'flw_ref' => 'different_ref',
        'amount_refunded' => 100, 'status' => 'completed-momo'
    ));
    $mismatch = $flutterwave_instance->verify_refund('9002', '456', 'original_flw_ref', 10000);
    if (!empty($mismatch['success'])) throw new \RuntimeException('Flutterwave refund verification must reject an original-payment reference mismatch.');

    if (!$flutterwave->isInstantiable()) throw new \RuntimeException('Flutterwave gateway is not instantiable.');
    foreach (array('init', 'create_payment', 'process_payment', 'process_refund', 'handle_webhook', 'rest_create_intent', 'rest_confirm_payment', 'handle_webhook_callback') as $method) {
        if (!$flutterwave->hasMethod($method)) throw new \RuntimeException('Missing Flutterwave method: ' . $method);
    }
    $flutterwave_source = file_get_contents(__DIR__ . '/../includes/class-gabata-flutterwave-gateway.php');
    foreach (array('transactions/', '/verify', 'HTTP_VERIF_HASH', 'hash_equals', 'merchant_reference', "'flw_ref' =>", 'settle_from_metadata', 'No Flutterwave refund request was sent', 'rawurlencode($transaction_id)', 'find_unbound_attempt', 'wpss_gateway_refund_received') as $required) {
        if (strpos($flutterwave_source, $required) === false) throw new \RuntimeException('Flutterwave verification or refund safeguard is missing: ' . $required);
    }
    if (strpos($flutterwave_source, '\'flutterwave_ref\' => (string)$verified[\'flw_ref\']') === false
        || substr_count($flutterwave_source, "wpss_pre_process_gateway_refund") !== 1
        || strpos($flutterwave_source, "completed-offline") === false) {
        throw new \RuntimeException('Flutterwave must retain the original payment reference, register the WPSS refund hook once, and require review for offline completion.');
    }
    $bootstrap_source = file_get_contents(__DIR__ . '/../gabata-wpss-extension.php');
    if (strpos($bootstrap_source, 'class-gabata-flutterwave-gateway.php') === false
        || strpos($bootstrap_source, 'FlutterwaveGateway') === false
        || strpos($flutterwave_source, "!empty($this->settings['enabled'])") === false) {
        throw new \\RuntimeException('Flutterwave must be registered for administrator configuration while remaining disabled until explicitly enabled with credentials.');
    }

    echo "PASS: Paystack gateway, refund store, admin widget, reconciliation safeguards, and needs-attention recovery controls.\n";
}
