<?php
/**
 * Confirmation page support: returns the download links for a Paddle transaction for 2 hours
 * after the order is created. The transaction ID comes from Paddle checkout in the buyer's browser.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';
$txn = (string)($_GET['txn'] ?? '');
if (!preg_match('/^txn_[a-z0-9]{20,40}$/', $txn)) json_out(['ok' => false], 400);
$st = db()->prepare('SELECT * FROM orders WHERE paddle_txn=?'); $st->execute([$txn]);
$order = $st->fetch();
if (!$order) json_out(['ok' => true, 'ready' => false]);              // webhook not received yet
if (strtotime($order['created_at']) < time() - 7200) json_out(['ok' => true, 'ready' => true, 'expired_view' => true, 'links' => []]);
$ls = db()->prepare("SELECT * FROM links WHERE order_id=? AND kind='purchase' AND status='active' ORDER BY id");
$ls->execute([$order['id']]);
$out = [];
foreach ($ls->fetchAll() as $l) {
    $out[] = ['name' => catalog()[$l['sku']] ?? $l['sku'], 'url' => link_url(link_token((int)$l['id'], $l['issued_at'])), 'expires' => fmt_time($l['expires_at'])];
}
json_out(['ok' => true, 'ready' => true, 'links' => $out]);
