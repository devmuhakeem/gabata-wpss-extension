<?php
/** Lightweight WP Sell Services 2.1.0 gateway, refund-store, and refund-admin smoke test. */
namespace {
    define('ABSPATH', __DIR__);
    function get_option($key, $default = false) { return $default; }
    function __($text, $domain = null) { return $text; }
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

    $gateway = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackGateway::class);
    if (!$gateway->isInstantiable()) throw new \RuntimeException('Gateway is not instantiable.');
    foreach (array('init', 'process_refund', 'handle_webhook', 'rest_create_intent', 'rest_confirm_payment', 'handle_webhook_callback', 'handle_return', 'is_test_mode') as $method) {
        if (!$gateway->hasMethod($method)) throw new \RuntimeException('Missing gateway method: ' . $method);
    }

    $admin = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackRefundAdmin::class);
    foreach (array('init', 'register_dashboard_widget', 'render_dashboard_widget', 'format_order_ids') as $method) {
        if (!$admin->hasMethod($method)) throw new \RuntimeException('Missing refund-admin method: ' . $method);
    }
    $format_orders = $admin->getMethod('format_order_ids');
    $format_orders->setAccessible(true);
    $formatted_orders = $format_orders->invoke(null, '101, 102, 102, invalid, 103');
    if ($formatted_orders !== '#101, #102, #103') {
        throw new \RuntimeException('Refund admin did not format multiple linked order IDs correctly.');
    }
    $admin_source = file_get_contents(__DIR__ . '/../includes/class-gabata-paystack-refund-admin.php');
    if (strpos($admin_source, 'GROUP_CONCAT(DISTINCT o.id ORDER BY o.id SEPARATOR') === false
        || strpos($admin_source, 'GROUP BY r.id') === false) {
        throw new \RuntimeException('Refund admin query must aggregate matching WPSS orders into one refund row.');
    }

    $store = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackRefundStore::class);
    foreach (array('install', 'maybe_install', 'acquire_transaction_lock', 'release_transaction_lock', 'find_active', 'find_for_event', 'processed_total_minor', 'create', 'update', 'update_for_event') as $method) {
        if (!$store->hasMethod($method)) throw new \RuntimeException('Missing refund-store method: ' . $method);
    }

    echo "PASS: Paystack gateway, persistent refund store, and admin widget load successfully.\n";
}
