<?php
/** Lightweight WP Sell Services 2.1.0 gateway contract smoke test. */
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
    require_once __DIR__ . '/../includes/class-gabata-paystack-refund-store.php';
    require_once __DIR__ . '/../includes/class-gabata-paystack-gateway.php';
    $class = new \ReflectionClass(\GABATA\WPSS\Gateways\PaystackGateway::class);
    if (!$class->isInstantiable()) throw new \RuntimeException('Gateway is not instantiable.');
    foreach (array('init', 'process_refund', 'handle_webhook', 'rest_create_intent', 'rest_confirm_payment', 'handle_webhook_callback', 'handle_return', 'is_test_mode') as $method) {
        if (!$class->hasMethod($method)) throw new \RuntimeException('Missing method: ' . $method);
    }
    echo "PASS: Paystack gateway satisfies the WPSS 2.1.0 interface contract.\n";
}
