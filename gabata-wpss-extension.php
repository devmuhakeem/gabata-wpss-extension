<?php
/**
 * Plugin Name: GABATA – WP Sell Services Extensions
 * Description: Additional payment integrations for WP Sell Services, beginning with Paystack.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author: GABATA
 * Text Domain: gabata-wpss-extensions
 */
defined( 'ABSPATH' ) || exit;
define( 'GABATA_WPSS_EXT_VERSION', '0.1.0' );
define( 'GABATA_WPSS_EXT_FILE', __FILE__ );
define( 'GABATA_WPSS_EXT_PATH', plugin_dir_path( __FILE__ ) );

add_action( 'plugins_loaded', static function (): void {
    if ( ! class_exists( '\\WPSellServices\\Integrations\\Gateways\\AbstractPaymentGateway' ) || ! interface_exists( '\\WPSellServices\\Integrations\\Contracts\\PaymentGatewayInterface' ) ) {
        add_action( 'admin_notices', static function (): void {
            if ( current_user_can( 'activate_plugins' ) ) {
                echo '<div class="notice notice-warning"><p>' . esc_html__( 'GABATA WP Sell Services Extensions requires WP Sell Services 2.1.0 or compatible. The Paystack gateway has not been loaded.', 'gabata-wpss-extensions' ) . '</p></div>';
            }
        } );
        return;
    }
    require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-gateway.php';
    add_filter( 'wpss_payment_gateways', static function ( array $gateways ): array {
        $gateway = new \\GABATA\\WPSS\\Gateways\\PaystackGateway();
        $gateway->init();
        $gateways['paystack'] = $gateway;
        return $gateways;
    }, 20 );
}, 5 );
