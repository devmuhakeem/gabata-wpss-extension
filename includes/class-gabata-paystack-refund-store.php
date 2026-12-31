<?php
/**
 * Persistent Paystack refund attempt tracking.
 *
 * @package GABATA\WPSS\Gateways
 */
declare(strict_types=1);

namespace GABATA\WPSS\Gateways;

defined('ABSPATH') || exit;

final class PaystackRefundStore {
    private const SCHEMA_VERSION = '1.1.0';
    private const OPTION = 'gabata_paystack_refund_schema';

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'gabata_paystack_refunds';
    }

    public static function maybe_install(): void {
        if (get_option(self::OPTION) === self::SCHEMA_VERSION) {
            return;
        }
        self::install();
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
            paystack_refund_id varchar(64) NOT NULL DEFAULT '',
            wpss_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            amount_minor bigint(20) unsigned NOT NULL,
            currency char(3) NOT NULL DEFAULT 'NGN',
            environment varchar(8) NOT NULL,
            status varchar(24) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY environment_refund (environment,refund_reference),
            KEY transaction_status (environment,transaction_id,status),
            KEY transaction_reference (environment,transaction_reference),
            KEY wpss_order (wpss_order_id)
        ) {$charset};";
        dbDelta($sql);
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists === $table) {
            update_option(self::OPTION, self::SCHEMA_VERSION, false);
        }
    }

    public static function acquire_transaction_lock(string $transaction_id, string $environment): bool {
        global $wpdb;
        $name = 'gabata_ps_ref_' . substr(hash('sha256', $environment . '|' . $transaction_id), 0, 32);
        return '1' === (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
    }

    public static function release_transaction_lock(string $transaction_id, string $environment): void {
        global $wpdb;
        $name = 'gabata_ps_ref_' . substr(hash('sha256', $environment . '|' . $transaction_id), 0, 32);
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    public static function find_by_reference(string $refund_reference, string $environment): array|false|null {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE refund_reference = %s AND environment = %s LIMIT 1",
            $refund_reference, $environment
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) {
            return false;
        }
        return is_array($row) ? $row : null;
    }

    public static function find_active(string $transaction_id, string $environment): array|false|null {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE transaction_id = %s AND environment = %s
             AND status IN ('initiating','pending','processing','needs-attention','retrying')
             ORDER BY id DESC LIMIT 1",
            $transaction_id,
            $environment
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) {
            return false;
        }
        return is_array($row) ? $row : null;
    }

    public static function processed_total_minor(string $transaction_id, string $environment): ?int {
        global $wpdb;
        $table = self::table();
        $amount = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM {$table}
             WHERE transaction_id = %s AND environment = %s AND status = 'processed'",
            $transaction_id,
            $environment
        ));
        // COALESCE returns numeric zero for a valid empty result. NULL or a
        // database error means the refund total is unknown and must fail closed.
        if (null === $amount || !empty($wpdb->last_error)) {
            return null;
        }
        return (int)$amount;
    }

    /**
     * Match an identifier-free webhook only when exactly one attempt fits.
     * Never guess between repeated partial refunds of the same amount.
     */
    public static function find_for_event(string $transaction_reference, int $amount_minor, string $environment): array|false|null {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE transaction_reference = %s AND amount_minor = %d AND environment = %s
             ORDER BY id DESC LIMIT 2",
            $transaction_reference,
            $amount_minor,
            $environment
        ), ARRAY_A);
        if (!empty($wpdb->last_error) || !is_array($rows)) {
            return false;
        }
        if (1 !== count($rows)) {
            return null;
        }
        return $rows[0];
    }

    public static function create(array $data): bool {
        global $wpdb;
        $now = current_time('mysql', true);
        $result = $wpdb->insert(
            self::table(),
            array(
                'transaction_id' => (string)$data['transaction_id'],
                'transaction_reference' => (string)$data['transaction_reference'],
                'refund_reference' => (string)$data['refund_reference'],
                'paystack_refund_id' => '',
                'wpss_order_id' => max(0, (int)($data['wpss_order_id'] ?? 0)),
                'amount_minor' => (int)$data['amount_minor'],
                'currency' => 'NGN',
                'environment' => (string)$data['environment'],
                'status' => 'initiating',
                'created_at' => $now,
                'updated_at' => $now,
            ),
            array('%s','%s','%s','%s','%d','%d','%s','%s','%s','%s','%s')
        );
        return 1 === $result;
    }

    /**
     * Bind a refund started from a specific WPSS order to that order.
     * A record can be bound once; a different order cannot take it over.
     */
    public static function bind_wpss_order(string $refund_reference, string $environment, string $transaction_id, int $order_id): bool {
        global $wpdb;
        if ($order_id <= 0 || '' === $transaction_id) {
            return false;
        }
        $table = self::table();
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET wpss_order_id = %d, updated_at = %s
             WHERE refund_reference = %s AND environment = %s
             AND transaction_id = %s AND (wpss_order_id = 0 OR wpss_order_id = %d)",
            $order_id,
            current_time('mysql', true),
            $refund_reference,
            $environment,
            $transaction_id,
            $order_id
        ));
        if (false === $updated) {
            return false;
        }
        $row = self::find_by_reference($refund_reference, $environment);
        return is_array($row)
            && (int)($row['wpss_order_id'] ?? 0) === $order_id
            && (string)($row['transaction_id'] ?? '') === $transaction_id;
    }

    public static function update(string $refund_reference, string $environment, string $status, string $paystack_refund_id = '', bool $allow_retrying_reset = false): bool {
        global $wpdb;
        $table = self::table();
        $status = sanitize_key($status);
        $now = current_time('mysql', true);
        $sql = "UPDATE {$table}
                SET status = %s,
                    paystack_refund_id = IF(%s = '', paystack_refund_id, %s),
                    updated_at = %s
                WHERE refund_reference = %s AND environment = %s";
        $args = array($status, $paystack_refund_id, sanitize_text_field($paystack_refund_id), $now, $refund_reference, $environment);
        // A completed refund is terminal: no later event, including a delayed
        // failed event, may downgrade it. A processed event remains authoritative
        // and may resolve an earlier failed state after a valid Paystack retry.
        if ('processed' !== $status) {
            $sql .= " AND status <> 'processed'";
            if ('failed' !== $status) {
                $sql .= " AND status <> 'failed'";
            }
        }
        // A delayed needs-attention webhook from before an admin retry must
        // not reopen the same attempt while its retry outcome is being checked.
        if ('needs-attention' === $status && !$allow_retrying_reset) {
            $sql .= " AND status <> 'retrying'";
        }
        $result = $wpdb->query($wpdb->prepare($sql, $args));
        return false !== $result && (int)$result > 0;
    }

    /**
     * Read-only strict event lookup used to obtain the transaction lock key.
     * An explicit merchant reference is authoritative; supplied Paystack IDs
     * must agree; identifier-free events must match exactly one attempt.
     */
    public static function find_for_event_identifiers(string $transaction_reference, int $amount_minor, string $environment, string $event_reference = '', string $paystack_refund_id = ''): array|false|null {
        global $wpdb;
        $table = self::table();
        $row = null;

        if ('' !== $event_reference) {
            $query = "SELECT * FROM {$table}
                      WHERE refund_reference = %s AND transaction_reference = %s
                      AND amount_minor = %d AND environment = %s";
            $args = array($event_reference, $transaction_reference, $amount_minor, $environment);
            if ('' !== $paystack_refund_id) {
                $query .= " AND (paystack_refund_id = %s OR paystack_refund_id = '')";
                $args[] = $paystack_refund_id;
            }
            $query .= " LIMIT 1";
            $row = $wpdb->get_row($wpdb->prepare($query, $args), ARRAY_A);
        } elseif ('' !== $paystack_refund_id) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE paystack_refund_id = %s AND transaction_reference = %s
                 AND amount_minor = %d AND environment = %s LIMIT 1",
                $paystack_refund_id, $transaction_reference, $amount_minor, $environment
            ), ARRAY_A);
        } else {
            $row = self::find_for_event($transaction_reference, $amount_minor, $environment);
        }

        if (false === $row || !empty($wpdb->last_error)) {
            return false;
        }
        return is_array($row) ? $row : null;
    }

    public static function update_for_event(string $transaction_reference, int $amount_minor, string $environment, string $status, string $event_reference = '', string $paystack_refund_id = ''): ?array {
        global $wpdb;
        $table = self::table();
        $row = self::find_for_event_identifiers(
            $transaction_reference, $amount_minor, $environment, $event_reference, $paystack_refund_id
        );
        if (!is_array($row)) {
            return null;
        }

        $reference = (string)$row['refund_reference'];
        $updated = self::update($reference, $environment, $status, $paystack_refund_id);

        // Always verify persisted state. A zero-row UPDATE is not success by
        // itself: it may mean a terminal-state guard, an idempotent repeat, or
        // a failed/no-op write. Accept only an already-persisted target or a
        // terminal state that must not be downgraded by this older event.
        $persisted = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE refund_reference = %s AND environment = %s LIMIT 1",
            $reference,
            $environment
        ), ARRAY_A);
        if (!is_array($persisted)
            || (string)$persisted['transaction_reference'] !== $transaction_reference
            || (int)$persisted['amount_minor'] !== $amount_minor) {
            return null;
        }

        $persisted_status = (string)($persisted['status'] ?? '');
        $safe_noop = $persisted_status === $status
            || ('processed' === $persisted_status && 'processed' !== $status)
            || ('failed' === $persisted_status && 'processed' !== $status);
        if (!$updated && !$safe_noop) {
            return null;
        }
        return $persisted;
    }
}
