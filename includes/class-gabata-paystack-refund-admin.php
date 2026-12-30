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
        add_action('admin_post_gabata_retry_paystack_refund', array(self::class, 'handle_retry_refund'));
        add_action('admin_notices', array(self::class, 'render_recovery_notice'));
    }

    public static function handle_retry_refund(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to resolve Paystack refunds.', 'gabata-wpss-extensions'), '', array('response' => 403));
        }

        $reference = isset($_POST['refund_reference']) ? sanitize_text_field(wp_unslash($_POST['refund_reference'])) : '';
        if ('' === $reference) {
            self::store_recovery_notice('error', __('The refund reference is missing. No retry was sent.', 'gabata-wpss-extensions'));
            wp_safe_redirect(admin_url('index.php'));
            exit;
        }

        check_admin_referer('gabata_retry_paystack_refund_' . $reference);
        $account_number = isset($_POST['account_number']) ? sanitize_text_field(wp_unslash($_POST['account_number'])) : '';
        $bank_id = isset($_POST['bank_id']) ? sanitize_text_field(wp_unslash($_POST['bank_id'])) : '';
        if (!preg_match('/^[0-9]{10}$/', $account_number) || !preg_match('/^[0-9]{1,10}$/', $bank_id)) {
            self::store_recovery_notice('invalid', __('Enter a valid 10-digit account number and numeric Paystack bank ID. No retry was sent.', 'gabata-wpss-extensions'));
            wp_safe_redirect(admin_url('index.php'));
            exit;
        }

        if (!class_exists(PaystackGateway::class)) {
            $abstract = '\\WPSellServices\\Integrations\\Gateways\\AbstractPaymentGateway';
            if (!class_exists($abstract) || !defined('GABATA_WPSS_EXT_PATH')) {
                self::store_recovery_notice('error', __('The WP Sell Services gateway API is unavailable. No retry was sent.', 'gabata-wpss-extensions'));
                wp_safe_redirect(admin_url('index.php'));
                exit;
            }
            require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-gateway.php';
        }

        // The gateway sends these values directly to Paystack. They are never
        // included in the notice, transient, database, or diagnostic log.
        $gateway = new PaystackGateway();
        $result = $gateway->retry_needs_attention_refund($reference, $account_number, $bank_id);
        unset($account_number, $bank_id);

        $status = sanitize_key((string)($result['status'] ?? ''));
        $message = '';
        $type = 'error';
        if (!empty($result['success'])) {
            $type = 'success';
            $message = (string)($result['message'] ?? __('Paystack accepted the existing refund retry. The order will update only after refund.processed is reconciled.', 'gabata-wpss-extensions'));
        } elseif ('retrying' === $status) {
            $type = 'warning';
            $message = (string)($result['error'] ?? __('The retry outcome is unknown. The refund remains protected against duplicate submission; check Paystack before taking further action.', 'gabata-wpss-extensions'));
        } else {
            $message = (string)($result['error'] ?? __('Paystack did not accept the refund retry. Check the refund status before trying again.', 'gabata-wpss-extensions'));
        }

        $message = sanitize_text_field(wp_strip_all_tags($message));
        if (function_exists('mb_substr')) {
            $message = mb_substr($message, 0, 240);
        } else {
            $message = substr($message, 0, 240);
        }
        self::store_recovery_notice($type, $message);
        wp_safe_redirect(admin_url('index.php'));
        exit;
    }

    private static function store_recovery_notice(string $type, string $message): void {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }
        $allowed = array('success', 'warning', 'invalid', 'error');
        $type = in_array($type, $allowed, true) ? $type : 'error';
        $message = sanitize_text_field(wp_strip_all_tags($message));
        set_transient('gabata_paystack_recovery_notice_' . $user_id, array(
            'type' => $type,
            'message' => substr($message, 0, 240),
        ), 5 * MINUTE_IN_SECONDS);
    }

    public static function render_recovery_notice(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }
        $key = 'gabata_paystack_recovery_notice_' . $user_id;
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $type = sanitize_key((string)($notice['type'] ?? 'error'));
        $classes = array(
            'success' => 'notice-success',
            'warning' => 'notice-warning',
            'invalid' => 'notice-error',
            'error' => 'notice-error',
        );
        $class = $classes[$type] ?? 'notice-error';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html((string)$notice['message']) . '</p></div>';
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
        echo '<th>' . esc_html__('Action', 'gabata-wpss-extensions') . '</th>';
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
            echo '<td>';
            if ('needs-attention' === $status && ctype_digit((string)($row['paystack_refund_id'] ?? ''))) {
                $reference = (string)$row['refund_reference'];
                echo '<details><summary>' . esc_html__('Resolve Refund', 'gabata-wpss-extensions') . '</summary>';
                echo '<p class="description">' . esc_html__('Enter bank details supplied by the customer. These details are sent to Paystack and are not saved by this plugin.', 'gabata-wpss-extensions') . '</p>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                echo '<input type="hidden" name="action" value="gabata_retry_paystack_refund">';
                echo '<input type="hidden" name="refund_reference" value="' . esc_attr($reference) . '">';
                wp_nonce_field('gabata_retry_paystack_refund_' . $reference);
                echo '<p><label>' . esc_html__('Customer account number', 'gabata-wpss-extensions') . '<br><input type="text" name="account_number" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" autocomplete="off" required></label></p>';
                echo '<p><label>' . esc_html__('Paystack bank ID', 'gabata-wpss-extensions') . '<br><input type="text" name="bank_id" inputmode="numeric" pattern="[0-9]{1,10}" maxlength="10" autocomplete="off" required></label></p>';
                echo '<p><button type="submit" class="button button-primary">' . esc_html__('Retry Existing Refund', 'gabata-wpss-extensions') . '</button></p>';
                echo '</form></details>';
            } elseif ('retrying' === $status) {
                echo esc_html__('Retry outcome being checked', 'gabata-wpss-extensions');
            } else {
                echo '&mdash;';
            }
            echo '</td>';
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
                    WHERE r.status IN ('initiating','pending','processing','needs-attention','retrying','failed')
                    GROUP BY r.id
                    ORDER BY r.updated_at DESC
                    LIMIT 25";
            $rows = $wpdb->get_results($wpdb->prepare($sql, 'paystack'), ARRAY_A);
        } else {
            $sql = "SELECT r.*, NULL AS order_ids
                    FROM {$refunds_table} r
                    WHERE r.status IN ('initiating','pending','processing','needs-attention','retrying','failed')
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
            'retrying' => __('Refund Retry Submitted', 'gabata-wpss-extensions'),
            'failed' => __('Refund Failed', 'gabata-wpss-extensions'),
        );

        return $labels[$status] ?? ucfirst(str_replace('-', ' ', $status));
    }
}
