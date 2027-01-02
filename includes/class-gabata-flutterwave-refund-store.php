<?php
/**
 * Persistent Flutterwave refund attempt tracking.
 *
 * @package GABATA\WPSS\Gateways
 */
declare(strict_types=1);

namespace GABATA\WPSS\Gateways;

defined('ABSPATH') || exit;

final class FlutterwaveRefundStore {
    private const SCHEMA_VERSION = '1.0.0';
    private const OPTION = 'gabata_flutterwave_refund_schema';

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'gabata_flutterwave_refunds';
    }

    public static function maybe_install(): void {
        if (get_option(self::OPTION) !== self::SCHEMA_VERSION) self::install();
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            transaction_id varchar(64) NOT NULL,
            transaction_reference varchar(128) NOT NULL,
            refund_reference varchar(64) NOT NULL,
            flutterwave_refund_id varchar(64) NOT NULL DEFAULT '',
            flutterwave_ref varchar(128) NOT NULL DEFAULT '',
            wpss_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            amount_minor bigint(20) unsigned NOT NULL,
            currency char(3) NOT NULL DEFAULT 'NGN',
            environment varchar(8) NOT NULL,
            status varchar(32) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY environment_refund (environment,refund_reference),
            KEY provider_refund (environment,flutterwave_refund_id),
            KEY transaction_status (environment,transaction_id,status),
            KEY transaction_reference (environment,transaction_reference),
            KEY wpss_order (wpss_order_id)
        ) {$charset};";
        dbDelta($sql);
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists === $table) update_option(self::OPTION, self::SCHEMA_VERSION, false);
    }

    public static function acquire_transaction_lock(string $transaction_id, string $environment): bool {
        global $wpdb;
        $name = 'gabata_fw_ref_' . substr(hash('sha256', $environment . '|' . $transaction_id), 0, 32);
        return '1' === (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
    }

    public static function release_transaction_lock(string $transaction_id, string $environment): void {
        global $wpdb;
        $name = 'gabata_fw_ref_' . substr(hash('sha256', $environment . '|' . $transaction_id), 0, 32);
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    public static function find_by_reference(string $reference, string $environment): array|false|null {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE refund_reference = %s AND environment = %s LIMIT 1',
            $reference, $environment
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) return false;
        return is_array($row) ? $row : null;
    }

    public static function find_by_provider_id(string $provider_id, string $environment): array|false|null {
        global $wpdb;
        if ('' === $provider_id) return null;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE flutterwave_refund_id = %s AND environment = %s LIMIT 1',
            $provider_id, $environment
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) return false;
        return is_array($row) ? $row : null;
    }

    public static function find_active(string $transaction_id, string $environment): array|false|null {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table() . "
             WHERE transaction_id = %s AND environment = %s
             AND status IN ('initiating','pending','processing','needs-attention')
             ORDER BY id DESC LIMIT 1",
            $transaction_id, $environment
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) return false;
        return is_array($row) ? $row : null;
    }

    /**
     * Recover a refund webhook whose initiation response was lost. Match only
     * one unbound initiating row by the original payment identity and amount.
     */
    public static function find_unbound_attempt(string $transaction_id, string $environment, string $provider_ref, int $amount_minor): array|false|null {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table() . "
             WHERE transaction_id = %s AND environment = %s
             AND flutterwave_refund_id = '' AND flutterwave_ref = %s
             AND amount_minor = %d AND status = 'initiating'
             ORDER BY id DESC LIMIT 2",
            $transaction_id, $environment, $provider_ref, $amount_minor
        ), ARRAY_A);
        if (!is_array($rows) || !empty($wpdb->last_error)) return false;
        if (1 !== count($rows)) return null;
        return $rows[0];
    }

    public static function processed_total_minor(string $transaction_id, string $environment): ?int {
        global $wpdb;
        $amount = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM " . self::table() . "
             WHERE transaction_id = %s AND environment = %s AND status = 'processed'",
            $transaction_id, $environment
        ));
        if (null === $amount || !empty($wpdb->last_error)) return null;
        return (int)$amount;
    }

    public static function create(array $data): bool {
        global $wpdb;
        $now = current_time('mysql', true);
        $result = $wpdb->insert(self::table(), array(
            'transaction_id' => (string)$data['transaction_id'],
            'transaction_reference' => (string)$data['transaction_reference'],
            'refund_reference' => (string)$data['refund_reference'],
            'flutterwave_refund_id' => '',
            'flutterwave_ref' => (string)($data['flutterwave_ref'] ?? ''),
            'wpss_order_id' => max(0, (int)($data['wpss_order_id'] ?? 0)),
            'amount_minor' => (int)$data['amount_minor'],
            'currency' => 'NGN',
            'environment' => (string)$data['environment'],
            'status' => 'initiating',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%s','%s','%s','%s','%s','%d','%d','%s','%s','%s','%s'));
        return 1 === $result;
    }

    public static function update(string $reference, string $environment, string $status, string $provider_id = '', string $provider_ref = ''): bool {
        global $wpdb;
        $allowed = array('initiating','pending','processing','needs-attention','failed','processed');
        if (!in_array($status, $allowed, true)) return false;
        $sql = "UPDATE " . self::table() . "
                SET status = %s,
                    flutterwave_refund_id = IF(%s = '', flutterwave_refund_id, %s),
                    flutterwave_ref = IF(%s = '', flutterwave_ref, %s),
                    updated_at = %s
                WHERE refund_reference = %s AND environment = %s";
        $args = array($status, $provider_id, $provider_id, $provider_ref, $provider_ref, current_time('mysql', true), $reference, $environment);
        // Both outcomes are terminal. A delayed webhook or duplicate event may
        // repeat the same outcome, but must never flip processed <-> failed.
        if (in_array($status, array('processed', 'failed'), true)) {
            $sql .= " AND (status NOT IN ('processed','failed') OR status = %s)";
            $args[] = $status;
        } else {
            $sql .= " AND status NOT IN ('processed','failed')";
        }
        $updated = $wpdb->query($wpdb->prepare($sql, $args));
        if (false === $updated) return false;
        $row = self::find_by_reference($reference, $environment);
        if (!is_array($row)) return false;
        return (string)($row['status'] ?? '') === $status;
    }

    public static function bind_wpss_order(string $reference, string $environment, int $order_id): bool {
        global $wpdb;
        if ($order_id <= 0) return false;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . "
             SET wpss_order_id = %d, updated_at = %s
             WHERE refund_reference = %s AND environment = %s
             AND (wpss_order_id = 0 OR wpss_order_id = %d)",
            $order_id, current_time('mysql', true), $reference, $environment, $order_id
        ));
        if (false === $updated) return false;
        $row = self::find_by_reference($reference, $environment);
        return is_array($row) && (int)($row['wpss_order_id'] ?? 0) === $order_id;
    }
}
