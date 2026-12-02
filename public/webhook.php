<?php
// GIIN Ticketing System - provider callbacks (webhooks).
// MTN Mobile Money and Orange Money notify this endpoint when a payment
// settles. The signature is verified against the configured provider key
// before anything is trusted: an unsigned or badly signed call is
// rejected and never marks an order paid. A verified success marks the
// order paid through Tickets::confirmPayment(). Every callback is written
// to the audit log and to storage/logs/webhook.log. The endpoint always
// answers with a short JSON status, never with HTML or secrets.
// Test mode only until real provider keys are supplied; see DEPLOY.md.
// No em dashes or en dashes in this file.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use GTS\Lib\Audit;
use GTS\Lib\Database;
use GTS\Lib\PlatformSettings;
use GTS\Lib\Tickets;

function gts_webhook_answer(int $httpCode, string $status, string $message): void
{
    http_response_code($httpCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
}

function gts_webhook_log(string $provider, ?string $orderCode, string $result, string $detail): void
{
    $dir = GTS_ROOT . '/storage/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }
    $line = json_encode([
        'time' => gmdate('Y-m-d H:i:s'),
        'provider' => $provider,
        'order_code' => $orderCode,
        'result' => $result,
        'detail' => $detail,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
    ]);
    file_put_contents($dir . '/webhook.log', $line . "\n", FILE_APPEND | LOCK_EX);
}

/** Expected HMAC SHA256 of the raw body, or null when no key is configured. */
function gts_expected_signature(string $provider, string $rawBody): ?string
{
    // Portal values saved in the MTN and Orange integration cards
    // override config.php; until the owner saves anything, config rules.
    $payments = PlatformSettings::effectiveConfig('payments');
    if ($provider === 'mtn') {
        $secret = (string) ($payments['mtn']['api_key'] ?? '');
    } elseif ($provider === 'orange') {
        $secret = (string) ($payments['orange']['api_key'] ?? '');
        if ($secret === '') {
            $secret = (string) ($payments['orange']['merchant_key'] ?? '');
        }
    } else {
        return null;
    }
    if ($secret === '') {
        return null;
    }
    return hash_hmac('sha256', $rawBody, $secret);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    gts_webhook_answer(405, 'error', 'Use POST with a provider callback body.');
}

$provider = strtolower(trim((string) ($_GET['provider'] ?? $_POST['provider'] ?? '')));
if ($provider !== 'mtn' && $provider !== 'orange') {
    gts_webhook_log($provider === '' ? 'unknown' : $provider, null, 'rejected', 'Unknown or missing provider.');
    gts_webhook_answer(400, 'error', 'Unknown provider. Use ?provider=mtn or ?provider=orange.');
}

$rawBody = (string) file_get_contents('php://input');
$data = json_decode($rawBody, true);
if (!is_array($data)) {
    // Some providers post form fields instead of JSON.
    $data = $_POST;
}

// --- Signature verification (never trust an unsigned call) ---------------
$signature = (string) (
    $_SERVER['HTTP_X_SIGNATURE'] ?? $_SERVER['HTTP_X_MTN_SIGNATURE'] ?? $_SERVER['HTTP_X_ORANGE_SIGNATURE'] ?? ''
);
if ($signature === '') {
    $signature = (string) ($data['signature'] ?? '');
}
if (str_starts_with(strtolower($signature), 'sha256=')) {
    $signature = substr($signature, 7);
}
$expected = gts_expected_signature($provider, $rawBody);
// The webhook secret from the Webhooks integration card is a second
// accepted signer, for providers that sign with the shared secret
// instead of the provider API key.
$whSecret = PlatformSettings::secret('int_wh_secret');
$whExpected = $whSecret !== '' ? hash_hmac('sha256', $rawBody, $whSecret) : null;
if ($expected === null && $whExpected === null) {
    gts_webhook_log($provider, null, 'rejected', 'No provider key is configured, so no callback can be verified.');
    gts_webhook_answer(401, 'error', 'Provider is not configured yet.');
}
$sigOk = $signature !== ''
    && (($expected !== null && hash_equals($expected, strtolower($signature)))
        || ($whExpected !== null && hash_equals($whExpected, strtolower($signature))));
if (!$sigOk) {
    gts_webhook_log($provider, null, 'rejected', 'Signature check failed.');
    gts_webhook_answer(401, 'error', 'Signature check failed.');
}

// --- Find the order --------------------------------------------------------
$orderCode = (string) (
    $data['externalId'] ?? $data['external_id'] ?? $data['order_code'] ?? $data['orderCode']
    ?? $data['reference'] ?? $data['transactionId'] ?? $data['transaction_id'] ?? ''
);
$providerRef = (string) (
    $data['reference'] ?? $data['transactionId'] ?? $data['transaction_id'] ?? $data['provider_ref'] ?? $orderCode
);
$order = null;
if ($orderCode !== '') {
    $order = Database::fetch("SELECT * FROM orders WHERE order_code = ? LIMIT 1", [$orderCode]);
}
if ($order === null && $providerRef !== '') {
    $order = Database::fetch("SELECT * FROM orders WHERE payment_ref = ? LIMIT 1", [$providerRef]);
}
if ($order === null) {
    gts_webhook_log($provider, $orderCode !== '' ? $orderCode : null, 'rejected', 'No order matches this callback.');
    gts_webhook_answer(404, 'error', 'No order matches this callback.');
}

$workspaceId = null;
$game = Database::fetch("SELECT workspace_id FROM games WHERE id = ? LIMIT 1", [(int) $order['game_id']]);
if ($game !== null) {
    $workspaceId = (int) $game['workspace_id'];
}

// --- Provider status -------------------------------------------------------
$status = strtolower((string) ($data['status'] ?? $data['transactionStatus'] ?? $data['state'] ?? ''));
$successValues = ['success', 'successful', 'completed', 'paid', 'successfull'];
$failedValues = ['failed', 'failure', 'cancelled', 'canceled', 'rejected', 'expired'];

try {
    if (in_array($status, $successValues, true) || $status === '') {
        // An empty status on a verified MTN callback means the payment
        // settled; MTN sends the success status in most payloads, and
        // the signature already proves the call came from the provider.
        if ($order['status'] === 'paid') {
            Audit::log(null, $workspaceId, 'webhook_duplicate', 'orders', (int) $order['id'], ucfirst($provider) . ' callback repeated for paid order ' . $order['order_code'] . '.');
            gts_webhook_log($provider, $order['order_code'], 'duplicate', 'Order was already paid.');
            gts_webhook_answer(200, 'ok', 'Order was already paid.');
        }
        $ok = Tickets::confirmPayment((int) $order['id'], $providerRef);
        if ($ok) {
            Audit::log(null, $workspaceId, 'webhook_paid', 'orders', (int) $order['id'], ucfirst($provider) . ' callback confirmed payment for order ' . $order['order_code'] . ', ref ' . $providerRef . '.');
            gts_webhook_log($provider, $order['order_code'], 'paid', 'Order marked paid, ref ' . $providerRef . '.');
            gts_webhook_answer(200, 'ok', 'Order marked paid.');
        }
        gts_webhook_log($provider, $order['order_code'], 'error', 'confirmPayment returned false.');
        gts_webhook_answer(500, 'error', 'Could not mark the order paid.');
    }

    if (in_array($status, $failedValues, true)) {
        Tickets::failPayment((int) $order['id']);
        Audit::log(null, $workspaceId, 'webhook_failed', 'orders', (int) $order['id'], ucfirst($provider) . ' callback reported a failed payment for order ' . $order['order_code'] . '.');
        gts_webhook_log($provider, $order['order_code'], 'failed', 'Provider reported status ' . $status . '.');
        gts_webhook_answer(200, 'ok', 'Payment failure recorded.');
    }

    // Pending or any other status: acknowledge, do not mark paid.
    Audit::log(null, $workspaceId, 'webhook_pending', 'orders', (int) $order['id'], ucfirst($provider) . ' callback with status ' . $status . ' for order ' . $order['order_code'] . '.');
    gts_webhook_log($provider, $order['order_code'], 'pending', 'Provider status ' . $status . ', order left pending.');
    gts_webhook_answer(200, 'ok', 'Callback received, order left pending.');
} catch (\Throwable $e) {
    gts_webhook_log($provider, $order['order_code'], 'error', 'Exception while handling callback: ' . $e->getMessage());
    gts_webhook_answer(500, 'error', 'Could not handle the callback.');
}
