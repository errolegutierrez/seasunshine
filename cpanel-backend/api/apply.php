<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';

sssi_set_json_headers(false);
sssi_require_method('POST');

$config = sssi_load_config();
sssi_assert_origin($config);
sssi_enforce_rate_limit($config, 'apply');

sssi_verify_csrf(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null);

// Honeypot silently drops automated bot traffic
if (sssi_check_honeypot($_POST['website_url'] ?? null)) {
    sssi_json_response(200, [
        'ok' => true,
        'reference_id' => sssi_generate_ref_id('SSSI'),
    ]);
}

// Mandatory RA 10173 explicit consent gate
sssi_require_dpa_consent($_POST['dpa_consent'] ?? null);

$rank = sssi_sanitize_text($_POST['rank'] ?? '', 80);
$vessel = sssi_sanitize_text($_POST['vessel_experience'] ?? '', 80);
$availability = sssi_sanitize_text($_POST['availability'] ?? '', 80);
$fullName = sssi_sanitize_text($_POST['full_name'] ?? '', 120);
$phone = sssi_sanitize_text($_POST['phone'] ?? '', 40);
$email = sssi_validate_email($_POST['email'] ?? '');

if ($rank === '' || !in_array($vessel, SSSI_APPROVED_APPLY_VESSELS, true)) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Please select a valid Rank and approved Vessel Experience.',
    ]);
}

if (mc_contains_prohibited_fleet_term($rank . ' ' . $vessel . ' ' . $fullName)) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Fleet policy block: prohibited vessel or rank term detected.',
    ]);
}

if ($fullName === '' || $phone === '' || $email === null) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Please provide your Full Name, WhatsApp/Mobile Number, and valid Email Address.',
    ]);
}

$rawDocs = $_POST['documents'] ?? [];
$documents = [];
if (is_array($rawDocs)) {
    foreach ($rawDocs as $doc) {
        $cleanDoc = sssi_sanitize_text($doc, 60);
        if ($cleanDoc !== '') {
            $documents[] = $cleanDoc;
        }
    }
}

$refId = sssi_generate_ref_id('SSSI');
$nowUtc = gmdate('Y-m-d H:i:s');

// Strict optional CV file upload verification (finfo_file + extension allowlist + <=5MB + AES-256-GCM vault outside webroot)
$storedCvFilename = null;
$storedCvMime = null;
$storedCvBytes = 0;

if (isset($_FILES['cv']) && is_array($_FILES['cv']) && (int) ($_FILES['cv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $uploadErr = (int) ($_FILES['cv']['error'] ?? UPLOAD_ERR_CANT_WRITE);
    if ($uploadErr !== UPLOAD_ERR_OK) {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'CV upload failed. Please ensure your file is a PDF, JPG, or PNG under 5MB.',
        ]);
    }

    $tmpPath = (string) ($_FILES['cv']['tmp_name'] ?? '');
    $fileSize = (int) ($_FILES['cv']['size'] ?? 0);
    $maxBytes = (int) ($config['MAX_UPLOAD_BYTES'] ?? (5 * 1024 * 1024));

    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        sssi_json_response(400, ['ok' => false, 'error' => 'Invalid file upload request.']);
    }

    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        sssi_json_response(422, ['ok' => false, 'error' => 'CV file exceeds the 5MB maximum size limit.']);
    }

    // Extension allowlist check
    $origName = (string) ($_FILES['cv']['name'] ?? '');
    $origExt = strtolower((string) pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($origExt, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Only PDF, JPG, or PNG files are accepted.']);
    }

    // Real byte-level MIME inspection via finfo_file()
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }

    $mimeToExt = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    if (!isset($mimeToExt[$detectedMime])) {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'Uploaded file contents must be a valid PDF, JPG, or PNG document.',
        ]);
    }

    $safeExt = $mimeToExt[$detectedMime];
    $uploadDir = (string) ($config['UPLOAD_DIR'] ?? '');
    if ($uploadDir === '' || !sssi_ensure_private_dir($uploadDir)) {
        sssi_log_event($config, 'upload-errors', 'Outside-webroot UPLOAD_DIR is unavailable');
        sssi_json_response(500, [
            'ok' => false,
            'error' => 'Temporary storage error. Please try again shortly or email apply@seasunshineshipping.com.ph.',
        ]);
    }

    // Discard original filename completely; rename with 128-bit cryptographic random name
    if (sssi_has_active_data_key($config)) {
        $rawBytes = file_get_contents($tmpPath);
        if (!is_string($rawBytes) || $rawBytes === '') {
            sssi_json_response(500, ['ok' => false, 'error' => 'Unable to read uploaded CV file.']);
        }
        $encryptedBlob = sssi_encrypt_file_gcm($rawBytes, $refId, $config);
        $randomName = bin2hex(random_bytes(16)) . '.' . $safeExt . '.enc';
        $destination = rtrim($uploadDir, '/\\') . '/' . $randomName;
        if (file_put_contents($destination, $encryptedBlob, LOCK_EX) === false) {
            sssi_log_event($config, 'upload-errors', 'Failed writing encrypted CV to outside-webroot target');
            sssi_json_response(500, ['ok' => false, 'error' => 'Unable to store uploaded CV safely. Please try again shortly.']);
        }
        @unlink($tmpPath);
    } else {
        $randomName = bin2hex(random_bytes(16)) . '.' . $safeExt;
        $destination = rtrim($uploadDir, '/\\') . '/' . $randomName;
        if (!move_uploaded_file($tmpPath, $destination)) {
            sssi_log_event($config, 'upload-errors', 'move_uploaded_file failed for outside-webroot target');
            sssi_json_response(500, ['ok' => false, 'error' => 'Unable to store uploaded CV safely. Please try again shortly.']);
        }
    }

    @chmod($destination, 0640);
    $storedCvFilename = $randomName;
    $storedCvMime = $detectedMime;
    $storedCvBytes = $fileSize;
}

$dbVessel = mc_map_public_vessel_to_db($vessel) ?? 'Bulk Carrier';
$dbDept = mc_infer_department($rank);
$dbAvail = mc_map_public_availability($availability);
$docNote = $documents !== [] ? 'Self-declared documents: ' . implode(', ', $documents) : 'No document checkboxes selected';
$protectedPii = mc_protect_seafarer_fields($refId, [
    'phone_whatsapp' => $phone,
    'email' => $email,
], $config);

try {
    $pdo = sssi_db($config);
    $ins = $pdo->prepare(
        "INSERT INTO seafarers (
            ref_id, anon_code, approval_status, full_name, rank_title, department,
            vessel_class, availability_window, vetting_stage, vetting_score,
            phone_whatsapp, email, email_blind_idx, cv_filename, dpa_consent_at, notes, created_at
         ) VALUES (
            :ref_id, NULL, 'pending_ops', :full_name, :rank_title, :department,
            :vessel_class, :availability_window, 'intake', 0.0,
            :phone_whatsapp, :email, :email_blind_idx, :cv_filename, :dpa_consent_at, :notes, :created_at
         )"
    );
    $ins->execute([
        ':ref_id' => $refId,
        ':full_name' => $fullName,
        ':rank_title' => $rank,
        ':department' => $dbDept,
        ':vessel_class' => $dbVessel,
        ':availability_window' => $dbAvail,
        ':phone_whatsapp' => $protectedPii['phone_whatsapp'],
        ':email' => $protectedPii['email'],
        ':email_blind_idx' => $protectedPii['email_blind_idx'],
        ':cv_filename' => $storedCvFilename,
        ':dpa_consent_at' => $nowUtc,
        ':notes' => $docNote,
        ':created_at' => $nowUtc,
    ]);
} catch (Throwable $e) {
    sssi_log_event($config, 'b2c-apply-db', 'Deferred MySQL quarantine insert', [
        'reference_id' => $refId,
        'reason' => $e->getMessage(),
    ]);
}

$record = [
    'reference_id' => $refId,
    'submitted_at' => gmdate('c'),
    'rank' => $rank,
    'vessel_experience' => $vessel,
    'availability' => $availability !== '' ? $availability : 'Immediate (Ready Now)',
    'documents' => $documents,
    'full_name' => $fullName,
    'phone' => $phone,
    'email' => $email,
    'cv_stored_filename' => $storedCvFilename,
    'cv_mime' => $storedCvMime,
    'cv_bytes' => $storedCvBytes,
    'dpa_consent' => true,
    'zero_placement_fee_acknowledged' => true,
];

sssi_log_event($config, 'b2c-apply', 'Seafarer application received', [
    'reference_id' => $refId,
    'rank' => $rank,
    'vessel_experience' => $vessel,
    'has_cv' => $storedCvFilename !== null,
]);

sssi_post_webhook($config, (string) ($config['CRM_WEBHOOK_B2C'] ?? ''), $record);

$mailBody = implode("\n", [
    'New Seafarer Standby Pool Application — Sea Sunshine Shipping, Inc.',
    'Reference ID: ' . $refId,
    'Submitted (UTC): ' . $record['submitted_at'],
    '--------------------------------------------------',
    'Rank: ' . $rank,
    'Primary Vessel Experience: ' . $vessel,
    'Earliest Availability: ' . $record['availability'],
    'Valid Documents: ' . ($documents !== [] ? implode(', ', $documents) : 'None selected'),
    'Applicant Name: ' . $fullName,
    'WhatsApp / Mobile: ' . $phone,
    'Email: ' . $email,
    'CV Stored (Outside Webroot): ' . ($storedCvFilename ?? 'None attached'),
    'RA 10173 Consent: Verified (true)',
]);

sssi_send_mail(
    $config,
    (string) ($config['APPLY_EMAIL'] ?? 'apply@seasunshineshipping.com.ph'),
    '[Standby Pool ' . $refId . '] ' . $rank . ' — ' . $vessel,
    $mailBody,
    $email
);

$b2cWa = preg_replace('/\D+/', '', (string) ($config['B2C_WHATSAPP_NUMBER'] ?? '639063581761'));
$waMsg = rawurlencode("Hi SSSI Recruitment Desk, I just submitted my standby pool application. Ref ID: {$refId} ({$rank} - {$vessel}).");

sssi_json_response(200, [
    'ok' => true,
    'reference_id' => $refId,
    'whatsapp_url' => "https://wa.me/{$b2cWa}?text={$waMsg}",
]);
