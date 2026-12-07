<?php
/**
 * SENTARI | denari form handler (contact, consultation, demo, interest lists, free guide).
 * Sends the request to hello@ and, for the guide, emails the guide link to the requester.
 * Optional newsletter consent is recorded and, if MailerLite is configured, the person is
 * added to the Newsletter group (double opt-in stays on in MailerLite).
 *
 * Config lives OUTSIDE public_html: /home/u180289691/domains/sentariconsulting.com/private/config.php
 *   <?php return ['mailerlite_key' => '...', 'newsletter_group' => '...', 'guide_url' => 'https://sentariconsulting.com/downloads/essential-guide.pdf'];
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

const TO_EMAIL   = 'hello@sentariconsulting.com';
const FROM_EMAIL = 'forms@sentariconsulting.com';
$PRIVATE = dirname(__DIR__, 2) . '/private';
$CONFIG  = is_file("$PRIVATE/config.php") ? (require "$PRIVATE/config.php") : [];

function out(bool $ok, string $msg, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'message' => $msg]);
    exit;
}
function clean(string $k, int $max = 200): string {
    $v = trim((string)($_POST[$k] ?? ''));
    $v = str_replace(["\r", "\n"], ' ', $v);
    return mb_substr(strip_tags($v), 0, $max);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(false, 'Method not allowed.', 405);
if (!empty($_POST['website'])) out(true, 'Thank you.');                 // honeypot: silently accept bots

// simple rate limit: 5 submissions per IP per 10 minutes
$ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . 'sentari');
$rlFile = sys_get_temp_dir() . "/sentari_rl_$ipHash";
$hits = array_filter(is_file($rlFile) ? (array)json_decode((string)file_get_contents($rlFile), true) : [], fn($t) => $t > time() - 600);
if (count($hits) >= 5) out(false, 'Too many requests. Please try again later or email hello@sentariconsulting.com.', 429);
$hits[] = time();
@file_put_contents($rlFile, json_encode(array_values($hits)));

$TYPES = [
    'contact'             => 'Website contact message',
    'consultation'        => 'Consultation request',
    'demo'                => 'denari enterprise demo request',
    'essentials_interest' => 'denari essentials interest list',
    'academy_interest'    => 'Sentari Academy interest list',
    'guide'               => 'Free Essential Guide request',
];
$type = clean('form_type', 40);
if (!isset($TYPES[$type])) out(false, 'Unknown form.', 400);

$email = filter_var(clean('email', 254), FILTER_VALIDATE_EMAIL);
if (!$email) out(false, 'Please enter a valid email address.', 422);

$fields = [
    'Name' => clean('name') ?: clean('first_name'),
    'Email' => $email,
    'Organization' => clean('organization'),
    'Role' => clean('role'),
    'Interest' => clean('interest') ?: clean('service') ?: clean('topic'),
    'Approximate sites' => clean('sites', 40),
];
$message = trim(strip_tags((string)($_POST['message'] ?? $_POST['needs'] ?? '')));
$message = mb_substr($message, 0, 5000);
if (in_array($type, ['contact', 'consultation', 'demo'], true) && ($fields['Name'] === '' || $message === '')) {
    out(false, 'Please complete the required fields.', 422);
}
$newsletter = ($_POST['newsletter'] ?? '') === 'yes';

// email to Sentari
$body = $TYPES[$type] . "\n" . str_repeat('-', 40) . "\n";
foreach ($fields as $k => $v) if ($v !== '') $body .= "$k: $v\n";
if ($message !== '') $body .= "\nMessage:\n$message\n";
$body .= "\nNewsletter consent: " . ($newsletter ? 'YES' : 'no') . "\nSubmitted (UTC): " . gmdate('Y-m-d H:i:s') . "\n";
$body .= "\nReminder: this form must not be used for PHI. If PHI was received, follow the accidental PHI procedure.\n";
$headers = "From: Sentari Website <" . FROM_EMAIL . ">\r\nReply-To: $email\r\nContent-Type: text/plain; charset=UTF-8";
$sent = @mail(TO_EMAIL, '[Website] ' . $TYPES[$type], $body, $headers, '-f' . FROM_EMAIL);

// guide delivery
if ($type === 'guide' && !empty($CONFIG['guide_url'])) {
    $g = "Hello" . ($fields['Name'] ? " {$fields['Name']}" : '') . ",\n\nThank you for your interest. You can download the Essential Guide to an Effective Compliance Program here:\n{$CONFIG['guide_url']}\n\n"
       . "Please do not send protected health information (PHI) to Sentari.\n\nSentari Consulting LLC\n9100 Wilshire Blvd, Ste 333 #245, Beverly Hills, CA 90212\nhello@sentariconsulting.com\n";
    @mail($email, 'Your Essential Guide to an Effective Compliance Program', $g,
        "From: Sentari <" . FROM_EMAIL . ">\r\nReply-To: " . TO_EMAIL . "\r\nContent-Type: text/plain; charset=UTF-8", '-f' . FROM_EMAIL);
}

// consent record (retained per approved schedule) + optional MailerLite subscribe
if ($newsletter) {
    if (!is_dir($PRIVATE)) @mkdir($PRIVATE, 0750, true);
    $fh = @fopen("$PRIVATE/newsletter_consent_log.csv", 'a');
    if ($fh) { fputcsv($fh, [gmdate('c'), $email, $type, 'newsletter-checkbox-v1', $ipHash]); fclose($fh); }
    if (!empty($CONFIG['mailerlite_key']) && !empty($CONFIG['newsletter_group'])) {
        $ch = curl_init('https://connect.mailerlite.com/api/subscribers');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $CONFIG['mailerlite_key']],
            CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'fields' => ['name' => $fields['Name']], 'groups' => [$CONFIG['newsletter_group']], 'status' => 'unconfirmed']),
        ]);
        @curl_exec($ch); curl_close($ch);
    }
}

if (!$sent) out(false, 'Sorry, we could not send your message. Please email hello@sentariconsulting.com.', 500);
$msg = [
    'guide' => 'Thank you. Please check your inbox for the guide.',
    'essentials_interest' => 'Thank you. We will let you know when denari essentials is available.',
    'academy_interest' => 'Thank you. We will let you know about upcoming Academy topics.',
][$type] ?? 'Thank you. We will reply within two business days.';
out(true, $msg);
