<?php
/**
 * SENTARI | denari delivery service: shared helpers.
 *
 * Everything sensitive lives OUTSIDE public_html in  <domain folder>/private/ :
 *   private/config.php   secrets and product map (create once in File Manager, see config.sample.php)
 *   private/store.sqlite orders, download links and event log (created automatically)
 *   private/files/       one ZIP per SKU, e.g. tk-risk.zip, bundle-all.zip
 */
declare(strict_types=1);

const PRIVATE_DIR = __DIR__ . '/../../private';

function cfg(?string $key = null) {
    static $c = null;
    if ($c === null) {
        $f = PRIVATE_DIR . '/config.php';
        $c = is_file($f) ? (require $f) : [];
    }
    return $key === null ? $c : ($c[$key] ?? null);
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(PRIVATE_DIR)) @mkdir(PRIVATE_DIR, 0750, true);
    $pdo = new PDO('sqlite:' . PRIVATE_DIR . '/store.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
    $pdo->exec("
      CREATE TABLE IF NOT EXISTS orders (
        id INTEGER PRIMARY KEY, paddle_txn TEXT UNIQUE NOT NULL, email TEXT NOT NULL, name TEXT,
        acceptance_id TEXT, policy_versions TEXT, environment TEXT, status TEXT NOT NULL DEFAULT 'paid',
        created_at TEXT NOT NULL, refunded_at TEXT);
      CREATE TABLE IF NOT EXISTS links (
        id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders(id), sku TEXT NOT NULL,
        token_hash TEXT UNIQUE NOT NULL, kind TEXT NOT NULL DEFAULT 'purchase', reason TEXT,
        issued_at TEXT NOT NULL, expires_at TEXT NOT NULL, downloaded_at TEXT, attempts INTEGER NOT NULL DEFAULT 0, reminder_at TEXT,
        status TEXT NOT NULL DEFAULT 'active');
      CREATE TABLE IF NOT EXISTS events (
        id INTEGER PRIMARY KEY, at TEXT NOT NULL, type TEXT NOT NULL, order_id INTEGER, link_id INTEGER, detail TEXT);
      CREATE TABLE IF NOT EXISTS webhook_seen (event_id TEXT PRIMARY KEY, at TEXT NOT NULL);
    ");
    return $pdo;
}

function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function plus_days(int $d): string { return gmdate('Y-m-d\TH:i:s\Z', time() + $d * 86400); }

function log_event(string $type, ?int $orderId = null, ?int $linkId = null, string $detail = ''): void {
    db()->prepare('INSERT INTO events (at,type,order_id,link_id,detail) VALUES (?,?,?,?,?)')
        ->execute([now(), $type, $orderId, $linkId, mb_substr($detail, 0, 2000)]);
}

/** Product catalog: SKU => [name, zip file]. Paddle price IDs map to SKUs in config.php. */
function catalog(): array {
    return [
        'tk-committee'    => 'Compliance Committee Governance Package',
        'tk-workplan'     => 'Annual Compliance Work Plan Toolkit',
        'tk-cap'          => 'Corrective Action Management Toolkit',
        'tk-risk'         => 'Compliance Risk Assessment Toolkit',
        'tk-audit'        => 'Audit and Monitoring Toolkit',
        'tk-training'     => 'Training and Communication Toolkit',
        'tk-hipaa'        => 'HIPAA Privacy and Security Toolkit',
        'tk-cyber'        => 'Cybersecurity Toolkit',
        'bundle-complete' => 'Complete Compliance Program (Toolkits 1 to 6)',
        'bundle-all'      => 'All-Access Bundle (Toolkits 1 to 8)',
    ];
}
function sku_file(string $sku): string { return PRIVATE_DIR . '/files/' . $sku . '.zip'; }

/** Link tokens are derived from a server secret, so the confirmation page can show the same link
 *  without storing it. Only the SHA-256 hash of the token is stored. */
function link_token(int $linkId, string $issuedAt): string {
    $secret = (string)(cfg('link_secret') ?: cfg('admin_key'));
    if (strlen($secret) < 16) throw new RuntimeException('link_secret missing in config.php');
    return rtrim(strtr(base64_encode(hash_hmac('sha256', "link:$linkId:$issuedAt", $secret, true)), '+/', '-_'), '=');
}

/** Issue a new 7-day link. Returns the raw token. */
function issue_link(int $orderId, string $sku, string $kind = 'purchase', string $reason = ''): string {
    $days = (int)(cfg('link_days') ?? 7);
    $issued = now();
    db()->prepare('INSERT INTO links (order_id,sku,token_hash,kind,reason,issued_at,expires_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$orderId, $sku, 'pending-' . bin2hex(random_bytes(8)), $kind, $reason, $issued, plus_days($days)]);
    $id = (int)db()->lastInsertId();
    $token = link_token($id, $issued);
    db()->prepare('UPDATE links SET token_hash=? WHERE id=?')->execute([hash('sha256', $token), $id]);
    log_event('link_issued', $orderId, $id, "$sku $kind $reason");
    return $token;
}

function site_url(): string { return rtrim((string)(cfg('site_url') ?? 'https://sentariconsulting.com'), '/'); }
function link_url(string $token): string { return site_url() . '/php/download.php?t=' . $token; }

function fmt_time(string $iso): string {
    $t = new DateTime($iso);
    $t->setTimezone(new DateTimeZone('America/Los_Angeles'));
    return $t->format('F j, Y \a\t g:i A T');
}

const FOOTER_TEXT = "\n\nPlease do not send protected health information (PHI) to Sentari.\n\nSentari Consulting LLC\n9100 Wilshire Blvd, Ste 333 #245, Beverly Hills, CA 90212\nhello@sentariconsulting.com\n\nOur order process is conducted by our online reseller Paddle.com. Paddle.com is the Merchant of Record for all our orders.\nTerms of Sale: %s/terms-of-sale.html | Refund Policy: %s/refund-policy.html | Toolkit License Terms: %s/license-terms.html | No-PHI Policy: %s/no-phi-policy.html\nBilling help and refunds: https://paddle.net\n";

/** Send a plain-text email. In local test mode (config 'mail_log' => true) it is written to private/mail.log instead. */
function send_mail(string $to, string $subject, string $body): bool {
    $u = site_url();
    $body .= sprintf(FOOTER_TEXT, $u, $u, $u, $u);
    if (cfg('mail_log')) {
        file_put_contents(PRIVATE_DIR . '/mail.log', "=== " . now() . "\nTo: $to\nSubject: $subject\n\n$body\n", FILE_APPEND);
        return true;
    }
    $from = (string)(cfg('mail_from') ?? 'orders@sentariconsulting.com');
    $headers = "From: Sentari <$from>\r\nReply-To: hello@sentariconsulting.com\r\nContent-Type: text/plain; charset=UTF-8";
    return @mail($to, $subject, $body, $headers, '-f' . $from);
}

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}
