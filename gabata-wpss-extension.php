<?php
/**
 * Plugin Name: GABATA – WP Sell Services Extensions
 * Description: Additional payment integrations for WP Sell Services, beginning with Paystack.
 * Version: 0.2.10
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author: GABATA
 * Text Domain: gabata-wpss-extensions
 */
defined( 'ABSPATH' ) || exit;

define( 'GABATA_WPSS_EXT_VERSION', '0.2.10' );
define( 'GABATA_WPSS_EXT_FILE', __FILE__ );
define( 'GABATA_WPSS_EXT_PATH', plugin_dir_path( __FILE__ ) );

require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-refund-store.php';
require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-refund-admin.php';
\\GABATA\\WPSS\\Gateways\\PaystackRefundAdmin::init();
register_activation_hook( __FILE__, array( '\\\\GABATA\\\\WPSS\\\\Gateways\\\\PaystackRefundStore', 'install' ) );

/**
 * Register before WP Sell Services builds its gateway list, but defer class
 * detection and loading until its filter is actually applied. WPSS may not
 * have registered its autoloader/classes at plugins_loaded priority 5.
 */
add_action( 'plugins_loaded', static function (): void {
    add_filter( 'wpss_payment_gateways', static function ( array $gateways ): array {
        $abstract = '\\\\WPSellServices\\\\Integrations\\\\Gateways\\\\AbstractPaymentGateway';
        $contract = '\\\\WPSellServices\\\\Integrations\\\\Contracts\\\\PaymentGatewayInterface';

        if ( ! class_exists( $abstract ) || ! interface_exists( $contract ) ) {
            add_action( 'admin_notices', static function (): void {
                if ( current_user_can( 'activate_plugins' ) ) {
                    echo '<div class="notice notice-warning"><p>' .
                        esc_html__( 'GABATA WP Sell Services Extensions could not find the WP Sell Services gateway API when the gateway list was built. Confirm WP Sell Services 2.1.0 is active and its gateway API is loaded.', 'gabata-wpss-extensions' ) .
                        '</p></div>';
                }
            } );
            return $gateways;
        }

        require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-gateway.php';
        require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-flutterwave-gateway.php';

        $paystack = new \\\\GABATA\\\\WPSS\\\\Gateways\\\\PaystackGateway();
        $paystack->init();
        $gateways['paystack'] = $paystack;

        // Flutterwave is registered for administrator configuration, but its
        // is_enabled() remains false until explicitly enabled with credentials.
        $flutterwave = new \\\\GABATA\\\\WPSS\\\\Gateways\\\\FlutterwaveGateway();
        $flutterwave->init();
        $gateways['flutterwave'] = $flutterwave;

        return $gateways;
    }, 20 );
}, 5 );
