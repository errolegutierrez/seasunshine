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
$fleetSize = sssi_sanitize_text($input['fleet_size'] ?? '', 64);
$email = sssi_validate_email($input['email'] ?? '');
$contactNumber = sssi_sanitize_text($input['contact_number'] ?? '', 64);
$channel = sssi_sanitize_text($input['delivery_channel'] ?? 'Direct Email', 80);
$crewId = sssi_sanitize_text($input['crew_id'] ?? 'Full Vessel Crew Package', 80);
$requestedRanksRaw = $input['requested_ranks'] ?? ($input['rank'] ?? 'Full Crew Package');
$requestedRanks = sssi_sanitize_text($requestedRanksRaw, 500);
if ($requestedRanks === '') {
    $requestedRanks = 'Full Crew Package';
}
$vesselClass = sssi_sanitize_text($input['vessel_class'] ?? 'Bulk Carrier', 80);

if ($name === '' || $company === '' || $email === null) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Please provide your full name, company, and a valid corporate email address.',
    ]);
}

$allowedChannels = [
    'Direct Email',
    'WhatsApp Business',
    'WeChat',
];
if (!in_array($channel, $allowedChannels, true)) {
    $channel = $allowedChannels[0];
}

$mappedVessel = mc_map_public_vessel_to_db($vesselClass);
if ($mappedVessel !== null) {
    $dbVessel = $mappedVessel;
    $vesselClass = $mappedVessel;
} else {
    $dbVessel = 'Bulk Carrier';
    $vesselClass = 'Bulk Carrier';
}

if (mc_contains_prohibited_fleet_term($name . ' ' . $company . ' ' . $fleetSize . ' ' . $crewId . ' ' . $requestedRanks . ' ' . $vesselClass)) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Fleet policy block: SSSI strictly serves Dry Cargo, Offshore Rigs, and Cruise/Yacht fleets.',
    ]);
}

$rfqRef = sssi_generate_ref_id('RFQ');
$isSpecificCrewRef = ($crewId !== '' && $crewId !== 'Full Vessel Crew Package');
$storedRanks = $isSpecificCrewRef ? sprintf('%s (Ref: %s)', $requestedRanks, $crewId) : $requestedRanks;

try {
    $pdo = sssi_db($config);
    $ins = $pdo->prepare(
        "INSERT INTO rfq_inquiries (
            rfq_code, principal_name, company_name, fleet_size, preferred_channel,
            vessel_class, requested_ranks, notes, status, created_at
         ) VALUES (
            :rfq_code, :principal_name, :company_name, :fleet_size, :preferred_channel,
            :vessel_class, :requested_ranks, :notes, 'new', :created_at
         )"
    );
    $ins->execute([
        ':rfq_code' => $rfqRef,
        ':principal_name' => $name,
        ':company_name' => $company,
        ':fleet_size' => $fleetSize !== '' ? $fleetSize : null,
        ':preferred_channel' => $channel,
        ':vessel_class' => $dbVessel,
        ':requested_ranks' => $storedRanks,
        ':notes' => $contactNumber !== ''
            ? sprintf('Corporate Email: %s | Contact Number: %s', $email, $contactNumber)
            : 'Corporate Email: ' . $email,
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
    'fleet_size' => $fleetSize,
    'email' => $email,
    'contact_number' => $contactNumber,
    'delivery_channel' => $channel,
    'crew_id' => $crewId,
    'rank' => $requestedRanks,
    'requested_ranks' => $storedRanks,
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
    'Company: ' . $company,
    'Fleet Size: ' . ($fleetSize !== '' ? $fleetSize : 'Not specified'),
    'Corporate Email: ' . $email,
    'Contact Number: ' . ($contactNumber !== '' ? $contactNumber : 'Not provided'),
    'Preferred Channel: ' . $channel,
    'Requested Crew ID: ' . $crewId,
    'Requested Ranks: ' . $storedRanks,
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
$waText = rawurlencode("Hi SSSI Operations, I just submitted RFQ {$rfqRef} ({$vesselClass} — {$storedRanks}) on behalf of {$company}.");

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
