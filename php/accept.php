<?php
/**
 * SENTARI | denari pre-checkout acknowledgment recorder.
 * Records which policy versions the buyer accepted, the checkboxes, the product and the time,
 * and returns an acceptance ID that is passed to Paddle checkout as custom data. The Paddle
 * webhook later links this ID to the transaction ID, giving the acceptance record per order.
 * Log file lives OUTSIDE public_html and is kept 7 years (approved retention schedule).
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false]); exit; }

$SKUS = ['tk-committee', 'tk-workplan', 'tk-cap', 'tk-risk', 'tk-audit', 'tk-training', 'tk-hipaa', 'tk-cyber', 'bundle-complete', 'bundle-all'];
$REQUIRED = ['ack_digital', 'ack_withdrawal', 'ack_phi_1', 'ack_phi_2', 'ack_phi_3'];

$sku = (string)($_POST['sku'] ?? '');
$versions = preg_replace('/[^a-z0-9.\-|]/i', '', (string)($_POST['policy_versions'] ?? ''));
if (!in_array($sku, $SKUS, true) || $versions === '') { http_response_code(400); echo json_encode(['ok' => false]); exit; }
foreach ($REQUIRED as $k) {
    if (($_POST[$k] ?? '') !== 'yes') { http_response_code(422); echo json_encode(['ok' => false]); exit; }
}

$id = 'acc_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(6));
$dir = dirname(__DIR__, 2) . '/private';
if (!is_dir($dir)) @mkdir($dir, 0750, true);
$fh = @fopen("$dir/acceptance_log.csv", 'a');
if (!$fh) { http_response_code(500); echo json_encode(['ok' => false]); exit; }
fputcsv($fh, [$id, gmdate('c'), $sku, $versions, implode(';', $REQUIRED), hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . 'sentari'), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]);
fclose($fh);
echo json_encode(['ok' => true, 'acceptance_id' => $id]);
