<?php
/**
 * Static contract checks for the Flutterwave V4 gateway.
 */
$gateway_path = __DIR__ . '/../includes/class-gabata-flutterwave-v4-gateway.php';
$bootstrap_path = __DIR__ . '/../gabata-wpss-extension.php';
$gateway = file_get_contents($gateway_path);
$bootstrap = file_get_contents($bootstrap_path);
if (!is_string($gateway) || !is_string($bootstrap)) {
    throw new RuntimeException('Flutterwave V4 gateway or bootstrap file could not be read.');
}
$required = array(
    'idp.flutterwave.com/realms/flutterwave/protocol/openid-connect/token',
    'grant_type' => 'grant_type',
    'client_id',
    'client_secret',
    'https://developersandbox-api.flutterwave.com/',
    'https://f4bexperience.flutterwave.com/',
    'orchestration/direct-charges',
    'X-Idempotency-Key',
    'charges/',
    'refunds',
    'HTTP_FLUTTERWAVE_SIGNATURE',
    "hash_hmac('sha256'",
    'base64_encode',
    'settle_from_metadata',
    'FlutterwaveRefundStore::acquire_transaction_lock',\n    'FlutterwaveRefundStore::find_unbound_attempt',\n    'HTTP_FLUTTERWAVE_SIGNATURE',\n    'webhook_secret_hash',
);
foreach ($required as $needle) {
    if (strpos($gateway, $needle) === false) {
        throw new RuntimeException('Flutterwave V4 contract is missing: ' . $needle);
    }
}
foreach (array('/v3/', 'transactions/', 'HTTP_VERIF_HASH', 'verif-hash') as $forbidden) {
    if (false !== strpos($gateway, $forbidden)) {
        throw new RuntimeException('V3-only implementation detail found in V4 gateway: ' . $forbidden);
    }
}
if (strpos($bootstrap, 'class-gabata-flutterwave-v4-gateway.php') === false
    || strpos($bootstrap, "\$gateways['flutterwave'] = \$flutterwave;") === false) {
    throw new RuntimeException('Flutterwave V4 gateway is not registered through the WPSS gateway filter.');
}
echo "PASS: Flutterwave V4 OAuth, environment routing, hosted orchestration, idempotency, verification, webhook signature, and refund contract.\n";
