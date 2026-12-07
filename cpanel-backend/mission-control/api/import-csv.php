<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$user = require_permission('pool.bulk_import', true, $pdo);
sssi_require_method('POST');

mc_verify_csrf(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null, true);

if (!isset($_FILES['csv_file']) || !is_array($_FILES['csv_file']) || (int) ($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Please upload a valid CSV file.']);
}

$tmpPath = (string) ($_FILES['csv_file']['tmp_name'] ?? '');
$fileSize = (int) ($_FILES['csv_file']['size'] ?? 0);
$maxBytes = (int) ($config['MAX_UPLOAD_BYTES'] ?? (5 * 1024 * 1024));
$origExt = strtolower((string) pathinfo((string) ($_FILES['csv_file']['name'] ?? ''), PATHINFO_EXTENSION));

if ($tmpPath === '' || !is_file($tmpPath)) {
    sssi_json_response(400, ['ok' => false, 'error' => 'Invalid CSV upload path.']);
}
if ($origExt !== 'csv' || $fileSize <= 0 || $fileSize > $maxBytes) {
    sssi_json_response(422, ['ok' => false, 'error' => 'File must be a .csv document under 5MB.']);
}

$fh = fopen($tmpPath, 'rb');
if ($fh === false) {
    sssi_json_response(500, ['ok' => false, 'error' => 'Unable to read uploaded CSV file.']);
}

$rawHeader = fgetcsv($fh, 0, ',', '"', '\\');
if (!is_array($rawHeader) || $rawHeader === []) {
    fclose($fh);
    sssi_json_response(422, ['ok' => false, 'error' => 'CSV header row is missing or empty.']);
}

// Strip UTF-8 BOM from first header cell if present
$rawHeader[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawHeader[0]) ?? '';
$headers = array_map(static fn (mixed $h): string => strtolower(trim((string) $h)), $rawHeader);

$imported = 0;
$duplicatesSkipped = 0;
$rejectedRows = [];

$checkPassport = $pdo->prepare('SELECT id FROM seafarers WHERE passport_blind_idx = :p LIMIT 1');
$checkSirb = $pdo->prepare('SELECT id FROM seafarers WHERE sirb_blind_idx = :s LIMIT 1');
$insertStmt = $pdo->prepare(
    "INSERT INTO seafarers (
        ref_id, anon_code, approval_status, approved_by, approved_at,
        full_name, passport_no, passport_blind_idx, sirb_no, sirb_blind_idx,
        rank_title, department, vessel_class, availability_window, vetting_stage, vetting_score,
        phone_whatsapp, email, email_blind_idx,
        passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry, visa_schengen_expiry,
        medical_expiry, opito_bosiet_expiry, peme_clinic, peme_status, dpa_consent_at, notes, created_at
     ) VALUES (
        :ref_id, NULL, 'approved', :approved_by, :approved_at,
        :full_name, :passport_no, :passport_blind_idx, :sirb_no, :sirb_blind_idx,
        :rank_title, :department, :vessel_class, :availability_window, 'intake', 0.0,
        :phone_whatsapp, :email, :email_blind_idx,
        :passport_expiry, :sirb_expiry, :coc_cop_expiry, :visa_us_expiry, :visa_schengen_expiry,
        :medical_expiry, :opito_bosiet_expiry, :peme_clinic, :peme_status, :dpa_consent_at, :notes, :created_at
     )"
);

$seenPassports = [];
$seenSirbs = [];
$rowNumber = 1;
$nowUtc = gmdate('Y-m-d H:i:s');

while (($cols = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
    $rowNumber++;
    if ($cols === [null] || count(array_filter($cols, static fn (mixed $c): bool => trim((string) $c) !== '')) === 0) {
        continue;
    }

    $assoc = [];
    foreach ($headers as $idx => $key) {
        if ($key !== '') {
            $assoc[$key] = isset($cols[$idx]) ? trim((string) $cols[$idx]) : '';
        }
    }

    $fullName = sssi_sanitize_text($assoc['full_name'] ?? '', 160);
    $rank = sssi_sanitize_text($assoc['rank_title'] ?? ($assoc['rank'] ?? ''), 100);
    $rawVessel = sssi_sanitize_text($assoc['vessel_class'] ?? '', 64);
    $vessel = mc_map_public_vessel_to_db($rawVessel) ?? $rawVessel;
    $notes = sssi_sanitize_text($assoc['notes'] ?? '', 2000);
    $combinedText = implode(' ', [$fullName, $rank, $rawVessel, $notes]);

    if (mc_contains_prohibited_fleet_term($combinedText)) {
        $rejectedRows[] = ['row' => $rowNumber, 'reason' => 'Fleet policy violation: prohibited term detected'];
        continue;
    }
    if ($fullName === '' || $rank === '' || !in_array($vessel, MC_VESSEL_CLASSES, true)) {
        $rejectedRows[] = ['row' => $rowNumber, 'reason' => 'Missing required full_name/rank_title or unapproved vessel_class'];
        continue;
    }

    $passportNo = mc_normalize_nullable_str($assoc['passport_no'] ?? null, 64);
    $sirbNo = mc_normalize_nullable_str($assoc['sirb_no'] ?? null, 64);
    $passportIdx = sssi_blind_index($passportNo, 'passport', $config);
    $sirbIdx = sssi_blind_index($sirbNo, 'sirb', $config);

    $isDuplicate = false;
    if ($passportIdx !== null) {
        if (isset($seenPassports[$passportIdx])) {
            $isDuplicate = true;
        } else {
            $checkPassport->execute([':p' => $passportIdx]);
            if ($checkPassport->fetchColumn() !== false) {
                $isDuplicate = true;
            }
        }
    }
    if (!$isDuplicate && $sirbIdx !== null) {
        if (isset($seenSirbs[$sirbIdx])) {
            $isDuplicate = true;
        } else {
            $checkSirb->execute([':s' => $sirbIdx]);
            if ($checkSirb->fetchColumn() !== false) {
                $isDuplicate = true;
            }
        }
    }

    if ($isDuplicate) {
        $duplicatesSkipped++;
        continue;
    }

    if ($passportIdx !== null) {
        $seenPassports[$passportIdx] = true;
    }
    if ($sirbIdx !== null) {
        $seenSirbs[$sirbIdx] = true;
    }

    $dept = sssi_sanitize_text($assoc['department'] ?? '', 64);
    if (!in_array($dept, MC_DEPARTMENTS, true)) {
        $dept = mc_infer_department($rank);
    }

    $avail = sssi_sanitize_text($assoc['availability_window'] ?? 'Immediate', 64);
    $phone = sssi_sanitize_text($assoc['phone_whatsapp'] ?? 'Manila Desk Import', 64);
    $email = sssi_validate_email($assoc['email'] ?? '') ?? 'apply@seasunshineshipping.com.ph';
    $pemeStatus = strtolower(trim((string) ($assoc['peme_status'] ?? 'pending')));
    if (!in_array($pemeStatus, ['pending', 'fit', 'unfit', 'third_doctor'], true)) {
        $pemeStatus = 'pending';
    }

    $refId = sssi_generate_ref_id('SSSI');
    $protectedPii = mc_protect_seafarer_fields($refId, [
        'passport_no' => $passportNo,
        'sirb_no' => $sirbNo,
        'phone_whatsapp' => $phone !== '' ? $phone : 'Manila Desk Import',
        'email' => $email,
    ], $config);

    $insertStmt->execute([
        ':ref_id' => $refId,
        ':approved_by' => (int) $user['id'],
        ':approved_at' => $nowUtc,
        ':full_name' => $fullName,
        ':passport_no' => $protectedPii['passport_no'],
        ':passport_blind_idx' => $protectedPii['passport_blind_idx'],
        ':sirb_no' => $protectedPii['sirb_no'],
        ':sirb_blind_idx' => $protectedPii['sirb_blind_idx'],
        ':rank_title' => $rank,
        ':department' => $dept,
        ':vessel_class' => $vessel,
        ':availability_window' => $avail !== '' ? $avail : 'Immediate',
        ':phone_whatsapp' => $protectedPii['phone_whatsapp'],
        ':email' => $protectedPii['email'],
        ':email_blind_idx' => $protectedPii['email_blind_idx'],
        ':passport_expiry' => mc_validate_date_or_null($assoc['passport_expiry'] ?? null),
        ':sirb_expiry' => mc_validate_date_or_null($assoc['sirb_expiry'] ?? null),
        ':coc_cop_expiry' => mc_validate_date_or_null($assoc['coc_cop_expiry'] ?? null),
        ':visa_us_expiry' => mc_validate_date_or_null($assoc['visa_us_expiry'] ?? null),
        ':visa_schengen_expiry' => mc_validate_date_or_null($assoc['visa_schengen_expiry'] ?? null),
        ':medical_expiry' => mc_validate_date_or_null($assoc['medical_expiry'] ?? null),
        ':opito_bosiet_expiry' => mc_validate_date_or_null($assoc['opito_bosiet_expiry'] ?? null),
        ':peme_clinic' => mc_normalize_nullable_str($assoc['peme_clinic'] ?? null, 160),
        ':peme_status' => $pemeStatus,
        ':dpa_consent_at' => $nowUtc,
        ':notes' => $notes,
        ':created_at' => $nowUtc,
    ]);
    $imported++;
}

fclose($fh);

mc_audit_log(
    $pdo,
    'BULK_CSV_IMPORT',
    'seafarers',
    sprintf('Imported=%d, DuplicatesSkipped=%d, Rejected=%d', $imported, $duplicatesSkipped, count($rejectedRows)),
    (int) $user['id'],
    (string) $user['name']
);

sssi_json_response(200, [
    'ok' => true,
    'imported' => $imported,
    'duplicates_skipped' => $duplicatesSkipped,
    'rejected_count' => count($rejectedRows),
    'rejected_rows' => array_slice($rejectedRows, 0, 25),
]);
