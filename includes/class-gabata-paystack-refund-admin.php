<?php
/**
 * Admin dashboard visibility for asynchronous Paystack refunds.
 *
 * @package GABATA\WPSS\Gateways
 */
declare(strict_types=1);

namespace GABATA\WPSS\Gateways;

defined('ABSPATH') || exit;

final class PaystackRefundAdmin {
    public static function init(): void {
        add_action('wp_dashboard_setup', array(self::class, 'register_dashboard_widget'));
    }

    public static function register_dashboard_widget(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        wp_add_dashboard_widget(
            'gabata_paystack_refunds',
            __('GABATA Paystack Refunds', 'gabata-wpss-extensions'),
            array(self::class, 'render_dashboard_widget')
        );
    }

    public static function render_dashboard_widget(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        $rows = self::get_unresolved_refunds();
        if (empty($rows)) {
            echo '<p>' . esc_html__('There are no pending or unresolved Paystack refunds.', 'gabata-wpss-extensions') . '</p>';
            return;
        }

        echo '<p>' . esc_html__('These refunds have not reached a completed state. WP Sell Services order statuses remain unchanged until Paystack confirms processing.', 'gabata-wpss-extensions') . '</p>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('WPSS Order', 'gabata-wpss-extensions') . '</th>';
        echo '<th>' . esc_html__('Amount', 'gabata-wpss-extensions') . '</th>';
        echo '<th>' . esc_html__('Status', 'gabata-wpss-extensions') . '</th>';
        echo '<th>' . esc_html__('Environment', 'gabata-wpss-extensions') . '</th>';
        echo '<th>' . esc_html__('Last Updated', 'gabata-wpss-extensions') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $status = sanitize_key((string) $row['status']);
            $label = self::status_label($status);
            $class = in_array($status, array('needs-attention', 'failed'), true) ? 'notice-error' : 'notice-warning';
            $amount = '₦' . number_format_i18n(((int) $row['amount_minor']) / 100, 2);
            $order = self::format_order_ids((string) ($row['order_ids'] ?? ''));
            $updated = mysql2date(get_option('date_format') . ' ' . get_option('time_format'), (string) $row['updated_at']);

            echo '<tr>';
            echo '<td>' . esc_html($order) . '</td>';
            echo '<td>' . esc_html($amount) . '</td>';
            echo '<td><span class="' . esc_attr($class) . '" style="display:inline-block;padding:2px 6px;">' . esc_html($label) . '</span></td>';
            echo '<td>' . esc_html(ucfirst((string) $row['environment'])) . '</td>';
            echo '<td>' . esc_html($updated) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '<p class="description">' . esc_html__('This list updates when the dashboard is loaded. Processed refunds are removed automatically after the Paystack webhook is reconciled.', 'gabata-wpss-extensions') . '</p>';
    }

    private static function get_unresolved_refunds(): array {
        global $wpdb;

        $refunds_table = PaystackRefundStore::table();
        $orders_table = $wpdb->prefix . 'wpss_orders';
        $orders_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $orders_table));

        if ($orders_exists === $orders_table) {
            $sql = "SELECT r.*, GROUP_CONCAT(DISTINCT o.id ORDER BY o.id SEPARATOR ', ') AS order_ids
                    FROM {$refunds_table} r
                    LEFT JOIN {$orders_table} o
                      ON o.transaction_id = r.transaction_id
                     AND o.payment_method = %s
                    WHERE r.status IN ('initiating','pending','processing','needs-attention','failed')
                    GROUP BY r.id
                    ORDER BY r.updated_at DESC
                    LIMIT 25";
            $rows = $wpdb->get_results($wpdb->prepare($sql, 'paystack'), ARRAY_A);
        } else {
            $sql = "SELECT r.*, NULL AS order_ids
                    FROM {$refunds_table} r
                    WHERE r.status IN ('initiating','pending','processing','needs-attention','failed')
                    ORDER BY r.updated_at DESC
                    LIMIT 25";
            $rows = $wpdb->get_results($sql, ARRAY_A);
        }

        return is_array($rows) ? $rows : array();
    }

    private static function format_order_ids(string $order_ids): string {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $order_ids)))));

        if (empty($ids)) {
            return '—';
        }

        return implode(', ', array_map(static function (int $id): string {
            return '#' . $id;
        }, $ids));
    }

    private static function status_label(string $status): string {
        $labels = array(
            'initiating' => __('Awaiting Paystack confirmation', 'gabata-wpss-extensions'),
            'pending' => __('Refund Pending', 'gabata-wpss-extensions'),
            'processing' => __('Refund Processing', 'gabata-wpss-extensions'),
            'needs-attention' => __('Needs Attention', 'gabata-wpss-extensions'),
            'failed' => __('Refund Failed', 'gabata-wpss-extensions'),
        );

        return $labels[$status] ?? ucfirst(str_replace('-', ' ', $status));
    }
}
