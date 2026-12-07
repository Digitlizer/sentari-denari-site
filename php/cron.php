<?php
/**
 * Hourly job: 48-hour reminders for links not yet downloaded, expiry marking, and log retention
 * (download events 12 months; orders and acceptance records are kept 7 years).
 * Run by Hostinger cron:  php /home/u180289691/domains/<domain>/public_html/php/cron.php
 * Refuses to run from the web.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';

$names = catalog();
$soon = gmdate('Y-m-d\TH:i:s\Z', time() + 48 * 3600);
$st = db()->prepare("SELECT l.*, o.email, o.paddle_txn FROM links l JOIN orders o ON o.id=l.order_id
  WHERE l.status='active' AND l.downloaded_at IS NULL AND l.reminder_at IS NULL AND l.expires_at <= ? AND l.expires_at > ?");
$st->execute([$soon, now()]);
$n = 0;
foreach ($st->fetchAll() as $l) {
    $name = $names[$l['sku']] ?? $l['sku'];
    send_mail($l['email'], 'Reminder: your Sentari download link expires soon',
        "Hello,\n\nWe noticed you have not downloaded $name yet (order {$l['paddle_txn']}). Your link expires on " . fmt_time($l['expires_at']) . ".\n\n"
        . "Please use the download link in your original order email. If you cannot find it or the link does not work, contact hello@sentariconsulting.com with your order number and we will send a replacement.");
    db()->prepare('UPDATE links SET reminder_at=? WHERE id=?')->execute([now(), $l['id']]);
    log_event('reminder_sent', (int)$l['order_id'], (int)$l['id']);
    $n++;
}
$exp = db()->prepare("UPDATE links SET status='expired' WHERE status='active' AND downloaded_at IS NULL AND expires_at <= ?");
$exp->execute([now()]);
$old = db()->prepare("DELETE FROM events WHERE type LIKE 'download_%' AND at < ?");
$old->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 365 * 86400)]);
db()->prepare('DELETE FROM webhook_seen WHERE at < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 90 * 86400)]);
echo now() . " reminders=$n expired=" . $exp->rowCount() . " purged_download_events=" . $old->rowCount() . "\n";
