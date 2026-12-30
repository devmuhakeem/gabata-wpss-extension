<?php
/**
 * Runtime-focused tests for the automatic unsettled-refund path.
 * Uses WordPress/Paystack/WPSS doubles; makes no network requests.
 */
namespace {
    define('ABSPATH', __DIR__ . '/');
    define('ARRAY_A', 'ARRAY_A');
    define('WEEK_IN_SECONDS', 604800);
    $GLOBALS['http_queue'] = array();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['actions'] = array();
    $GLOBALS['transients'] = array();

    function __($text, $domain = null) { return $text; }
    function get_option($key, $default = false) {
        if ('wpss_paystack_settings' === $key) return array('enabled' => 1, 'test_mode' => 1, 'test_secret_key' => 'sk_test_runtime');
        return $default;
    }
    function current_time($type, $gmt = false) { return '2026-12-30 00:00:00'; }
    function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string)$value)); }
    function sanitize_text_field($value) { return trim(strip_tags((string)$value)); }
    function wp_json_encode($value) { return json_encode($value); }
    function is_wp_error($value) { return $value instanceof \WP_Error; }
    function wpss_log($message, $level = 'info') {}
    function set_transient($key, $value, $expiration) { $GLOBALS['transients'][$key] = $value; }
    function do_action($hook, ...$args) { $GLOBALS['actions'][] = array($hook, $args); }
    function wp_safe_remote_request($url, $args) {
        $GLOBALS['http_requests'][] = array($url, $args);
        if (!count($GLOBALS['http_queue'])) return new \WP_Error('no_mock', 'No mocked HTTP response.');
        return array_shift($GLOBALS['http_queue']);
    }
    function wp_remote_retrieve_response_code($response) { return (int)($response['response']['code'] ?? 0); }
    function wp_remote_retrieve_body($response) { return (string)($response['body'] ?? ''); }

    class WP_Error {
        private $message;
        private $data = array();
        public function __construct($code = '', $message = '', $data = null) { $this->message = (string)$message; if (is_array($data)) $this->data[$code] = $data; }
        public function get_error_message() { return $this->message; }
        public function add_data($data, $code = '') { $this->data[$code] = $data; }
        public function get_error_data($code = '') { return $this->data[$code] ?? null; }
    }

    final class RuntimeRefundDb {
        public string $prefix = 'wp_';
        public array $rows = array();
        public function prepare($query, ...$args) {
            if (1 === count($args) && is_array($args[0])) $args = $args[0];
            $i = 0;
            return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
                $v = $args[$i++] ?? '';
                return '%d' === $m[0] ? (string)(int)$v : "'" . addslashes((string)$v) . "'";
            }, $query);
        }
        public function get_var($query) {
            if (false !== strpos($query, 'GET_LOCK')) return '1';
            if (false !== strpos($query, 'RELEASE_LOCK')) return '1';
            return null;
        }
        public function insert($table, $data, $formats = array()) {
            $this->rows[$data['refund_reference']] = $data;
            return 1;
        }
        public function get_row($query, $format = null) {
            if (!preg_match("/refund_reference = '([^']+)'/", $query, $m)) return null;
            $ref = $m[1];
            if (!isset($this->rows[$ref])) return null;
            if (preg_match("/environment = '([^']+)'/", $query, $e) && $this->rows[$ref]['environment'] !== $e[1]) return null;
            return $this->rows[$ref];
        }
        public function query($query) {
            if (!preg_match("/SET status = '([^']+)'/", $query, $s)
                || !preg_match("/WHERE refund_reference = '([^']+)' AND environment = '([^']+)'/", $query, $w)) return 0;
            $ref = $w[1];
            if (!isset($this->rows[$ref]) || $this->rows[$ref]['environment'] !== $w[2]) return 0;
            $old = $this->rows[$ref]['status'];
            if ('processed' !== $s[1] && ('processed' === $old || 'failed' === $old)) return 0;
            $this->rows[$ref]['status'] = $s[1];
            if (preg_match("/paystack_refund_id = IF\\('([^']*)'/", $query, $id) && '' !== $id[1]) $this->rows[$ref]['paystack_refund_id'] = $id[1];
            return 1;
        }
    }
}
namespace WPSellServices\Checkout {
    class CheckoutIntent {}
    class CheckoutIntentService {
        public const PAYMENT_NOT_YOURS = 'payment_not_yours';
        public static int $settle_calls = 0;
        public static int $refund_callback_calls = 0;
        public static bool $last_refund_callback_result = false;
        public function settle_from_metadata(string $gateway_id, string $transaction_id, float $amount, string $currency, array $metadata, int $buyer_id): array {
            self::$settle_calls++;
            return array('success' => false, 'error' => 'No matching checkout intent.');
        }
        public function refund_unsettled(string $gateway_id, string $transaction_id, callable $callback): void {
            self::$refund_callback_calls++;
            self::$last_refund_callback_result = (bool)$callback();
        }
    }
}
namespace WPSellServices\Integrations\Gateways {
    abstract class AbstractPaymentGateway {}
}
namespace GABATA\WPSS\Gateways {
    require_once __DIR__ . '/../includes/class-gabata-paystack-refund-store.php';
    require_once __DIR__ . '/../includes/class-gabata-paystack-gateway.php';
}
namespace {
    use GABATA\WPSS\Gateways\PaystackGateway;
    use GABATA\WPSS\Gateways\PaystackRefundStore;
    use WPSellServices\Checkout\CheckoutIntentService;

    function runtime_assert($condition, $message) {
        if (!$condition) throw new \RuntimeException($message);
    }
    function paystack_response(array $data, int $code = 200): array {
        return array('response' => array('code' => $code), 'body' => json_encode(array('status' => true, 'data' => $data)));
    }
    function verified_payment(): array {
        return array(
            'success' => true, 'transaction_id' => '70000001',
            'transaction_reference' => 'gabata_aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'amount_minor' => 12500, 'amount' => 125.0, 'currency' => 'NGN',
            'environment' => 'test', 'metadata' => array('customer_id' => 42),
        );
    }
    function automatic_refund_reference(): string {
        return 'gabata_unsettled_' . substr(hash('sha256', 'paystack|70000001'), 0, 32);
    }

    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $gateway = new PaystackGateway();
    $method = new \ReflectionMethod($gateway, 'settle_or_refund');
    $method->setAccessible(true);

    // Case 1: pending refund is persisted; duplicate notification cannot settle or POST again.
    $GLOBALS['http_queue'] = array(
        paystack_response(array('id' => 70000001, 'reference' => verified_payment()['transaction_reference'], 'status' => 'success', 'currency' => 'NGN', 'amount' => 12500)),
        paystack_response(array('id' => 90001, 'reference' => automatic_refund_reference(), 'transaction_reference' => verified_payment()['transaction_reference'], 'amount' => 12500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'pending')),
    );
    $first = $method->invoke($gateway, verified_payment());
    runtime_assert(!empty($first['success']) && 'pending' === $first['refund_status'], 'Pending automatic refund must be tracked but not treated as completed. Actual result: ' . var_export($first, true) . ' Stored rows: ' . var_export($GLOBALS['wpdb']->rows, true) . ' HTTP requests: ' . count($GLOBALS['http_requests']));
    runtime_assert('pending' === $GLOBALS['wpdb']->rows[automatic_refund_reference()]['status'], 'Pending refund status was not persisted.');
    runtime_assert(2 === count($GLOBALS['http_requests']), 'Expected one transaction lookup and one refund POST.');
    $settle_calls = CheckoutIntentService::$settle_calls;
    $second = $method->invoke($gateway, verified_payment());
    runtime_assert(!empty($second['success']) && 'pending' === $second['refund_status'], 'Duplicate payment notification should report the existing pending attempt.');
    runtime_assert($settle_calls === CheckoutIntentService::$settle_calls, 'Duplicate payment notification must not retry WPSS settlement.');
    runtime_assert(2 === count($GLOBALS['http_requests']), 'Duplicate payment notification must not submit another Paystack request.');

    // Case 2: POST times out after acceptance; exact-reference lookup recovers it without another POST.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array('id' => 70000001, 'reference' => verified_payment()['transaction_reference'], 'status' => 'success', 'currency' => 'NGN', 'amount' => 12500)),
        new \WP_Error('timeout', 'Simulated timeout after Paystack accepted the refund.'),
        paystack_response(array(array('id' => 90002, 'reference' => automatic_refund_reference(), 'transaction_reference' => verified_payment()['transaction_reference'], 'amount' => 12500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'processing'))),
    );
    $recovered = $method->invoke($gateway, verified_payment());
    runtime_assert(!empty($recovered['success']) && 'processing' === $recovered['refund_status'], 'Uncertain POST should recover the existing processing refund.');
    runtime_assert(3 === count($GLOBALS['http_requests']), 'Timeout recovery should perform exactly one POST and one exact-reference GET.');
    runtime_assert(false !== strpos($GLOBALS['http_requests'][2][0], 'refund?reference=' . automatic_refund_reference()), 'Recovery lookup must use the deterministic merchant refund reference.');
    runtime_assert('processing' === $GLOBALS['wpdb']->rows[automatic_refund_reference()]['status'], 'Recovered processing status was not persisted.');

    // Case 3: POST and lookup both fail; durable initiating record blocks a replay.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array('id' => 70000001, 'reference' => verified_payment()['transaction_reference'], 'status' => 'success', 'currency' => 'NGN', 'amount' => 12500)),
        new \WP_Error('timeout', 'Simulated POST timeout.'),
        new \WP_Error('lookup_timeout', 'Simulated lookup timeout.'),
    );
    $unknown = $method->invoke($gateway, verified_payment());
    runtime_assert(empty($unknown['success']), 'Unknown refund outcome must not be reported as successful.');
    runtime_assert('initiating' === $GLOBALS['wpdb']->rows[automatic_refund_reference()]['status'], 'Unknown outcome must retain its durable initiating record.');
    $request_count = count($GLOBALS['http_requests']);
    $settle_calls = CheckoutIntentService::$settle_calls;
    $replay = $method->invoke($gateway, verified_payment());
    runtime_assert(!empty($replay['success']) && 'initiating' === $replay['refund_status'], 'Replay must report the existing initiating attempt without treating it as completed.');
    runtime_assert($request_count === count($GLOBALS['http_requests']), 'Replay must not send another Paystack request.');
    runtime_assert($settle_calls === CheckoutIntentService::$settle_calls, 'Replay must not retry settlement while initiating attempt exists.');

    echo "PASS: automatic refund persistence, duplicate notification guard, uncertain POST recovery, and unresolved replay protection.\n";
}
