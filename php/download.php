<?php
/**
 * Secure download. GET shows a confirmation page (email security scanners and link previews only
 * do GET, so they never use up the download). Pressing the button POSTs and streams the ZIP.
 * The server can only confirm the file was handed to the network, not that the buyer's browser saved it.
 * So the first complete transfer marks the link used, and a short retry window (default 2 hours,
 * up to 3 transfers) lets a buyer whose download failed try again without contacting support.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$token = (string)($_REQUEST['t'] ?? '');
$link = null;
if (preg_match('/^[A-Za-z0-9_-]{40,50}$/', $token)) {
    $st = db()->prepare('SELECT l.*, o.paddle_txn, o.status AS order_status FROM links l JOIN orders o ON o.id = l.order_id WHERE l.token_hash = ?');
    $st->execute([hash('sha256', $token)]);
    $link = $st->fetch() ?: null;
}

function retry_allowed(array $l): bool {
    $window = (int)(cfg('retry_window_minutes') ?? 120) * 60;
    return strtotime($l['downloaded_at']) > time() - $window && (int)$l['attempts'] < (int)(cfg('max_transfers') ?? 3);
}

function page(string $title, string $html): void {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . htmlspecialchars($title) . ' | Sentari</title>'
       . '<link rel="stylesheet" href="/css/denari.css"></head><body><main id="main"><section class="page-hero"><div class="container" style="max-width:760px">'
       . '<img src="/images/logo.png" alt="Sentari Consulting" style="height:56px;width:auto;margin-bottom:24px">' . $html
       . '<p class="form-note" style="margin-top:24px">Need help? Email <a href="mailto:hello@sentariconsulting.com">hello@sentariconsulting.com</a> with your order number. Do not send PHI.</p>'
       . '</div></section></main></body></html>';
    exit;
}

$problem = null;
if (!$link) $problem = 'This download link is not valid.';
elseif ($link['order_status'] === 'refunded' || $link['status'] === 'revoked') $problem = 'Download access for this order has been removed.';
elseif ($link['status'] === 'replaced') $problem = 'This link was replaced by a newer link. Please use the latest link we sent you.';
elseif ($link['downloaded_at'] && !retry_allowed($link)) $problem = 'This link has already been used for its one download.';
elseif (strtotime($link['expires_at']) < time()) $problem = 'This link has expired.';

if ($problem) {
    if ($link) log_event('download_refused', (int)$link['order_id'], (int)$link['id'], $problem);
    http_response_code(410);
    page('Download unavailable', '<h1>Download unavailable</h1><p class="lede">' . $problem . ' If you need a replacement link, contact Sentari Customer Support with your order confirmation number.</p>');
}

$name = catalog()[$link['sku']] ?? $link['sku'];
$file = sku_file($link['sku']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $t = htmlspecialchars($token);
    page('Your download', '<span class="eyebrow">Order ' . htmlspecialchars($link['paddle_txn']) . '</span><h1>' . htmlspecialchars($name) . '</h1>'
        . '<p class="lede">Your purchase includes one successful download. This link is valid until ' . htmlspecialchars(fmt_time($link['expires_at'])) . '. Please save the file securely and keep a backup copy.</p>'
        . '<p>If your download is interrupted, you can try again with this link for up to two hours after it starts.</p>'
        . '<form method="post" style="margin-top:24px"><input type="hidden" name="t" value="' . $t . '"><button class="btn btn-primary" type="submit">Download now (ZIP)</button></form>'
        . '<p class="phi-inline" style="margin-top:20px"><strong>No PHI:</strong> do not enter, upload or send PHI, ePHI or identifiable patient information in these materials.</p>');
}

if (!is_file($file)) {
    log_event('download_file_missing', (int)$link['order_id'], (int)$link['id'], $link['sku']);
    send_mail('hello@sentariconsulting.com', '[Store] Missing download file', "The file for {$link['sku']} is missing (order {$link['paddle_txn']}).");
    http_response_code(503);
    page('Temporarily unavailable', '<h1>Temporarily unavailable</h1><p class="lede">We could not prepare your file. Our team has been notified. Your link has not been used, so you can try again later.</p>');
}

// Stream the file and count the download only if every byte was sent
ignore_user_abort(true);
@set_time_limit(0);
while (ob_get_level()) ob_end_clean();
$size = filesize($file);
header('Content-Type: application/zip');
header('Content-Length: ' . $size);
header('Content-Disposition: attachment; filename="' . $link['sku'] . '.zip"');
db()->prepare('UPDATE links SET attempts = attempts + 1 WHERE id=?')->execute([$link['id']]);
log_event('download_started', (int)$link['order_id'], (int)$link['id'], 'attempt ' . ((int)$link['attempts'] + 1) . ' ' . ($_SERVER['REMOTE_ADDR'] ?? ''));
$fh = fopen($file, 'rb');
$sent = 0;
while (!feof($fh)) {
    $chunk = fread($fh, 1 << 16);
    echo $chunk; flush();
    $sent += strlen($chunk);
    if (connection_aborted()) break;
}
fclose($fh);
if ($sent === $size && !connection_aborted()) {
    db()->prepare("UPDATE links SET downloaded_at=COALESCE(downloaded_at, ?), status='used' WHERE id=?")->execute([now(), $link['id']]);
    log_event('download_completed', (int)$link['order_id'], (int)$link['id'], "$sent bytes");
} else {
    log_event('download_interrupted', (int)$link['order_id'], (int)$link['id'], "$sent of $size bytes");
}
