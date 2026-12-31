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
        $raw_reference = $_POST['refund_reference'] ?? '';
        $reference = is_string($raw_reference) ? sanitize_text_field(wp_unslash($raw_reference)) : '';
        if ('' === $reference) {
            self::redirect_with_notice('error', __('The refund reference is missing. No retry was sent.', 'gabata-wpss-extensions'));
            exit;
        }
        check_admin_referer('gabata_retry_paystack_refund_' . $reference);
        $raw_account_number = $_POST['account_number'] ?? '';
        $raw_bank_id = $_POST['bank_id'] ?? '';
        $account_number = is_string($raw_account_number) ? sanitize_text_field(wp_unslash($raw_account_number)) : '';
        $bank_id = is_string($raw_bank_id) ? sanitize_text_field(wp_unslash($raw_bank_id)) : '';
        if (!preg_match('/^[0-9]{10}$/', $account_number) || !preg_match('/^[0-9]{1,10}$/', $bank_id)) {
            self::redirect_with_notice('error', __('The submitted recovery details were invalid. No retry was sent.', 'gabata-wpss-extensions'));
            exit;
        }
        if (!class_exists(PaystackGateway::class)) {
            $abstract = '\\WPSellServices\\Integrations\\Gateways\\AbstractPaymentGateway';
            if (!class_exists($abstract) || !defined('GABATA_WPSS_EXT_PATH')) {
                self::redirect_with_notice('error', __('The Paystack gateway could not be loaded. No retry was sent.', 'gabata-wpss-extensions'));
                exit;
            }
            require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-gateway.php';
        }
        $gateway = new PaystackGateway();
        $result = $gateway->retry_needs_attention_refund($reference, $account_number, $bank_id);
        $notice = !empty($result['success']) ? 'success' : ('retrying' === ($result['status'] ?? '') ? 'warning' : 'error');
        $message = (string)($result['message'] ?? $result['error'] ?? __('The retry request returned no explanation. Check the refund row before taking further action.', 'gabata-wpss-extensions'));
        self::redirect_with_notice($notice, $message);
        exit;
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

    /**
     * Store a one-time result for this administrator and redirect to the dashboard.
     * Only a short, sanitized message is retained; submitted bank details are not.
     */
    private static function redirect_with_notice(string $type, string $message): void {
        $user_id = get_current_user_id();
        if ($user_id > 0) {
            $message = sanitize_text_field($message);
            // Redact any 10-digit sequence in case an upstream error echoes input.
            $message = preg_replace('/(?<![0-9])[0-9]{10}(?![0-9])/', '[redacted]', $message);
            $message = function_exists('mb_substr') ? mb_substr($message, 0, 300) : substr($message, 0, 300);
            set_transient('gabata_refund_recovery_notice_' . $user_id, array(
                'type' => in_array($type, array('success', 'warning', 'error'), true) ? $type : 'error',
                'message' => $message,
            ), 5 * MINUTE_IN_SECONDS);
        }
        wp_safe_redirect(admin_url('index.php'));
        exit;
    }

    /** Render the recovery result independently of the dashboard widget. */
    public static function render_recovery_notice(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $key = 'gabata_refund_recovery_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $types = array('success' => 'notice-success', 'warning' => 'notice-warning', 'error' => 'notice-error');
        $type = sanitize_key((string)($notice['type'] ?? 'error'));
        $class = $types[$type] ?? 'notice-error';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html((string)$notice['message']) . '</p></div>';
    }

    /** Load Paystack's current-environment bank list for the recovery selector. */
    private static function get_bank_options() {
        if (!class_exists(PaystackGateway::class)) {
            $abstract = '\WPSellServices\Integrations\Gateways\AbstractPaymentGateway';
            if (!class_exists($abstract) || !defined('GABATA_WPSS_EXT_PATH')) {
                return new \WP_Error('gabata_gateway_unavailable', __('The Paystack gateway is not available to load bank options.', 'gabata-wpss-extensions'));
            }
            require_once GABATA_WPSS_EXT_PATH . 'includes/class-gabata-paystack-gateway.php';
        }
        return (new PaystackGateway())->get_nigerian_banks();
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
                $banks = self::get_bank_options();
                echo '<p><label>' . esc_html__('Customer account number', 'gabata-wpss-extensions') . '<br><input type="text" name="account_number" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" autocomplete="off" required></label></p>';
                if (is_wp_error($banks)) {
                    echo '<p class="notice notice-error inline"><strong>' . esc_html__('Bank list unavailable:', 'gabata-wpss-extensions') . '</strong> ' . esc_html($banks->get_error_message()) . '</p>';
                    echo '<p class="description">' . esc_html__('The recovery form is disabled until GABATA can retrieve the verified Paystack bank list. Do not guess a bank ID.', 'gabata-wpss-extensions') . '</p>';
                } else {
                    echo '<p><label>' . esc_html__('Customer bank', 'gabata-wpss-extensions') . '<br><select name="bank_id" required>';
                    echo '<option value="">' . esc_html__('Select the customer bank', 'gabata-wpss-extensions') . '</option>';
                    foreach ($banks as $bank) {
                        echo '<option value="' . esc_attr((string)$bank['id']) . '">' . esc_html((string)$bank['name']) . '</option>';
                    }
                    echo '</select></label></p>';
                    echo '<p class="description">' . esc_html__('Bank IDs are selected automatically from Paystack’s Nigerian bank list for the active Test/Live environment.', 'gabata-wpss-extensions') . '</p>';
                    echo '<p><button type="submit" class="button button-primary">' . esc_html__('Retry Existing Refund', 'gabata-wpss-extensions') . '</button></p>';
                }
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
