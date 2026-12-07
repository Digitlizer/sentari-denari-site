<?php
/**
 * Paddle Billing webhook: creates the order and emails download links after payment,
 * and removes download access after a refund.
 * Paddle > Developer tools > Notifications: point a destination at /php/paddle-webhook.php with
 * events transaction.completed, adjustment.created, adjustment.updated. Put its secret in config.php.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$raw = (string)file_get_contents('php://input');
$secret = (string)cfg('paddle_webhook_secret');
if ($secret === '') json_out(['error' => 'not configured'], 503);

// 1. Verify the Paddle-Signature header: ts=...;h1=HMAC-SHA256(ts:body)
$sig = $_SERVER['HTTP_PADDLE_SIGNATURE'] ?? '';
$parts = [];
foreach (explode(';', $sig) as $p) { [$k, $v] = array_pad(explode('=', $p, 2), 2, ''); $parts[$k][] = $v; }
$ts = $parts['ts'][0] ?? '';
$ok = false;
foreach ($parts['h1'] ?? [] as $h1) {
    if (hash_equals(hash_hmac('sha256', $ts . ':' . $raw, $secret), $h1)) $ok = true;
}
if (!$ok || !ctype_digit($ts) || abs(time() - (int)$ts) > 300) {
    log_event('webhook_rejected', null, null, 'bad signature or stale timestamp');
    json_out(['error' => 'invalid signature'], 401);
}

$evt = json_decode($raw, true);
$eventId = (string)($evt['event_id'] ?? '');
$type = (string)($evt['event_type'] ?? '');
$data = $evt['data'] ?? [];

// 2. Ignore repeats (Paddle retries until it gets a 200)
$seen = db()->prepare('INSERT OR IGNORE INTO webhook_seen (event_id, at) VALUES (?, ?)');
$seen->execute([$eventId, now()]);
if ($seen->rowCount() === 0) json_out(['ok' => true, 'duplicate' => true]);

function paddle_api(string $path): ?array {
    $key = (string)cfg('paddle_api_key');
    if ($key === '') return null;
    $base = (string)(cfg('paddle_api_base') ?: (cfg('paddle_environment') === 'live' ? 'https://api.paddle.com' : 'https://sandbox-api.paddle.com'));
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json']]);
    $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ($r && $code < 300) ? (json_decode((string)$r, true)['data'] ?? null) : null;
}

try {
    if ($type === 'transaction.completed') {
        $txn = (string)($data['id'] ?? '');
        $priceMap = (array)cfg('paddle_prices');          // price_id => sku
        $skus = [];
        foreach ($data['items'] ?? [] as $it) {
            $pid = $it['price']['id'] ?? ($it['price_id'] ?? '');
            if (isset($priceMap[$pid])) $skus[] = $priceMap[$pid];
        }
        $skus = array_values(array_unique($skus));
        if (!$skus) { log_event('order_no_known_items', null, null, $txn); json_out(['ok' => true]); }

        // transaction.completed has no email: fetch the customer from the Paddle API
        $cust = !empty($data['customer_id']) ? paddle_api('/customers/' . rawurlencode($data['customer_id'])) : null;
        $email = (string)($cust['email'] ?? '');
        $name = (string)($cust['name'] ?? '');
        $custom = (array)($data['custom_data'] ?? []);

        db()->prepare('INSERT OR IGNORE INTO orders (paddle_txn,email,name,acceptance_id,policy_versions,environment,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$txn, $email ?: 'unknown', $name, $custom['acceptance_id'] ?? null, $custom['policy_versions'] ?? null, (string)cfg('paddle_environment'), now()]);
        $order = db()->query('SELECT * FROM orders WHERE paddle_txn = ' . db()->quote($txn))->fetch();
        log_event('order_created', (int)$order['id'], null, "$txn " . implode(',', $skus) . ' acceptance=' . ($custom['acceptance_id'] ?? 'none'));

        $lines = [];
        $names = catalog();
        $expires = '';
        foreach ($skus as $sku) {
            $token = issue_link((int)$order['id'], $sku);
            $expires = plus_days((int)(cfg('link_days') ?? 7));
            $lines[] = "- {$names[$sku]}\n  " . link_url($token);
        }
        if ($email === '') {
            log_event('order_needs_manual_email', (int)$order['id'], null, 'no customer email from Paddle API');
            send_mail('hello@sentariconsulting.com', "[Store] Order $txn needs manual delivery", "No customer email was returned for transaction $txn. Issue replacement links from the admin page.");
            json_out(['ok' => true]);
        }
        $body = "Hello" . ($name ? " $name" : '') . ",\n\nThank you for your purchase. Your order reference is $txn.\n\n"
              . "Your download" . (count($lines) > 1 ? 's' : '') . ":\n" . implode("\n", $lines) . "\n\n"
              . "Your purchase includes one successful download. Your secure download link remains valid for seven calendar days from issuance, until " . fmt_time($expires) . ". "
              . "Please save your files securely and retain a backup copy. If you experience technical difficulties or require a replacement link, contact Sentari Customer Support at hello@sentariconsulting.com with your order confirmation number.\n\n"
              . "Your files include 12 months of complimentary updates and a copy of the Toolkit License Terms.\n\n"
              . "Do not enter, upload or send PHI, ePHI or identifiable patient information. Use fictional, non-identifiable aggregate or appropriately de-identified information only.";
        send_mail($email, 'Your denari download from Sentari', $body);
        log_event('delivery_email_sent', (int)$order['id'], null, $email);
    }

    if ($type === 'adjustment.created' || $type === 'adjustment.updated') {
        // A refund adjustment that Paddle has approved ends the license and removes download access
        if (($data['action'] ?? '') === 'refund' && ($data['status'] ?? '') === 'approved') {
            $txn = (string)($data['transaction_id'] ?? '');
            $order = db()->query('SELECT * FROM orders WHERE paddle_txn = ' . db()->quote($txn))->fetch();
            if ($order && $order['status'] !== 'refunded') {
                db()->prepare("UPDATE orders SET status='refunded', refunded_at=? WHERE id=?")->execute([now(), $order['id']]);
                db()->prepare("UPDATE links SET status='revoked' WHERE order_id=? AND status='active'")->execute([$order['id']]);
                log_event('refund_access_revoked', (int)$order['id'], null, $txn);
                send_mail($order['email'], 'Your Sentari refund and license', "Hello,\n\nYour refund for order $txn has been approved by Paddle. Under the Toolkit License Terms, your license for the refunded materials has ended. Please stop using and delete all copies of the refunded files, subject to applicable law. Download access for this order has been removed.");
            }
        }
    }
} catch (Throwable $e) {
    log_event('webhook_error', null, null, $type . ': ' . $e->getMessage());
    json_out(['error' => 'server error'], 500);   // Paddle will retry
}
json_out(['ok' => true]);
