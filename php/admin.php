<?php
/**
 * Owner tool: look up an order and issue a replacement link (after verifying the order).
 * Protected by the admin_key in config.php and HTTP basic auth over HTTPS.
 * Open /php/admin.php, user "sentari", password = admin_key.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$key = (string)cfg('admin_key');
if ($key === '' || strlen($key) < 16 || !hash_equals($key, (string)($_SERVER['PHP_AUTH_PW'] ?? '')) || ($_SERVER['PHP_AUTH_USER'] ?? '') !== 'sentari') {
    header('WWW-Authenticate: Basic realm="Sentari store admin"');
    http_response_code(401); echo 'Sign in required.'; exit;
}
$h = fn($s) => htmlspecialchars((string)$s);
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reissue') {
    $o = db()->prepare('SELECT * FROM orders WHERE paddle_txn=?'); $o->execute([$_POST['txn'] ?? '']); $order = $o->fetch();
    $sku = (string)($_POST['sku'] ?? ''); $reason = trim((string)($_POST['reason'] ?? ''));
    if (!$order) $msg = 'Order not found.';
    elseif ($order['status'] === 'refunded') $msg = 'Order was refunded. No new link issued.';
    elseif (!isset(catalog()[$sku]) || $reason === '') $msg = 'Choose a product and enter the reason.';
    else {
        db()->prepare("UPDATE links SET status='replaced' WHERE order_id=? AND sku=? AND status='active'")->execute([$order['id'], $sku]);
        $t = issue_link((int)$order['id'], $sku, 'replacement', $reason);
        send_mail($order['email'], 'Your replacement Sentari download link',
            "Hello,\n\nAs requested, here is a replacement download link for " . catalog()[$sku] . " (order {$order['paddle_txn']}):\n" . link_url($t)
            . "\n\nIt includes one successful download and stays valid for seven calendar days.");
        $msg = 'Replacement link emailed to ' . $order['email'] . '.';
    }
}
$q = trim((string)($_GET['q'] ?? ''));
echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Store admin</title><link rel="stylesheet" href="/css/denari.css"></head><body><main class="container" style="padding:32px 16px">';
echo '<h1>Store admin</h1>' . ($msg ? '<p class="notice notice-info">' . $h($msg) . '</p>' : '');
echo '<form method="get" style="margin:16px 0"><input type="text" name="q" value="' . $h($q) . '" placeholder="Order number or email" style="max-width:420px"> <button class="btn btn-primary">Find</button></form>';
if ($q !== '') {
    $st = db()->prepare('SELECT * FROM orders WHERE paddle_txn=? OR email=? ORDER BY id DESC LIMIT 20'); $st->execute([$q, $q]);
    foreach ($st->fetchAll() as $o) {
        echo '<div class="card" style="margin-bottom:16px"><h3>' . $h($o['paddle_txn']) . ' &middot; ' . $h($o['email']) . ' &middot; ' . $h($o['status']) . '</h3><p>Created ' . $h($o['created_at']) . ' &middot; acceptance ' . $h($o['acceptance_id']) . ' &middot; ' . $h($o['policy_versions']) . '</p><table class="compare" style="min-width:0"><tr><th>Product</th><th>Kind</th><th>Issued</th><th>Expires</th><th>Downloaded</th><th>Status</th></tr>';
        $ls = db()->prepare('SELECT * FROM links WHERE order_id=? ORDER BY id'); $ls->execute([$o['id']]);
        $skus = [];
        foreach ($ls->fetchAll() as $l) { $skus[$l['sku']] = 1; echo '<tr><td>' . $h($l['sku']) . '</td><td>' . $h($l['kind'] . ' ' . $l['reason']) . '</td><td>' . $h($l['issued_at']) . '</td><td>' . $h($l['expires_at']) . '</td><td>' . $h($l['downloaded_at'] ?: '-') . '</td><td>' . $h($l['status']) . '</td></tr>'; }
        echo '</table><form method="post" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="action" value="reissue"><input type="hidden" name="txn" value="' . $h($o['paddle_txn']) . '"><select name="sku" style="max-width:260px">';
        foreach (array_keys($skus) as $s) echo '<option value="' . $h($s) . '">' . $h(catalog()[$s] ?? $s) . '</option>';
        echo '</select><input type="text" name="reason" placeholder="Reason (e.g. link expired, verified by email)" style="max-width:360px" required><button class="btn btn-outline">Send replacement link</button></form></div>';
    }
}
echo '</main></body></html>';
