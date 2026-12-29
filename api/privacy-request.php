<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

sssi_set_json_headers(false);
sssi_require_method('POST');

$config = sssi_load_config();
sssi_assert_origin($config);
sssi_enforce_rate_limit($config, 'privacy');

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$input = str_contains($contentType, 'application/json') ? sssi_read_json_body() : $_POST;

sssi_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null);

if (sssi_check_honeypot($input['website_url'] ?? null)) {
    sssi_json_response(200, ['ok' => true, 'ticket_id' => sssi_generate_ref_id('DPO')]);
}

sssi_require_dpa_consent($input['dpa_consent'] ?? null);

$allowedTypes = [
    'Data Erasure / Deletion',
    'Data Access',
    'Data Correction',
    'Consent Withdrawal',
];

$requestType = sssi_sanitize_text($input['request_type'] ?? '', 60);
$referenceId = sssi_sanitize_text($input['reference_id'] ?? '', 48);
$fullName = sssi_sanitize_text($input['full_name'] ?? '', 120);
$email = sssi_validate_email($input['email'] ?? '');
$details = sssi_sanitize_text($input['details'] ?? '', 2000);

if (!in_array($requestType, $allowedTypes, true)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Invalid privacy request type.']);
}

if ($fullName === '' || $email === null || $details === '') {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Please provide your Full Name, Email Address, and Request Details.',
    ]);
}

$ticketId = sssi_generate_ref_id('DPO');
$mappedType = match ($requestType) {
    'Data Erasure / Deletion', 'Consent Withdrawal' => 'deletion',
    'Data Correction' => 'correction',
    default => 'access',
};

try {
    $pdo = sssi_db($config);
    $targetSeafarerId = null;
    if ($referenceId !== '') {
        $sfStmt = $pdo->prepare('SELECT id FROM seafarers WHERE ref_id = :ref LIMIT 1');
        $sfStmt->execute([':ref' => $referenceId]);
        $found = $sfStmt->fetchColumn();
        if ($found !== false) {
            $targetSeafarerId = (int) $found;
        }
    }
    if ($targetSeafarerId === null) {
        $emailIdx = sssi_blind_index($email, 'email', $config);
        if ($emailIdx !== null) {
            $sfStmt = $pdo->prepare('SELECT id FROM seafarers WHERE email_blind_idx = :idx LIMIT 1');
            $sfStmt->execute([':idx' => $emailIdx]);
            $found = $sfStmt->fetchColumn();
            if ($found !== false) {
                $targetSeafarerId = (int) $found;
            }
        }
        if ($targetSeafarerId === null) {
            $sfStmt = $pdo->prepare('SELECT id FROM seafarers WHERE LOWER(email) = LOWER(:em) LIMIT 1');
            $sfStmt->execute([':em' => $email]);
            $found = $sfStmt->fetchColumn();
            if ($found !== false) {
                $targetSeafarerId = (int) $found;
            }
        }
    }

    $ins = $pdo->prepare(
        "INSERT INTO privacy_requests (
            ref_code, requester_name, requester_email, request_type,
            target_seafarer_id, details, status, created_at
         ) VALUES (
            :ref_code, :requester_name, :requester_email, :request_type,
            :target_seafarer_id, :details, 'open', :created_at
         )"
    );
    $ins->execute([
        ':ref_code' => $ticketId,
        ':requester_name' => $fullName,
        ':requester_email' => $email,
        ':request_type' => $mappedType,
        ':target_seafarer_id' => $targetSeafarerId,
        ':details' => ($referenceId !== '' ? "Ref: {$referenceId} | " : '') . $details,
        ':created_at' => gmdate('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    sssi_log_event($config, 'dpo-requests-db', 'Deferred MySQL privacy request insert', [
        'ticket_id' => $ticketId,
        'reason' => $e->getMessage(),
    ]);
}

$record = [
    'ticket_id' => $ticketId,
    'submitted_at' => gmdate('c'),
    'request_type' => $requestType,
    'reference_id' => $referenceId,
    'full_name' => $fullName,
    'email' => $email,
    'details' => $details,
    'dpa_consent' => true,
];

sssi_log_event($config, 'dpo-requests', 'RA 10173 / GDPR privacy request logged', [
    'ticket_id' => $ticketId,
    'request_type' => $requestType,
    'reference_id' => $referenceId,
]);

sssi_post_webhook($config, (string) ($config['CRM_WEBHOOK_PRIVACY'] ?? ''), $record);

$mailBody = implode("\n", [
    'RA 10173 / EU-UK GDPR Data Subject Request — Sea Sunshine Shipping, Inc.',
    'Ticket ID: ' . $ticketId,
    'Submitted (UTC): ' . $record['submitted_at'],
    '--------------------------------------------------',
    'Request Type: ' . $requestType,
    'Application Ref ID: ' . ($referenceId !== '' ? $referenceId : 'Not provided'),
    'Data Subject Name: ' . $fullName,
    'Email: ' . $email,
    'Authorization Confirmed: true',
    '',
    'Details:',
    $details,
]);

sssi_send_mail(
    $config,
    (string) ($config['DPO_EMAIL'] ?? 'dpo@seasunshineshipping.com.ph'),
    '[DPO Request ' . $ticketId . '] ' . $requestType,
    $mailBody,
    $email
);

sssi_json_response(200, [
    'ok' => true,
    'ticket_id' => $ticketId,
]);
