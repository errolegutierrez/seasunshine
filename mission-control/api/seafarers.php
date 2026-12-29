<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);

/**
 * Hydrate an approved seafarer row with computed expiry radar & matrix eligibility.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function mc_format_seafarer_row(array $row, ?array $config = null): array
{
    $row = mc_decrypt_seafarer_row($row, $config);
    $exp = mc_seafarer_expiry_summary($row);
    $row['id'] = (int) $row['id'];
    $row['vetting_score'] = (float) ($row['vetting_score'] ?? 0);
    $row['expiry_summary'] = $exp;
    $row['matrix_eligible'] = mc_is_public_matrix_eligible($row);
    return $row;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_permission('pool.view', true, $pdo);
    $id = (int) ($_GET['id'] ?? 0);

    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM seafarers WHERE id = :id AND approval_status = 'approved' LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            sssi_json_response(404, ['ok' => false, 'error' => 'Approved seafarer not found.']);
        }
        sssi_json_response(200, ['ok' => true, 'seafarer' => mc_format_seafarer_row($row)]);
    }

    $stmt = $pdo->query("SELECT * FROM seafarers WHERE approval_status = 'approved' ORDER BY updated_at DESC, id DESC");
    $rows = array_map('mc_format_seafarer_row', $stmt->fetchAll());
    sssi_json_response(200, ['ok' => true, 'count' => count($rows), 'seafarers' => $rows]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = require_permission('pool.edit_vetting', true, $pdo);
$input = sssi_read_json_body();
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? ''));

if ($action === 'create') {
    $fullName = sssi_sanitize_text($input['full_name'] ?? '', 160);
    $rank = sssi_sanitize_text($input['rank_title'] ?? '', 100);
    $vessel = sssi_sanitize_text($input['vessel_class'] ?? '', 64);
    $dept = sssi_sanitize_text($input['department'] ?? '', 64);
    $avail = sssi_sanitize_text($input['availability_window'] ?? 'Immediate', 64);
    $phone = sssi_sanitize_text($input['phone_whatsapp'] ?? '', 64);
    $email = sssi_validate_email($input['email'] ?? '') ?? '';
    $passportNo = mc_normalize_nullable_str(isset($input['passport_no']) ? (string) $input['passport_no'] : null, 64);
    $sirbNo = mc_normalize_nullable_str(isset($input['sirb_no']) ? (string) $input['sirb_no'] : null, 64);
    $notes = sssi_sanitize_text($input['notes'] ?? '', 2000);

    if ($fullName === '' || $rank === '' || !in_array($vessel, MC_VESSEL_CLASSES, true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Full Name, Rank, and an approved Vessel Class are required.']);
    }

    if (mc_contains_prohibited_fleet_term($fullName . ' ' . $rank . ' ' . $notes . ' ' . $vessel)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited vessel or rank term detected.']);
    }

    if ($dept === '' || !in_array($dept, MC_DEPARTMENTS, true)) {
        $dept = mc_infer_department($rank);
    }
    if ($phone === '') {
        $phone = 'Walk-In / Manila Desk';
    }
    if ($email === '') {
        $email = 'apply@seasunshineshipping.com.ph';
    }

    $refId = sssi_generate_ref_id('SSSI');
    $nowUtc = gmdate('Y-m-d H:i:s');
    $protectedPii = mc_protect_seafarer_fields($refId, [
        'passport_no' => $passportNo,
        'sirb_no' => $sirbNo,
        'phone_whatsapp' => $phone,
        'email' => $email,
    ], $config);

    if ($protectedPii['passport_blind_idx'] !== null) {
        $dupP = $pdo->prepare('SELECT id FROM seafarers WHERE passport_blind_idx = :p LIMIT 1');
        $dupP->execute([':p' => $protectedPii['passport_blind_idx']]);
        if ($dupP->fetchColumn() !== false) {
            sssi_json_response(409, ['ok' => false, 'error' => 'Duplicate Passport Number already exists in Standby Pool.']);
        }
    }
    if ($protectedPii['sirb_blind_idx'] !== null) {
        $dupS = $pdo->prepare('SELECT id FROM seafarers WHERE sirb_blind_idx = :s LIMIT 1');
        $dupS->execute([':s' => $protectedPii['sirb_blind_idx']]);
        if ($dupS->fetchColumn() !== false) {
            sssi_json_response(409, ['ok' => false, 'error' => 'Duplicate SIRB Number already exists in Standby Pool.']);
        }
    }

    $ins = $pdo->prepare(
        "INSERT INTO seafarers (
            ref_id, anon_code, approval_status, approved_by, approved_at,
            full_name, passport_no, passport_blind_idx, sirb_no, sirb_blind_idx,
            rank_title, department, vessel_class, availability_window, vetting_stage, vetting_score,
            phone_whatsapp, email, email_blind_idx, dpa_consent_at, notes, created_at
         ) VALUES (
            :ref_id, NULL, 'approved', :approved_by, :approved_at,
            :full_name, :passport_no, :passport_blind_idx, :sirb_no, :sirb_blind_idx,
            :rank_title, :department, :vessel_class, :availability_window, 'intake', 0.0,
            :phone_whatsapp, :email, :email_blind_idx, :dpa_consent_at, :notes, :created_at
         )"
    );
    $ins->execute([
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
        ':dpa_consent_at' => $nowUtc,
        ':notes' => $notes,
        ':created_at' => $nowUtc,
    ]);

    $newId = (int) $pdo->lastInsertId();
    mc_audit_log($pdo, 'SEAFARER_CREATE', "{$refId} ({$fullName})", "Added to approved Standby Pool ({$vessel})", (int) $user['id'], (string) $user['name']);

    $rowStmt = $pdo->prepare("SELECT * FROM seafarers WHERE id = :id AND approval_status = 'approved' LIMIT 1");
    $rowStmt->execute([':id' => $newId]);
    $created = $rowStmt->fetch();
    sssi_json_response(201, ['ok' => true, 'seafarer' => mc_format_seafarer_row(is_array($created) ? $created : [])]);
}

$seafarerId = (int) ($input['seafarer_id'] ?? 0);
if ($seafarerId <= 0) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Valid approved seafarer_id is required.']);
}

$existingStmt = $pdo->prepare("SELECT * FROM seafarers WHERE id = :id AND approval_status = 'approved' LIMIT 1");
$existingStmt->execute([':id' => $seafarerId]);
$existing = $existingStmt->fetch();

if (!is_array($existing)) {
    sssi_json_response(404, ['ok' => false, 'error' => 'Approved seafarer not found.']);
}

if ($action === 'advance_stage') {
    $pipeline = array_keys(MC_VETTING_STAGES);
    $idx = array_search((string) $existing['vetting_stage'], $pipeline, true);
    if ($idx === false || $idx >= count($pipeline) - 1) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Seafarer is already at final standby stage or outside pipeline.']);
    }

    $nextStage = $pipeline[$idx + 1];
    $anonCode = $existing['anon_code'];
    if ($nextStage === 'standby' && empty($anonCode)) {
        $anonCode = mc_generate_anon_code($pdo, (string) $existing['vessel_class']);
    }

    $upd = $pdo->prepare(
        "UPDATE seafarers SET vetting_stage = :stage, anon_code = :anon WHERE id = :id AND approval_status = 'approved'"
    );
    $upd->execute([
        ':stage' => $nextStage,
        ':anon' => $anonCode,
        ':id' => $seafarerId,
    ]);

    mc_audit_log(
        $pdo,
        'VETTING_ADVANCE',
        sprintf('%s (%s)', $existing['ref_id'], $existing['full_name']),
        sprintf('Promoted from %s to %s (Anon: %s)', $existing['vetting_stage'], $nextStage, (string) ($anonCode ?? 'pending')),
        (int) $user['id'],
        (string) $user['name']
    );

    $existingStmt->execute([':id' => $seafarerId]);
    sssi_json_response(200, ['ok' => true, 'seafarer' => mc_format_seafarer_row((array) $existingStmt->fetch())]);
}

if ($action === 'update') {
    $stage = trim((string) ($input['vetting_stage'] ?? $existing['vetting_stage']));
    if (!array_key_exists($stage, MC_ALL_STAGES)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid vetting stage.']);
    }

    $decryptedExisting = mc_decrypt_seafarer_row($existing, $config);
    $score = max(0.0, min(5.0, round((float) ($input['vetting_score'] ?? $existing['vetting_score']), 1)));
    $avail = sssi_sanitize_text($input['availability_window'] ?? $existing['availability_window'], 64);
    $notes = sssi_sanitize_text($input['notes'] ?? $existing['notes'], 4000);
    $passportNo = mc_normalize_nullable_str(array_key_exists('passport_no', $input) ? (string) $input['passport_no'] : ($decryptedExisting['passport_no'] ?? null), 64);
    $sirbNo = mc_normalize_nullable_str(array_key_exists('sirb_no', $input) ? (string) $input['sirb_no'] : ($decryptedExisting['sirb_no'] ?? null), 64);

    if (mc_contains_prohibited_fleet_term($notes)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term detected in notes.']);
    }

    $pemeClinic = mc_normalize_nullable_str(array_key_exists('peme_clinic', $input) ? (string) $input['peme_clinic'] : ($existing['peme_clinic'] ?? null), 160);
    $pemeStatus = trim((string) ($input['peme_status'] ?? ($existing['peme_status'] ?? 'pending')));
    if (!in_array($pemeStatus, ['pending', 'fit', 'unfit', 'third_doctor'], true)) {
        $pemeStatus = 'pending';
    }
    $pemeDate = mc_validate_date_or_null(array_key_exists('peme_date', $input) ? (string) $input['peme_date'] : ($existing['peme_date'] ?? null));
    $thirdDoctorLog = sssi_sanitize_text(array_key_exists('third_doctor_log', $input) ? $input['third_doctor_log'] : ($decryptedExisting['third_doctor_log'] ?? ''), 4000);

    $protectedPii = mc_protect_seafarer_fields((string) $existing['ref_id'], [
        'passport_no' => $passportNo,
        'sirb_no' => $sirbNo,
        'third_doctor_log' => $thirdDoctorLog,
    ], $config);

    if ($protectedPii['passport_blind_idx'] !== null) {
        $dupP = $pdo->prepare('SELECT id FROM seafarers WHERE passport_blind_idx = :p AND id != :id LIMIT 1');
        $dupP->execute([':p' => $protectedPii['passport_blind_idx'], ':id' => $seafarerId]);
        if ($dupP->fetchColumn() !== false) {
            sssi_json_response(409, ['ok' => false, 'error' => 'Passport Number conflicts with another seafarer record.']);
        }
    }
    if ($protectedPii['sirb_blind_idx'] !== null) {
        $dupS = $pdo->prepare('SELECT id FROM seafarers WHERE sirb_blind_idx = :s AND id != :id LIMIT 1');
        $dupS->execute([':s' => $protectedPii['sirb_blind_idx'], ':id' => $seafarerId]);
        if ($dupS->fetchColumn() !== false) {
            sssi_json_response(409, ['ok' => false, 'error' => 'SIRB Number conflicts with another seafarer record.']);
        }
    }

    $anonCode = $existing['anon_code'];
    if ($stage === 'standby' && empty($anonCode)) {
        $anonCode = mc_generate_anon_code($pdo, (string) $existing['vessel_class']);
    }

    $upd = $pdo->prepare(
        "UPDATE seafarers
         SET anon_code = :anon_code,
             vetting_stage = :vetting_stage,
             vetting_score = :vetting_score,
             availability_window = :availability_window,
             passport_no = :passport_no,
             passport_blind_idx = :passport_blind_idx,
             sirb_no = :sirb_no,
             sirb_blind_idx = :sirb_blind_idx,
             passport_expiry = :passport_expiry,
             sirb_expiry = :sirb_expiry,
             coc_cop_expiry = :coc_cop_expiry,
             visa_us_expiry = :visa_us_expiry,
             visa_schengen_expiry = :visa_schengen_expiry,
             medical_expiry = :medical_expiry,
             opito_bosiet_expiry = :opito_bosiet_expiry,
             peme_clinic = :peme_clinic,
             peme_status = :peme_status,
             peme_date = :peme_date,
             third_doctor_log = :third_doctor_log,
             notes = :notes
         WHERE id = :id AND approval_status = 'approved'"
    );
    $upd->execute([
        ':anon_code' => $anonCode,
        ':vetting_stage' => $stage,
        ':vetting_score' => $score,
        ':availability_window' => $avail !== '' ? $avail : 'Immediate',
        ':passport_no' => $protectedPii['passport_no'],
        ':passport_blind_idx' => $protectedPii['passport_blind_idx'],
        ':sirb_no' => $protectedPii['sirb_no'],
        ':sirb_blind_idx' => $protectedPii['sirb_blind_idx'],
        ':passport_expiry' => mc_validate_date_or_null(isset($input['passport_expiry']) ? (string) $input['passport_expiry'] : ($existing['passport_expiry'] ?? null)),
        ':sirb_expiry' => mc_validate_date_or_null(isset($input['sirb_expiry']) ? (string) $input['sirb_expiry'] : ($existing['sirb_expiry'] ?? null)),
        ':coc_cop_expiry' => mc_validate_date_or_null(isset($input['coc_cop_expiry']) ? (string) $input['coc_cop_expiry'] : ($existing['coc_cop_expiry'] ?? null)),
        ':visa_us_expiry' => mc_validate_date_or_null(isset($input['visa_us_expiry']) ? (string) $input['visa_us_expiry'] : ($existing['visa_us_expiry'] ?? null)),
        ':visa_schengen_expiry' => mc_validate_date_or_null(isset($input['visa_schengen_expiry']) ? (string) $input['visa_schengen_expiry'] : ($existing['visa_schengen_expiry'] ?? null)),
        ':medical_expiry' => mc_validate_date_or_null(isset($input['medical_expiry']) ? (string) $input['medical_expiry'] : ($existing['medical_expiry'] ?? null)),
        ':opito_bosiet_expiry' => mc_validate_date_or_null(isset($input['opito_bosiet_expiry']) ? (string) $input['opito_bosiet_expiry'] : ($existing['opito_bosiet_expiry'] ?? null)),
        ':peme_clinic' => $pemeClinic,
        ':peme_status' => $pemeStatus,
        ':peme_date' => $pemeDate,
        ':third_doctor_log' => $protectedPii['third_doctor_log'],
        ':notes' => $notes,
        ':id' => $seafarerId,
    ]);

    mc_audit_log(
        $pdo,
        'VETTING_UPDATE',
        sprintf('%s (%s)', $existing['ref_id'], $existing['full_name']),
        sprintf('Updated stage=%s, score=%.1f, peme=%s', $stage, $score, $pemeStatus),
        (int) $user['id'],
        (string) $user['name']
    );

    $existingStmt->execute([':id' => $seafarerId]);
    sssi_json_response(200, ['ok' => true, 'seafarer' => mc_format_seafarer_row((array) $existingStmt->fetch())]);
}

sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported action.']);
