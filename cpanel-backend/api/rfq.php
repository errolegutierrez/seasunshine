<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';

sssi_set_json_headers(false);
sssi_require_method('POST');

$config = sssi_load_config();
sssi_assert_origin($config);
sssi_enforce_rate_limit($config, 'rfq');

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$input = str_contains($contentType, 'application/json') ? sssi_read_json_body() : $_POST;

sssi_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null);

// Honeypot silently drops automated bot traffic
if (sssi_check_honeypot($input['website_url'] ?? null)) {
    sssi_json_response(200, ['ok' => true, 'queued' => true]);
}

// Mandatory RA 10173 / EU-UK GDPR explicit consent check
sssi_require_dpa_consent($input['dpa_consent'] ?? null);

$name = sssi_sanitize_text($input['name'] ?? '', 120);
$company = sssi_sanitize_text($input['company'] ?? '', 160);
$email = sssi_validate_email($input['email'] ?? '');
$channel = sssi_sanitize_text($input['delivery_channel'] ?? 'WhatsApp (EU / UK / Greece)', 80);
$crewId = sssi_sanitize_text($input['crew_id'] ?? 'Full Vessel Crew Package', 80);
$rank = sssi_sanitize_text($input['rank'] ?? 'Multi-Rank Fleet Inquiry', 80);
$vesselClass = sssi_sanitize_text($input['vessel_class'] ?? 'All', 80);

if ($name === '' || $company === '' || $email === null) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Please provide your full name, company, and a valid corporate email address.',
    ]);
}

$allowedChannels = [
    'WhatsApp (EU / UK / Greece)',
    'WeChat (China / Singapore)',
    'Email (PDF Dossier)',
];
if (!in_array($channel, $allowedChannels, true)) {
    $channel = $allowedChannels[0];
}

if ($vesselClass !== 'All' && !in_array($vesselClass, SSSI_APPROVED_VESSELS, true)) {
    $vesselClass = 'All';
}

if (mc_contains_prohibited_fleet_term($name . ' ' . $company . ' ' . $crewId . ' ' . $rank . ' ' . $vesselClass)) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Fleet policy block: SSSI strictly serves Dry Cargo, Offshore Rigs, and Cruise/Yacht fleets.',
    ]);
}

$rfqRef = sssi_generate_ref_id('RFQ');
$dbVessel = $vesselClass === 'All' ? 'Bulk Carrier' : (mc_map_public_vessel_to_db($vesselClass) ?? 'Bulk Carrier');

try {
    $pdo = sssi_db($config);
    $ins = $pdo->prepare(
        "INSERT INTO rfq_inquiries (
            rfq_code, principal_name, company_name, preferred_channel,
            vessel_class, requested_ranks, notes, status, created_at
         ) VALUES (
            :rfq_code, :principal_name, :company_name, :preferred_channel,
            :vessel_class, :requested_ranks, :notes, 'new', :created_at
         )"
    );
    $ins->execute([
        ':rfq_code' => $rfqRef,
        ':principal_name' => $name,
        ':company_name' => $company,
        ':preferred_channel' => $channel,
        ':vessel_class' => $dbVessel,
        ':requested_ranks' => sprintf('%s | %s', $crewId, $rank),
        ':notes' => 'Corporate Email: ' . $email,
        ':created_at' => gmdate('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    sssi_log_event($config, 'b2b-rfq-db', 'Deferred MySQL RFQ insert', [
        'reference_id' => $rfqRef,
        'reason' => $e->getMessage(),
    ]);
}
$record = [
    'reference_id' => $rfqRef,
    'submitted_at' => gmdate('c'),
    'name' => $name,
    'company' => $company,
    'email' => $email,
    'delivery_channel' => $channel,
    'crew_id' => $crewId,
    'rank' => $rank,
    'vessel_class' => $vesselClass,
    'dpa_consent' => true,
];

sssi_log_event($config, 'b2b-rfq', 'B2B Principal RFQ received', [
    'reference_id' => $rfqRef,
    'company' => $company,
    'vessel_class' => $vesselClass,
    'delivery_channel' => $channel,
    'crew_id' => $crewId,
]);

sssi_post_webhook($config, (string) ($config['CRM_WEBHOOK_B2B'] ?? ''), $record);

$mailBody = implode("\n", [
    'New B2B Principal RFQ — Sea Sunshine Shipping, Inc.',
    'Reference ID: ' . $rfqRef,
    'Submitted (UTC): ' . $record['submitted_at'],
    '--------------------------------------------------',
    'Principal Name: ' . $name,
    'Company & Fleet: ' . $company,
    'Corporate Email: ' . $email,
    'Preferred Channel: ' . $channel,
    'Requested Crew ID: ' . $crewId,
    'Requested Rank: ' . $rank,
    'Vessel Class: ' . $vesselClass,
    'RA 10173 / GDPR Consent: Verified (true)',
]);

sssi_send_mail(
    $config,
    (string) ($config['MANNING_EMAIL'] ?? 'manning@seasunshineshipping.com.ph'),
    '[B2B RFQ ' . $rfqRef . '] ' . $company . ' — ' . $crewId,
    $mailBody,
    $email
);

$b2bWa = preg_replace('/\D+/', '', (string) ($config['B2B_WHATSAPP_NUMBER'] ?? '639608407698'));
$waText = rawurlencode("Hi SSSI Operations, I just submitted RFQ {$rfqRef} for {$crewId} ({$rank}) on behalf of {$company}.");

sssi_json_response(200, [
    'ok' => true,
    'reference_id' => $rfqRef,
    'delivery_channel' => $channel,
    'handoff' => [
        'whatsapp_url' => "https://wa.me/{$b2bWa}?text={$waText}",
        'wechat_id' => (string) ($config['WECHAT_OPS_ID'] ?? 'SSSI_Manila_Ops'),
        'email' => (string) ($config['MANNING_EMAIL'] ?? 'manning@seasunshineshipping.com.ph'),
    ],
]);
