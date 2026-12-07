<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

sssi_set_json_headers(false);
sssi_require_method('POST');

$config = sssi_load_config();
sssi_assert_origin($config);
sssi_enforce_rate_limit($config, 'newsletter');

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$input = str_contains($contentType, 'application/json') ? sssi_read_json_body() : $_POST;

sssi_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null);

if (sssi_check_honeypot($input['website_url'] ?? null)) {
    sssi_json_response(200, ['ok' => true]);
}

sssi_require_dpa_consent($input['dpa_consent'] ?? null);

$email = sssi_validate_email($input['email'] ?? '');
if ($email === null) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Please enter a valid email address.',
    ]);
}

$audience = sssi_sanitize_text($input['audience'] ?? 'Principal', 32);
if (!in_array($audience, ['Principal', 'Seafarer'], true)) {
    $audience = 'Principal';
}

$record = [
    'subscribed_at' => gmdate('c'),
    'email' => $email,
    'audience' => $audience,
    'dpa_consent' => true,
];

sssi_log_event($config, 'newsletter', 'MARINA & DMW Brief subscription recorded', [
    'audience' => $audience,
    'email_hash' => hash('sha256', strtolower($email)),
]);

sssi_post_webhook($config, (string) ($config['CRM_WEBHOOK_NEWSLETTER'] ?? ''), $record);

sssi_json_response(200, [
    'ok' => true,
    'audience' => $audience,
]);
