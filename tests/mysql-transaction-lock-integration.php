<?php
/**
 * Verify the production transaction-lock helper against two independent MySQL sessions.
 *
 * @package GABATA\WPSS\Tests
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-gabata-paystack-refund-store.php';


final class RuntimeLockWpdb {
    private mysqli $connection;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function prepare(string $query, ...$args): string {
        foreach ($args as $arg) {
            $query = preg_replace_callback('/%[sd]/', function ($match) use ($arg) {
                if ('%d' === $match[0]) {
                    return (string)(int)$arg;
                }
                return "'" . $this->connection->real_escape_string((string)$arg) . "'";
            }, $query, 1);
        }
        return $query;
    }

    public function get_var(string $query) {
        $result = $this->connection->query($query);
        if (false === $result) {
            throw new RuntimeException($this->connection->error);
        }
        $row = $result->fetch_row();
        $result->free();
        return $row[0] ?? null;
    }

    public function query(string $query) {
        $result = $this->connection->query($query);
        if (false === $result) {
            throw new RuntimeException($this->connection->error);
        }
        if ($result instanceof mysqli_result) {
            $result->free();
            return 1;
        }
        return $this->connection->affected_rows;
    }
}

function lock_assert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$user = getenv('MYSQL_USER') ?: 'root';
$password = getenv('MYSQL_PASSWORD') ?: 'root';
$database = getenv('MYSQL_DATABASE') ?: 'gabata_lock_test';
$port = (int)(getenv('MYSQL_PORT') ?: 3306);

$first = new mysqli($host, $user, $password, $database, $port);
$second = new mysqli($host, $user, $password, $database, $port);
$first->set_charset('utf8mb4');
$second->set_charset('utf8mb4');

try {
    $GLOBALS['wpdb'] = new RuntimeLockWpdb($first);
    lock_assert(
        \GABATA\WPSS\Gateways\PaystackRefundStore::acquire_transaction_lock('70000012', 'test'),
        'First independent MySQL connection should acquire the transaction lock.'
    );

    // WPSS can call back into the gateway while the outer GABATA settlement
    // lock is held. MySQL 8 permits the same connection to acquire the same
    // named lock recursively; one release must leave the outer hold intact.
    $GLOBALS['wpdb'] = new RuntimeLockWpdb($first);
    lock_assert(
        \GABATA\WPSS\Gateways\PaystackRefundStore::acquire_transaction_lock('70000012', 'test'),
        'The owning connection should be able to reacquire its own transaction lock recursively.'
    );
    \GABATA\WPSS\Gateways\PaystackRefundStore::release_transaction_lock('70000012', 'test');

    $GLOBALS['wpdb'] = new RuntimeLockWpdb($second);
    lock_assert(
        !\GABATA\WPSS\Gateways\PaystackRefundStore::acquire_transaction_lock('70000012', 'test'),
        'Second independent MySQL connection must remain blocked while the first connection retains its outer lock.'
    );

    $GLOBALS['wpdb'] = new RuntimeLockWpdb($first);
    \GABATA\WPSS\Gateways\PaystackRefundStore::release_transaction_lock('70000012', 'test');

    $GLOBALS['wpdb'] = new RuntimeLockWpdb($second);
    lock_assert(
        \GABATA\WPSS\Gateways\PaystackRefundStore::acquire_transaction_lock('70000012', 'test'),
        'Second connection should acquire the lock after the first connection releases it.'
    );
    \GABATA\WPSS\Gateways\PaystackRefundStore::release_transaction_lock('70000012', 'test');

    $GLOBALS['wpdb'] = new RuntimeLockWpdb($first);
    lock_assert(
        \GABATA\WPSS\Gateways\PaystackRefundStore::acquire_transaction_lock('70000012', 'test'),
        'Test-environment lock should be available.'
    );
    $GLOBALS['wpdb'] = new RuntimeLockWpdb($second);
    lock_assert(
        \GABATA\WPSS\Gateways\PaystackRefundStore::acquire_transaction_lock('70000012', 'live'),
        'Live and test environments must use independent lock names.'
    );

    $GLOBALS['wpdb'] = new RuntimeLockWpdb($first);
    \GABATA\WPSS\Gateways\PaystackRefundStore::release_transaction_lock('70000012', 'test');
    $GLOBALS['wpdb'] = new RuntimeLockWpdb($second);
    \GABATA\WPSS\Gateways\PaystackRefundStore::release_transaction_lock('70000012', 'live');

    echo "PASS: production transaction-lock helper serializes two independent MySQL sessions and isolates environments.\\n";
} finally {
    $first->close();
    $second->close();
}
