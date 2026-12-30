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
        if ('wpss_paystack_settings' === $key) return array('enabled' => 1, 'test_mode' => 1, 'test_secret_key' => 'sk_test_runtime', 'test_webhook_signing_secret' => 'whsec_runtime_secret');
        return $default;
    }
    function current_time($type, $gmt = false) { return '2026-12-30 00:00:00'; }
    function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string)$value)); }
    function sanitize_text_field($value) { return trim(strip_tags((string)$value)); }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_generate_uuid4() { return '11111111-1111-4111-8111-111111111111'; }
    function is_wp_error($value) { return $value instanceof \WP_Error; }
    function wpss_log($message, $level = 'info') {}
    function set_transient($key, $value, $expiration) { $GLOBALS['transients'][$key] = $value; }
    function do_action($hook, ...$args) {
        $held_during_action = \WPSellServices\Services\OrderService::$held;
        $nested_lock_checks = array();
        if ('wpss_gateway_refund_received' === $hook) {
            foreach (array_keys($held_during_action) as $order_id) {
                $nested_lock_checks[$order_id] = \WPSellServices\Services\OrderService::acquire_refund_lock((int)$order_id);
                if ($nested_lock_checks[$order_id]) {
                    \WPSellServices\Services\OrderService::release_refund_lock((int)$order_id);
                }
            }
        }
        $GLOBALS['actions'][] = array($hook, $args, array(
            'held_during_action' => $held_during_action,
            'nested_lock_checks' => $nested_lock_checks,
        ));
    }
    function wp_safe_remote_request($url, $args) {
        $GLOBALS['http_requests'][] = array($url, $args);
        if (!count($GLOBALS['http_queue'])) return new \WP_Error('no_mock', 'No mocked HTTP response.');
        $response = array_shift($GLOBALS['http_queue']);
        if (!empty($GLOBALS['simulate_processed_webhook_during_refund'])
            && false !== strpos($url, '/refund')
            && is_object($GLOBALS['wpdb'] ?? null)) {
            $GLOBALS['simulate_processed_webhook_during_refund'] = false;
            foreach ($GLOBALS['wpdb']->rows as &$refund_row) {
                if ('initiating' === ($refund_row['status'] ?? '')) {
                    $refund_row['status'] = 'processed';
                    $refund_row['paystack_refund_id'] = '90041';
                    break;
                }
            }
            unset($refund_row);
        }
        return $response;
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
        public array $wpss_order_rows = array();
        public string $last_error = '';
        public bool $wpss_table_missing = false;
        public bool $wpss_lookup_error = false;
        public bool $fail_status_update = false;
        public bool $fail_processed_total_query = false;
        public bool $fail_wpss_refund_sum_query = false;
        public bool $fail_refund_lookup_queries = false;
        public function prepare($query, ...$args) {
            if (1 === count($args) && is_array($args[0])) $args = $args[0];
            $i = 0;
            return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
                $v = $args[$i++] ?? '';
                return '%d' === $m[0] ? (string)(int)$v : "'" . addslashes((string)$v) . "'";
            }, $query);
        }
        public function get_var($query) {
            if (false !== strpos($query, 'GET_LOCK')) return !empty($GLOBALS['simulate_lock_unavailable']) ? '0' : '1';
            if (false !== strpos($query, 'RELEASE_LOCK')) return '1';
            if (false !== strpos($query, 'SHOW TABLES LIKE')) return $this->wpss_table_missing ? null : 'wp_wpss_orders';
            if (false !== strpos($query, 'SUM(refunded_amount)')) {
                if ($this->fail_wpss_refund_sum_query) {
                    $this->last_error = 'Simulated WPSS refund ledger query failure';
                    return null;
                }
                return (string)($GLOBALS['wpss_recorded_refund_minor'] ?? 0) / 100;
            }
            if (false !== strpos($query, 'SUM(amount_minor)')) {
                if ($this->fail_processed_total_query) {
                    $this->last_error = 'Simulated GABATA refund ledger query failure';
                    return null;
                }
                preg_match("/transaction_id = '([^']+)'/", $query, $tx);
                preg_match("/environment = '([^']+)'/", $query, $env);
                return array_sum(array_map(
                    static fn($row) => ('processed' === $row['status']
                        && ($row['transaction_id'] ?? '') === ($tx[1] ?? '')
                        && ($row['environment'] ?? '') === ($env[1] ?? '')) ? (int)$row['amount_minor'] : 0,
                    $this->rows
                ));
            }
            return null;
        }
        public function insert($table, $data, $formats = array()) {
            $this->rows[$data['refund_reference']] = $data;
            return 1;
        }
        private function matching_rows($query) {
            $matches = array();
            preg_match("/refund_reference = '([^']+)'/", $query, $ref);
            preg_match("/paystack_refund_id = '([^']+)'/", $query, $paystack_id);
            preg_match("/environment = '([^']+)'/", $query, $environment);
            preg_match("/transaction_reference = '([^']+)'/", $query, $transaction_reference);
            preg_match("/transaction_id = '([^']+)'/", $query, $transaction_id);
            preg_match('/amount_minor = ([0-9]+)/', $query, $amount);
            $allows_empty_id = false !== strpos($query, "OR paystack_refund_id = ''");
            if (empty($ref[1]) && empty($paystack_id[1]) && empty($transaction_reference[1]) && empty($transaction_id[1])) return array();
            foreach ($this->rows as $row) {
                if (!empty($ref[1]) && $row['refund_reference'] !== $ref[1]) continue;
                if (!empty($paystack_id[1])) {
                    $stored_id = (string)($row['paystack_refund_id'] ?? '');
                    if ($stored_id !== $paystack_id[1] && !($allows_empty_id && '' === $stored_id)) continue;
                }
                if (!empty($environment[1]) && $row['environment'] !== $environment[1]) continue;
                if (!empty($transaction_reference[1]) && $row['transaction_reference'] !== $transaction_reference[1]) continue;
                if (!empty($transaction_id[1]) && $row['transaction_id'] !== $transaction_id[1]) continue;
                if (!empty($amount[1]) && (int)$row['amount_minor'] !== (int)$amount[1]) continue;
                if (false !== strpos($query, 'status IN (')) {
                    preg_match('/status IN \\(([^)]+)\\)/', $query, $status_list);
                    if (!empty($status_list[1]) && false === strpos($status_list[1], "'" . $row['status'] . "'")) continue;
                }
                $matches[] = $row;
            }
            return $matches;
        }
        public function get_row($query, $format = null) {
            if ($this->fail_refund_lookup_queries) {
                $this->last_error = 'Simulated refund attempt lookup failure';
                return null;
            }
            $matches = $this->matching_rows($query);
            return $matches[0] ?? null;
        }
        public function get_results($query, $format = null) {
            if (false !== strpos($query, 'FROM wp_wpss_orders')) {
                if ($this->wpss_lookup_error) {
                    $this->last_error = 'Simulated WPSS order lookup failure';
                    return null;
                }
                preg_match_all("/'([^']+)'/", $query, $ids);
                $matches = array();
                foreach ($this->wpss_order_rows as $row) {
                    if (in_array((string)$row['transaction_id'], $ids[1] ?? array(), true)) {
                        $matches[] = array('id' => (int)$row['id']);
                    }
                }
                usort($matches, static fn($a, $b) => $a['id'] <=> $b['id']);
                return $matches;
            }
            return array_slice($this->matching_rows($query), 0, 2);
        }
        public function query($query) {
            if (preg_match('/SET wpss_order_id = ([0-9]+)/', $query, $order)
                && preg_match("/WHERE refund_reference = '([^']+)' AND environment = '([^']+)'/", $query, $bind)) {
                $ref = $bind[1];
                if (!isset($this->rows[$ref]) || $this->rows[$ref]['environment'] !== $bind[2]) return 0;
                if (preg_match("/transaction_id = '([^']+)'/", $query, $tx) && $this->rows[$ref]['transaction_id'] !== $tx[1]) return 0;
                $existing = (int)($this->rows[$ref]['wpss_order_id'] ?? 0);
                $requested = (int)$order[1];
                if (0 !== $existing && $existing !== $requested) return 0;
                $this->rows[$ref]['wpss_order_id'] = $requested;
                return 1;
            }
            if (!preg_match("/SET status = '([^']+)'/", $query, $s)
                || !preg_match("/WHERE refund_reference = '([^']+)' AND environment = '([^']+)'/", $query, $w)) return 0;
            if ($this->fail_status_update) return 0;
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
namespace WPSellServices\Services {
    class OrderService {
        public static array $held = array();
        public static array $acquire_calls = array();
        public static array $release_calls = array();
        public static int $fail_order_id = 0;
        public static function acquire_refund_lock(int $order_id): bool {
            self::$acquire_calls[] = $order_id;
            if (self::$fail_order_id === $order_id) return false;
            self::$held[$order_id] = (self::$held[$order_id] ?? 0) + 1;
            return true;
        }
        public static function release_refund_lock(int $order_id): void {
            self::$release_calls[] = $order_id;
            if (!isset(self::$held[$order_id])) return;
            self::$held[$order_id]--;
            if (self::$held[$order_id] <= 0) unset(self::$held[$order_id]);
        }
        public static function reset(): void {
            self::$held = array();
            self::$acquire_calls = array();
            self::$release_calls = array();
            self::$fail_order_id = 0;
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
    // Current Paystack signing-secret header and legacy API-secret header verification.
    $signature_method = new ReflectionMethod($gateway, 'verify_webhook_signature');
    $signature_method->setAccessible(true);
    $signature_body = '{"event":"ping","data":{}}';
    $signature_time = time();
    $signature_secret = 'whsec_runtime_secret';
    $signature_hex = hash_hmac('sha512', (string)$signature_time . '.' . $signature_body, $signature_secret);
    $current_signature = 't=' . $signature_time . ',v1=whk_runtimekey:' . $signature_hex;
    runtime_assert($signature_method->invoke($gateway, $signature_body, $current_signature, '') === true, 'Current timestamped Paystack-Signature must verify with the configured webhook signing secret.');
    runtime_assert($signature_method->invoke($gateway, $signature_body . ' ', $current_signature, '') === false, 'Current signature must reject a modified raw request body.');
    $stale_time = $signature_time - 301;
    $stale_signature = 't=' . $stale_time . ',v1=whk_runtimekey:' . hash_hmac('sha512', (string)$stale_time . '.' . $signature_body, $signature_secret);
    runtime_assert($signature_method->invoke($gateway, $signature_body, $stale_signature, '') === false, 'Current signature must reject timestamps outside the 300-second tolerance.');
    $legacy_signature = hash_hmac('sha512', $signature_body, 'sk_test_runtime');
    runtime_assert($signature_method->invoke($gateway, $signature_body, '', $legacy_signature) === true, 'Legacy X-Paystack-Signature must remain compatible with the selected API secret key.');
    runtime_assert($signature_method->invoke($gateway, $signature_body, 't=invalid,v1=bad', $legacy_signature) === false, 'An invalid current signature must not downgrade to a valid legacy signature.');
    $method = new \ReflectionMethod($gateway, 'settle_or_refund');
    $method->setAccessible(true);

    // Case 1: pending refund is persisted; duplicate notification cannot settle or POST again.
    $GLOBALS['http_queue'] = array(
        paystack_response(array('id' => 70000001, 'reference' => verified_payment()['transaction_reference'], 'status' => 'success', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 12500)),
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
        paystack_response(array('id' => 70000001, 'reference' => verified_payment()['transaction_reference'], 'status' => 'success', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 12500)),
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
        paystack_response(array('id' => 70000001, 'reference' => verified_payment()['transaction_reference'], 'status' => 'success', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 12500)),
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

    // Case 4: processing events update local state but never reconcile into WPSS.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array();
    $GLOBALS['actions'] = array();
    $GLOBALS['transients'] = array();
    $pending_reference = 'gabata_unsettled_' . substr(hash('sha256', 'paystack|70000002'), 0, 32);
    $pending_transaction_reference = 'gabata_bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    runtime_assert(PaystackRefundStore::create(array(
        'transaction_id' => '70000002',
        'transaction_reference' => $pending_transaction_reference,
        'refund_reference' => $pending_reference,
        'amount_minor' => 5000,
        'environment' => 'test',
    )), 'Could not seed pending automatic refund for webhook test.');
    PaystackRefundStore::update($pending_reference, 'test', 'pending', '90003');
    $pending_event = $gateway->handle_webhook(array(
        'event' => 'refund.processing',
        'data' => array(
            'id' => 90003,
            'reference' => $pending_reference,
            'transaction_reference' => $pending_transaction_reference,
            'amount' => 5000,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processing',
        ),
    ));
    runtime_assert(!empty($pending_event['success']), 'Processing refund webhook should be accepted.');
    runtime_assert('processing' === $GLOBALS['wpdb']->rows[$pending_reference]['status'], 'Processing webhook status was not persisted.');
    runtime_assert(0 === count($GLOBALS['actions']), 'Processing webhook must not reconcile a refund into WPSS.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'Processing webhook must not verify or settle the original transaction.');

    // Case 5: only a verified processed event reconciles the automatic refund into WPSS.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['actions'] = array();
    $GLOBALS['transients'] = array();
    $processed_reference = 'gabata_unsettled_' . substr(hash('sha256', 'paystack|70000003'), 0, 32);
    $processed_transaction_reference = 'gabata_cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    runtime_assert(PaystackRefundStore::create(array(
        'transaction_id' => '70000003',
        'transaction_reference' => $processed_transaction_reference,
        'refund_reference' => $processed_reference,
        'amount_minor' => 5000,
        'environment' => 'test',
    )), 'Could not seed processed automatic refund for webhook test.');
    PaystackRefundStore::update($processed_reference, 'test', 'pending', '90004');
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000003,
            'reference' => $processed_transaction_reference,
            'status' => 'reversed',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 5000,
        )),
    );
    $processed_event = $gateway->handle_webhook(array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90004,
            'reference' => $processed_reference,
            'transaction_reference' => $processed_transaction_reference,
            'amount' => 5000,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processed',
        ),
    ));
    runtime_assert(!empty($processed_event['success']), 'Verified processed refund webhook should reconcile successfully.');
    runtime_assert('processed' === $GLOBALS['wpdb']->rows[$processed_reference]['status'], 'Processed webhook did not persist the terminal refund status.');
    runtime_assert(1 === count($GLOBALS['actions']), 'Processed automatic refund should emit exactly one WPSS reconciliation action.');
    runtime_assert('wpss_gateway_refund_received' === $GLOBALS['actions'][0][0], 'Processed refund emitted the wrong WPSS action.');
    runtime_assert('70000003' === $GLOBALS['actions'][0][1][1], 'WPSS reconciliation action used the wrong Paystack transaction ID.');
    runtime_assert($processed_reference === $GLOBALS['actions'][0][1][3]['refund_id'], 'WPSS reconciliation action used the wrong refund identifier.');
    runtime_assert(isset($GLOBALS['transients']['wpss_unsettled_' . md5('paystack|70000003')]), 'Processed automatic refund did not set the WPSS unsettled-refund guard.');
    runtime_assert(1 === count($GLOBALS['http_requests']), 'Processed refund must verify the original transaction exactly once.');

    // Case 6: a mismatched transaction ID returned by Paystack must never receive a refund POST.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 79999999,
            'reference' => verified_payment()['transaction_reference'],
            'status' => 'success',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 12500,
        )),
        paystack_response(array()),
    );
    $mismatch = $method->invoke($gateway, verified_payment());
    runtime_assert(empty($mismatch['success']), 'Mismatched original transaction ID must fail closed.');
    runtime_assert(2 === count($GLOBALS['http_requests']), 'Mismatched transaction should perform verification and safe reference lookup only.');
    runtime_assert('GET' === $GLOBALS['http_requests'][0][1]['method'], 'Original transaction verification must use GET.');
    runtime_assert('GET' === $GLOBALS['http_requests'][1][1]['method'], 'Uncertain refund lookup must use GET.');
    foreach ($GLOBALS['http_requests'] as $request) {
        runtime_assert('POST' !== strtoupper((string)($request[1]['method'] ?? '')), 'No Paystack refund POST may be sent for a mismatched transaction ID.');
    }
    runtime_assert('initiating' === $GLOBALS['wpdb']->rows[automatic_refund_reference()]['status'], 'Mismatched transaction must leave the attempt held for review.');

    // Case 7: conflicting merchant reference and Paystack refund ID must not match.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $conflict_reference = 'gabata_unsettled_' . substr(hash('sha256', 'paystack|70000004'), 0, 32);
    $conflict_transaction_reference = 'gabata_dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    runtime_assert(PaystackRefundStore::create(array(
        'transaction_id' => '70000004',
        'transaction_reference' => $conflict_transaction_reference,
        'refund_reference' => $conflict_reference,
        'amount_minor' => 5000,
        'environment' => 'test',
    )), 'Could not seed conflicting-identifier test refund.');
    PaystackRefundStore::update($conflict_reference, 'test', 'pending', '90010');
    $conflict = PaystackRefundStore::update_for_event(
        $conflict_transaction_reference, 5000, 'test', 'processed', $conflict_reference, '90011'
    );
    runtime_assert(null === $conflict, 'Conflicting merchant reference and Paystack refund ID must be rejected.');
    runtime_assert('pending' === $GLOBALS['wpdb']->rows[$conflict_reference]['status'], 'Conflicting identifiers must not change refund status.');
    runtime_assert('90010' === $GLOBALS['wpdb']->rows[$conflict_reference]['paystack_refund_id'], 'Conflicting identifiers must not overwrite the stored Paystack refund ID.');

    // A wrong explicit merchant reference must not fall back to a matching Paystack ID.
    $wrong_reference = PaystackRefundStore::update_for_event(
        $conflict_transaction_reference, 5000, 'test', 'processed', 'gabata_wrong_reference', '90010'
    );
    runtime_assert(null === $wrong_reference, 'Wrong explicit merchant reference must block Paystack-ID fallback.');
    runtime_assert('pending' === $GLOBALS['wpdb']->rows[$conflict_reference]['status'], 'Wrong reference must leave the stored refund unchanged.');

    // A matching merchant reference may bind an ID once when the record has no ID.
    $unbound_reference = 'gabata_unsettled_' . substr(hash('sha256', 'paystack|70000005'), 0, 32);
    $unbound_transaction_reference = 'gabata_eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
    runtime_assert(PaystackRefundStore::create(array(
        'transaction_id' => '70000005',
        'transaction_reference' => $unbound_transaction_reference,
        'refund_reference' => $unbound_reference,
        'amount_minor' => 5000,
        'environment' => 'test',
    )), 'Could not seed unbound-ID test refund.');
    $bound = PaystackRefundStore::update_for_event(
        $unbound_transaction_reference, 5000, 'test', 'processed', $unbound_reference, '90012'
    );
    runtime_assert(is_array($bound) && 'processed' === $bound['status'], 'Matching merchant reference should permit first-time Paystack ID binding.');
    runtime_assert('90012' === $GLOBALS['wpdb']->rows[$unbound_reference]['paystack_refund_id'], 'First-time Paystack refund ID was not stored.');

    // Case 8: the full webhook handler must reject a refund ID that conflicts with its merchant reference.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['actions'] = array();
    $GLOBALS['transients'] = array();
    $handler_reference = 'gabata_unsettled_' . substr(hash('sha256', 'paystack|70000006'), 0, 32);
    $handler_transaction_reference = 'gabata_ffffffff-ffff-4fff-8fff-ffffffffffff';
    runtime_assert(PaystackRefundStore::create(array(
        'transaction_id' => '70000006',
        'transaction_reference' => $handler_transaction_reference,
        'refund_reference' => $handler_reference,
        'amount_minor' => 5000,
        'environment' => 'test',
    )), 'Could not seed handler-level conflicting-identifier test.');
    PaystackRefundStore::update($handler_reference, 'test', 'pending', '90013');
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000006,
            'reference' => $handler_transaction_reference,
            'status' => 'reversed',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 5000,
        )),
    );
    $handler_conflict = $gateway->handle_webhook(array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90014,
            'reference' => $handler_reference,
            'transaction_reference' => $handler_transaction_reference,
            'amount' => 5000,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processed',
        ),
    ));
    runtime_assert(!empty($handler_conflict['success']) && !empty($handler_conflict['unmatched']), 'Conflicting refund webhook should be acknowledged as unmatched without reconciliation.');
    runtime_assert(0 === count($GLOBALS['actions']), 'Conflicting refund webhook must not emit WPSS reconciliation.');
    runtime_assert('pending' === $GLOBALS['wpdb']->rows[$handler_reference]['status'], 'Conflicting refund webhook must not change the stored refund status.');
    runtime_assert('90013' === $GLOBALS['wpdb']->rows[$handler_reference]['paystack_refund_id'], 'Conflicting refund webhook must not overwrite the stored Paystack refund ID.');
    runtime_assert(1 === count($GLOBALS['http_requests']), 'Handler must verify the original transaction before rejecting the conflicting refund identifiers.');

    // Case 9: a refund initiated from one WPSS order keeps that order identity through the processed webhook.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000007,
            'reference' => 'gabata_77777777-7777-4777-8777-777777777777',
            'status' => 'success',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 70000007,
            'reference' => 'gabata_77777777-7777-4777-8777-777777777777',
            'status' => 'success',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 90015,
            'reference' => 'gabata_refund_' . substr(hash('sha256', wp_generate_uuid4() . '|70000007'), 0, 32),
            'transaction_reference' => 'gabata_77777777-7777-4777-8777-777777777777',
            'transaction' => array('id' => 70000007, 'reference' => 'gabata_77777777-7777-4777-8777-777777777777'),
            'amount' => 5000,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'pending',
        )),
    );
    $target_order = (object)array('id' => 246, 'payment_method' => 'paystack', 'transaction_id' => '70000007');
    $gateway->capture_refund_order_context(null, $target_order, 50.0, true);
    $target_result = $gateway->process_refund('70000007', 50.0, 'Targeted partial refund');
    runtime_assert(empty($target_result['success']) && 'pending' === $target_result['status'], 'Pending Paystack refund should remain uncompleted in WPSS.');
    $target_reference = (string)$target_result['refund_id'];
    runtime_assert(246 === (int)$GLOBALS['wpdb']->rows[$target_reference]['wpss_order_id'], 'Refund attempt did not retain the originating WPSS order ID.');

    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000007,
            'reference' => 'gabata_77777777-7777-4777-8777-777777777777',
            'status' => 'reversed',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 10000,
        )),
    );
    $target_event = $gateway->handle_webhook(array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90015,
            'reference' => $target_reference,
            'transaction_reference' => 'gabata_77777777-7777-4777-8777-777777777777',
            'amount' => 5000,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processed',
        ),
    ));
    runtime_assert(!empty($target_event['success']), 'Processed targeted refund webhook should reconcile.');
    $last_action = end($GLOBALS['actions']);
    runtime_assert(246 === (int)($last_action[1][3]['order_id'] ?? 0), 'Processed webhook did not pass the originating WPSS order ID to WPSS.');
    runtime_assert(array(246 => 1) === $last_action[2]['held_during_action'], 'GABATA must hold the explicit WPSS order lock during the WPSS action.');
    runtime_assert(!empty($last_action[2]['nested_lock_checks'][246]), 'WPSS must re-acquire its order lock re-entrantly.');
    runtime_assert(empty(\WPSellServices\Services\OrderService::$held), 'The outer GABATA order lock must be released afterward.');


    // Case 10: distinct partial refunds accumulate exactly; a repeated first event adds no rail total.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpss_recorded_refund_minor'] = 5000;
    $GLOBALS['http_requests'] = array();
    $multi_transaction = '70000008';
    $multi_reference = 'gabata_88888888-8888-4888-8888-888888888888';
    $first_partial_ref = 'gabata_refund_first_partial_000000000000000000000000000000';
    $second_partial_ref = 'gabata_refund_second_partial_0000000000000000000000000000';
    PaystackRefundStore::create(array(
        'transaction_id' => $multi_transaction, 'transaction_reference' => $multi_reference,
        'refund_reference' => $first_partial_ref, 'amount_minor' => 2000, 'environment' => 'test', 'wpss_order_id' => 247,
    ));
    PaystackRefundStore::update($first_partial_ref, 'test', 'processed', '90021');
    PaystackRefundStore::create(array(
        'transaction_id' => $multi_transaction, 'transaction_reference' => $multi_reference,
        'refund_reference' => $second_partial_ref, 'amount_minor' => 3000, 'environment' => 'test', 'wpss_order_id' => 247,
    ));
    PaystackRefundStore::update($second_partial_ref, 'test', 'processed', '90022');
    runtime_assert(5000 === PaystackRefundStore::processed_total_minor($multi_transaction, 'test'), 'Two distinct partial refunds must add to the exact processed total.');
    $GLOBALS['actions'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000008, 'reference' => $multi_reference, 'status' => 'reversed',
            'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 70000008, 'reference' => $multi_reference, 'status' => 'reversed',
            'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
    );
    $repeated_event_payload = array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90021, 'reference' => $first_partial_ref, 'transaction_reference' => $multi_reference,
            'amount' => 2000, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'processed',
        ),
    );
    $first_processed_delivery = $gateway->handle_webhook($repeated_event_payload);
    runtime_assert(!empty($first_processed_delivery['success']), 'First processed webhook delivery should reconcile successfully.');
    $duplicate_first = $gateway->handle_webhook($repeated_event_payload);
    runtime_assert(!empty($duplicate_first['success']), 'Repeated processed webhook delivery should be acknowledged safely.');
    runtime_assert(5000 === PaystackRefundStore::processed_total_minor($multi_transaction, 'test'), 'Repeated delivery must not increase the processed refund total.');
    runtime_assert(2 === count($GLOBALS['actions']), 'GABATA should safely re-dispatch the repeated event; WPSS owns refund-ID deduplication.');
    $first_delivery_action = $GLOBALS['actions'][0];
    $duplicate_action = $GLOBALS['actions'][1];
    runtime_assert($first_partial_ref === (string)($first_delivery_action[1][3]['refund_id'] ?? ''), 'First delivery must pass the stable WPSS idempotency refund ID.');
    runtime_assert($first_partial_ref === (string)($duplicate_action[1][3]['refund_id'] ?? ''), 'Repeated delivery must pass the same WPSS idempotency refund ID.');
    runtime_assert(array(247 => 1) === $first_delivery_action[2]['held_during_action'], 'First delivery must hold the WPSS order lock during reconciliation.');
    runtime_assert(array(247 => 1) === $duplicate_action[2]['held_during_action'], 'Repeated delivery must hold the same WPSS order lock during reconciliation.');

    // A third partial refund is allowed only when the WPSS ledger and Paystack processed total agree.
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000008, 'reference' => $multi_reference, 'status' => 'reversed',
            'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 70000008, 'reference' => $multi_reference, 'status' => 'reversed',
            'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 90023,
            'reference' => 'gabata_refund_' . substr(hash('sha256', wp_generate_uuid4() . '|70000008'), 0, 32),
            'transaction_reference' => $multi_reference,
            'transaction' => array('id' => 70000008, 'reference' => $multi_reference),
            'amount' => 1000, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'pending',
        )),
    );
    $third_partial = $gateway->process_refund($multi_transaction, 10.0, 'Third partial refund');
    runtime_assert(empty($third_partial['success']) && 'pending' === $third_partial['status'], 'A further partial refund should be accepted when both ledgers agree.');
    runtime_assert(3 === count($GLOBALS['http_requests']), 'Third partial refund should perform both transaction identity verifications and one create request.');

    // Case 11: after a partial refund, the remaining balance can be fully refunded without exceeding the charge.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpss_recorded_refund_minor'] = 5000;
    $full_transaction = '70000009';
    $full_reference = 'gabata_99999999-9999-4999-8999-999999999999';
    PaystackRefundStore::create(array(
        'transaction_id' => $full_transaction, 'transaction_reference' => $full_reference,
        'refund_reference' => 'gabata_refund_prior_000000000000000000000000000000',
        'amount_minor' => 2000, 'environment' => 'test', 'wpss_order_id' => 248,
    ));
    PaystackRefundStore::update('gabata_refund_prior_000000000000000000000000000000', 'test', 'processed', '90031');
    PaystackRefundStore::create(array(
        'transaction_id' => $full_transaction, 'transaction_reference' => $full_reference,
        'refund_reference' => 'gabata_refund_prior_111111111111111111111111111111',
        'amount_minor' => 3000, 'environment' => 'test', 'wpss_order_id' => 248,
    ));
    PaystackRefundStore::update('gabata_refund_prior_111111111111111111111111111111', 'test', 'processed', '90032');
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000009, 'reference' => $full_reference, 'status' => 'reversed',
            'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 70000009, 'reference' => $full_reference, 'status' => 'reversed',
            'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 90033,
            'reference' => 'gabata_refund_' . substr(hash('sha256', wp_generate_uuid4() . '|70000009'), 0, 32),
            'transaction_reference' => $full_reference,
            'transaction' => array('id' => 70000009, 'reference' => $full_reference),
            'amount' => 5000, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'pending',
        )),
    );
    $remaining_full_refund = $gateway->process_refund($full_transaction, 50.0, 'Refund remaining balance');
    runtime_assert(empty($remaining_full_refund['success']) && 'pending' === $remaining_full_refund['status'], 'Full refund of the remaining balance should be accepted but await Paystack processed status.');
    runtime_assert(5000 === (int)$GLOBALS['wpdb']->rows[$remaining_full_refund['refund_id']]['amount_minor'], 'Remaining full refund must equal exactly the outstanding 5000 minor units.');
    runtime_assert(10000 === PaystackRefundStore::processed_total_minor($full_transaction, 'test') + (int)$GLOBALS['wpdb']->rows[$remaining_full_refund['refund_id']]['amount_minor'], 'Cumulative refunds must not exceed the original transaction amount.');

    // Case 12: a processed webhook wins a race against a stale pending API response.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpss_recorded_refund_minor'] = 0;
    $GLOBALS['http_requests'] = array();
    $GLOBALS['simulate_processed_webhook_during_refund'] = true;
    $GLOBALS['http_queue'] = array(
        // process_refund() verifies the transaction, then request_refund() verifies
        // it again immediately before creating the refund.
        paystack_response(array(
            'id' => 70000010, 'reference' => 'gabata_aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'status' => 'success', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 70000010, 'reference' => 'gabata_aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'status' => 'success', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 10000,
        )),
        paystack_response(array(
            'id' => 90041,
            'reference' => 'gabata_refund_' . substr(hash('sha256', wp_generate_uuid4() . '|70000010'), 0, 32),
            'transaction_reference' => 'gabata_aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'transaction' => array('id' => 70000010, 'reference' => 'gabata_aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'),
            'amount' => 4000, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'pending',
        )),
    );
    $raced_refund = $gateway->process_refund('70000010', 40.0, 'Concurrent webhook race');
    runtime_assert(!empty($raced_refund['success']) && 'processed' === $raced_refund['status'], 'A concurrently persisted processed webhook must override the stale pending API response. Result: ' . var_export($raced_refund, true) . ' Rows: ' . var_export($GLOBALS['wpdb']->rows, true) . ' HTTP: ' . count($GLOBALS['http_requests']));
    runtime_assert('processed' === $GLOBALS['wpdb']->rows[$raced_refund['refund_id']]['status'], 'Concurrent processed state must remain authoritative in the refund store.');
    runtime_assert(!$GLOBALS['simulate_processed_webhook_during_refund'], 'The race simulation must be consumed exactly once.');

    // Case 13: a competing refund request that cannot acquire the transaction lock sends no Paystack request.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array();
    $GLOBALS['simulate_lock_unavailable'] = true;
    $blocked_refund = $gateway->process_refund('70000011', 10.0, 'Concurrent lock contention');
    runtime_assert(empty($blocked_refund['success']), 'A request without the transaction lock must be rejected.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'A request without the transaction lock must not contact Paystack.');
    runtime_assert(empty($GLOBALS['wpdb']->rows), 'A request without the transaction lock must not create a refund attempt.');
    $GLOBALS['simulate_lock_unavailable'] = false;

    // Case 14: settlement must fail closed when another operation owns the transaction lock.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array();
    $before_settle_calls = CheckoutIntentService::$settle_calls;
    $before_refund_callbacks = CheckoutIntentService::$refund_callback_calls;
    $GLOBALS['simulate_lock_unavailable'] = true;
    $blocked_settlement = $method->invoke($gateway, verified_payment());
    runtime_assert(empty($blocked_settlement['success']) && !empty($blocked_settlement['retryable']), 'Settlement must return a retryable failure when its transaction lock is unavailable.');
    runtime_assert($before_settle_calls === CheckoutIntentService::$settle_calls, 'Settlement must not call WPSS when the GABATA transaction lock is unavailable.');
    runtime_assert($before_refund_callbacks === CheckoutIntentService::$refund_callback_calls, 'Settlement must not enter WPSS refund_unsettled when the GABATA transaction lock is unavailable.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'Settlement lock contention must not contact Paystack.');
    $GLOBALS['simulate_lock_unavailable'] = false;

    // Case 15: a processed webhook must not update GABATA or WPSS while the same lock is unavailable.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['http_requests'] = array();
    $GLOBALS['http_queue'] = array();
    $GLOBALS['actions'] = array();
    $blocked_webhook_reference = 'gabata_refund_lock_contention_000000000000000000000000';
    $blocked_webhook_transaction_reference = 'gabata_cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    runtime_assert(PaystackRefundStore::create(array(
        'transaction_id' => '70000012',
        'transaction_reference' => $blocked_webhook_transaction_reference,
        'refund_reference' => $blocked_webhook_reference,
        'amount_minor' => 2500,
        'environment' => 'test',
    )), 'Could not seed webhook lock-contention test.');
    PaystackRefundStore::update($blocked_webhook_reference, 'test', 'pending', '90051');
    $GLOBALS['simulate_lock_unavailable'] = true;
    $blocked_webhook = $gateway->handle_webhook(array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90051,
            'reference' => $blocked_webhook_reference,
            'transaction_reference' => $blocked_webhook_transaction_reference,
            'amount' => 2500,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processed',
        ),
    ));
    runtime_assert(empty($blocked_webhook['success']) && !empty($blocked_webhook['retryable']), 'Processed webhook must return retryable failure when its transaction lock is unavailable.');
    runtime_assert('pending' === $GLOBALS['wpdb']->rows[$blocked_webhook_reference]['status'], 'Blocked processed webhook must not change the stored refund state.');
    runtime_assert(0 === count($GLOBALS['actions']), 'Blocked processed webhook must not emit the WPSS refund action.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'Blocked processed webhook must not verify or reconcile the transaction while lock is unavailable.');
    $GLOBALS['simulate_lock_unavailable'] = false;

    // Case 16: the same processed webhook succeeds after the lock becomes available.
    $GLOBALS['http_queue'] = array(
        paystack_response(array(
            'id' => 70000012,
            'reference' => $blocked_webhook_transaction_reference,
            'status' => 'reversed',
            'currency' => 'NGN',
            'domain' => 'test',
            'amount' => 2500,
        )),
    );
    $retried_webhook = $gateway->handle_webhook(array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90051,
            'reference' => $blocked_webhook_reference,
            'transaction_reference' => $blocked_webhook_transaction_reference,
            'amount' => 2500,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processed',
        ),
    ));
    runtime_assert(!empty($retried_webhook['success']), 'Processed webhook should reconcile after the lock becomes available.');
    runtime_assert('processed' === $GLOBALS['wpdb']->rows[$blocked_webhook_reference]['status'], 'Retried webhook did not persist the processed status.');
    runtime_assert(1 === count($GLOBALS['actions']), 'Retried processed webhook should emit exactly one WPSS reconciliation action.');


    // Case 17: lock every matching unassigned WPSS order in ascending order.
    \WPSellServices\Services\OrderService::reset();
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->wpss_order_rows = array(
        array('id' => 402, 'transaction_id' => '70000013'),
        array('id' => 401, 'transaction_id' => '70000013'),
    );
    $GLOBALS['actions'] = array();
    $multi_ref = 'gabata_refund_multi_order_000000000000000000000000';
    $multi_tx_ref = 'gabata_dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    runtime_assert(PaystackRefundStore::create(array('transaction_id' => '70000013', 'transaction_reference' => $multi_tx_ref, 'refund_reference' => $multi_ref, 'amount_minor' => 2500, 'environment' => 'test')), 'Could not seed multi-order lock test.');
    PaystackRefundStore::update($multi_ref, 'test', 'pending', '90061');
    $GLOBALS['http_queue'] = array(paystack_response(array('id' => 70000013, 'reference' => $multi_tx_ref, 'status' => 'reversed', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 2500)));
    $multi_event = $gateway->handle_webhook(array('event' => 'refund.processed', 'data' => array('id' => 90061, 'reference' => $multi_ref, 'transaction_reference' => $multi_tx_ref, 'amount' => 2500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'processed')));
    runtime_assert(!empty($multi_event['success']), 'Multi-order refund webhook should reconcile.');
    $multi_action = end($GLOBALS['actions']);
    runtime_assert(array(401 => 1, 402 => 1) === $multi_action[2]['held_during_action'], 'All matching orders must be locked in ascending order during WPSS reconciliation.');
    runtime_assert(array(401 => true, 402 => true) === $multi_action[2]['nested_lock_checks'], 'WPSS must re-acquire each outer lock re-entrantly.');
    runtime_assert(array(402, 401) === array_slice(\WPSellServices\Services\OrderService::$release_calls, -2), 'Outer order locks must be released in reverse order.');
    runtime_assert(empty(\WPSellServices\Services\OrderService::$held), 'No order locks may remain held.');

    // Case 18: partial acquisition failure releases prior locks and emits no action.
    \WPSellServices\Services\OrderService::reset();
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->wpss_order_rows = array(array('id' => 501, 'transaction_id' => '70000014'), array('id' => 502, 'transaction_id' => '70000014'));
    $GLOBALS['actions'] = array();
    \WPSellServices\Services\OrderService::$fail_order_id = 502;
    $partial_ref = 'gabata_refund_partial_order_lock_000000000000000000000';
    $partial_tx_ref = 'gabata_eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
    runtime_assert(PaystackRefundStore::create(array('transaction_id' => '70000014', 'transaction_reference' => $partial_tx_ref, 'refund_reference' => $partial_ref, 'amount_minor' => 2500, 'environment' => 'test')), 'Could not seed partial-lock test.');
    PaystackRefundStore::update($partial_ref, 'test', 'pending', '90062');
    $GLOBALS['http_queue'] = array(paystack_response(array('id' => 70000014, 'reference' => $partial_tx_ref, 'status' => 'reversed', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 2500)));
    $partial_event = $gateway->handle_webhook(array('event' => 'refund.processed', 'data' => array('id' => 90062, 'reference' => $partial_ref, 'transaction_reference' => $partial_tx_ref, 'amount' => 2500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'processed')));
    runtime_assert(empty($partial_event['success']) && !empty($partial_event['retryable']), 'Partial order-lock failure must be retryable.');
    runtime_assert(0 === count($GLOBALS['actions']), 'Partial order-lock failure must not emit the WPSS action.');
    runtime_assert(array(501) === \WPSellServices\Services\OrderService::$release_calls, 'Previously acquired locks must be released after partial failure.');
    runtime_assert(empty(\WPSellServices\Services\OrderService::$held), 'Partial failure must leave no locks held.');

    // Case 19: missing WPSS table must not be mistaken for an empty order lookup.
    \WPSellServices\Services\OrderService::reset();
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->wpss_table_missing = true;
    $GLOBALS['actions'] = array();
    $missing_ref = 'gabata_refund_missing_table_000000000000000000000000000000';
    $missing_tx_ref = 'gabata_ffffffff-ffff-4fff-8fff-ffffffffffff';
    runtime_assert(PaystackRefundStore::create(array('transaction_id' => '70000015', 'transaction_reference' => $missing_tx_ref, 'refund_reference' => $missing_ref, 'amount_minor' => 2500, 'environment' => 'test')), 'Could not seed missing-table test.');
    PaystackRefundStore::update($missing_ref, 'test', 'pending', '90063');
    $GLOBALS['http_queue'] = array(paystack_response(array('id' => 70000015, 'reference' => $missing_tx_ref, 'status' => 'reversed', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 2500)));
    $missing_event = $gateway->handle_webhook(array('event' => 'refund.processed', 'data' => array('id' => 90063, 'reference' => $missing_ref, 'transaction_reference' => $missing_tx_ref, 'amount' => 2500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'processed')));
    runtime_assert(empty($missing_event['success']) && !empty($missing_event['retryable']), 'Missing WPSS order table must fail closed.');
    runtime_assert(0 === count($GLOBALS['actions']), 'Missing WPSS order table must not emit the WPSS action.');

    // Case 20: a database error must not be treated as a successful empty lookup.
    \WPSellServices\Services\OrderService::reset();
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->wpss_lookup_error = true;
    $GLOBALS['actions'] = array();
    $error_ref = 'gabata_refund_order_lookup_error_000000000000000000000000';
    $error_tx_ref = 'gabata_12121212-1212-4121-8121-121212121212';
    runtime_assert(PaystackRefundStore::create(array('transaction_id' => '70000016', 'transaction_reference' => $error_tx_ref, 'refund_reference' => $error_ref, 'amount_minor' => 2500, 'environment' => 'test')), 'Could not seed lookup-error test.');
    PaystackRefundStore::update($error_ref, 'test', 'pending', '90064');
    $GLOBALS['http_queue'] = array(paystack_response(array('id' => 70000016, 'reference' => $error_tx_ref, 'status' => 'reversed', 'currency' => 'NGN', 'domain' => 'test', 'amount' => 2500)));
    $error_event = $gateway->handle_webhook(array('event' => 'refund.processed', 'data' => array('id' => 90064, 'reference' => $error_ref, 'transaction_reference' => $error_tx_ref, 'amount' => 2500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'processed')));
    runtime_assert(empty($error_event['success']) && !empty($error_event['retryable']), 'WPSS order lookup error must be retryable.');
    runtime_assert(0 === count($GLOBALS['actions']), 'WPSS order lookup error must not emit the WPSS action.');

    // Case 21: failed local persistence for a non-terminal refund event must request retry.
    \WPSellServices\Services\OrderService::reset();
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['actions'] = array();
    $persistence_ref = 'gabata_refund_status_persistence_retry_000000000000000000';
    $persistence_tx_ref = 'gabata_13131313-1313-4131-8131-131313131313';
    runtime_assert(PaystackRefundStore::create(array('transaction_id' => '70000017', 'transaction_reference' => $persistence_tx_ref, 'refund_reference' => $persistence_ref, 'amount_minor' => 2500, 'environment' => 'test')), 'Could not seed status-persistence retry test.');
    PaystackRefundStore::update($persistence_ref, 'test', 'initiating');
    $GLOBALS['wpdb']->fail_status_update = true;
    $persistence_event = $gateway->handle_webhook(array('event' => 'refund.pending', 'data' => array('id' => 90065, 'reference' => $persistence_ref, 'transaction_reference' => $persistence_tx_ref, 'amount' => 2500, 'currency' => 'NGN', 'domain' => 'test', 'status' => 'pending')));
    runtime_assert(empty($persistence_event['success']) && !empty($persistence_event['retryable']), 'Failed local persistence of pending refund status must return a retryable failure.');
    runtime_assert('initiating' === $GLOBALS['wpdb']->rows[$persistence_ref]['status'], 'Failed status persistence must not mutate the stored refund row.');
    runtime_assert(0 === count($GLOBALS['actions']), 'A pending refund status must never trigger WPSS order reconciliation.');

    // Case 22: a failed GABATA refund-ledger query must block new refunds.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->fail_processed_total_query = true;
    $GLOBALS['wpss_recorded_refund_minor'] = 0;
    $GLOBALS['http_requests'] = array();
    $failed_gabata_ledger = $gateway->process_refund('70000018', 25.00, 'Test ledger failure');
    runtime_assert(empty($failed_gabata_ledger['success']), 'A GABATA refund-ledger database error must block a new refund.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'A GABATA refund-ledger error must not contact Paystack.');

    // Case 23: a failed WPSS refund-ledger query must block new refunds.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->fail_wpss_refund_sum_query = true;
    $GLOBALS['http_requests'] = array();
    $failed_wpss_ledger = $gateway->process_refund('70000019', 25.00, 'Test ledger failure');
    runtime_assert(empty($failed_wpss_ledger['success']), 'A WPSS refund-ledger database error must block a new refund.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'A WPSS refund-ledger error must not contact Paystack.');

    // Case 24: a missing WPSS orders table must not be interpreted as zero refunds.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->wpss_table_missing = true;
    $GLOBALS['http_requests'] = array();
    $missing_wpss_ledger = $gateway->process_refund('70000020', 25.00, 'Test missing ledger');
    runtime_assert(empty($missing_wpss_ledger['success']), 'A missing WPSS orders table must block a new refund.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'A missing WPSS orders table must not contact Paystack.');

    // Case 25: an active-refund lookup database error must not permit a second Paystack refund.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->fail_refund_lookup_queries = true;
    $GLOBALS['http_requests'] = array();
    $failed_active_lookup = $gateway->process_refund('70000021', 25.00, 'Test active lookup failure');
    runtime_assert(empty($failed_active_lookup['success']), 'An active-refund lookup database error must block a new refund.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'An active-refund lookup error must not contact Paystack.');

    // Case 26: a webhook attempt lookup database error must request Paystack retry, not acknowledge unmatched.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->fail_refund_lookup_queries = true;
    $GLOBALS['actions'] = array();
    $lookup_error_event = $gateway->handle_webhook(array(
        'event' => 'refund.processed',
        'data' => array(
            'id' => 90067,
            'reference' => 'gabata_refund_lookup_error_000000000000000000000000',
            'transaction_reference' => 'gabata_14141414-1414-4141-8141-141414141414',
            'amount' => 2500,
            'currency' => 'NGN',
            'domain' => 'test',
            'status' => 'processed',
        ),
    ));
    runtime_assert(empty($lookup_error_event['success']) && !empty($lookup_error_event['retryable']), 'A webhook attempt lookup database error must be retryable, not acknowledged as unmatched.');
    runtime_assert(0 === count($GLOBALS['actions']), 'A webhook lookup error must not emit the WPSS refund action.');

    // Case 27: a failed deterministic-refund lookup must block settlement and refund creation.
    $GLOBALS['wpdb'] = new RuntimeRefundDb();
    $GLOBALS['wpdb']->fail_refund_lookup_queries = true;
    $GLOBALS['http_requests'] = array();
    $before_settle_calls = CheckoutIntentService::$settle_calls;
    $before_refund_callbacks = CheckoutIntentService::$refund_callback_calls;
    $failed_existing_refund_lookup = $method->invoke($gateway, verified_payment());
    runtime_assert(empty($failed_existing_refund_lookup['success']) && !empty($failed_existing_refund_lookup['retryable']), 'A failed existing-refund lookup during settlement must return a retryable failure.');
    runtime_assert($before_settle_calls === CheckoutIntentService::$settle_calls, 'A failed existing-refund lookup must stop before WPSS settlement.');
    runtime_assert($before_refund_callbacks === CheckoutIntentService::$refund_callback_calls, 'A failed existing-refund lookup must stop before WPSS automatic refund handling.');
    runtime_assert(0 === count($GLOBALS['http_requests']), 'A failed existing-refund lookup must not contact Paystack.');

    echo "PASS: concurrent processed-state precedence and transaction-lock contention tests passed with the existing refund runtime suite.\n";
}
