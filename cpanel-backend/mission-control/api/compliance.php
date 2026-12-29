<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Consolidated Compliance Dashboard API
 * Strictly governed by live RBAC permission: compliance.manage
 *
 * Covers:
 * - RA 10173 Data Privacy Request execution (PII scrub & CV purge)
 * - RA 12021 Sec. 57 Medical & Third-Doctor Audit updates
 * - HMAC-SHA512 Tamper-Evident Audit Chain cryptographic verification
 * - Audit Vault CSV & Compliance Summary CSV exports
 */

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

$config = sssi_load_config();
$pdo = sssi_db($config);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    sssi_set_json_headers(false);
    require_permission('compliance.manage', true, $pdo);
    $reqs = $pdo->query('SELECT * FROM privacy_requests ORDER BY created_at DESC, id DESC')->fetchAll();
    $logs = $pdo->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 300')->fetchAll();
    $logins = $pdo->query('SELECT * FROM login_attempts ORDER BY attempted_at DESC, id DESC LIMIT 100')->fetchAll();
    $chain = mc_verify_audit_chain($pdo, $config);
    sssi_json_response(200, [
        'ok' => true,
        'privacy_requests' => $reqs,
        'audit_logs' => $logs,
        'login_attempts' => $logins,
        'chain_integrity' => $chain,
    ]);
}

if ($method !== 'POST') {
    sssi_set_json_headers(false);
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? sssi_read_json_body() : $_POST;
$action = trim((string) ($input['action'] ?? ''));

$isCsvExport = in_array($action, ['export_audit_csv', 'export_compliance_report_csv'], true);
$user = require_permission('compliance.manage', !$isCsvExport, $pdo);
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, !$isCsvExport);

if ($action === 'export_audit_csv') {
    mc_audit_log(
        $pdo,
        'AUDIT_EXPORT',
        'audit_logs',
        'Exported RA 10173 Audit Vault CSV',
        (int) $user['id'],
        (string) $user['name']
    );

    $logs = $pdo->query('SELECT created_at, actor_label, action, target, details, ip_address, row_hmac FROM audit_logs ORDER BY id DESC LIMIT 5000')->fetchAll();
    $filename = 'SSSI_RA10173_Audit_Vault_' . gmdate('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, ['Timestamp_UTC', 'Staff_Actor', 'Action', 'Target', 'Details', 'IP_Address', 'HMAC_Prefix']);
        foreach ($logs as $l) {
            fputcsv($out, [
                mc_sanitize_csv_cell((string) $l['created_at']),
                mc_sanitize_csv_cell((string) $l['actor_label']),
                mc_sanitize_csv_cell((string) $l['action']),
                mc_sanitize_csv_cell((string) $l['target']),
                mc_sanitize_csv_cell((string) ($l['details'] ?? '')),
                mc_sanitize_csv_cell((string) ($l['ip_address'] ?? '')),
                mc_sanitize_csv_cell(substr((string) ($l['row_hmac'] ?? ''), 0, 16)),
            ]);
        }
        fclose($out);
    }
    exit;
}

if ($action === 'export_compliance_report_csv') {
    mc_audit_log(
        $pdo,
        'COMPLIANCE_REPORT_EXPORT',
        'consolidated_compliance',
        'Exported Consolidated Compliance & Regulatory Audit CSV',
        (int) $user['id'],
        (string) $user['name']
    );

    $openDpo = (int) $pdo->query("SELECT COUNT(*) FROM privacy_requests WHERE status != 'resolved'")->fetchColumn();
    $dmwRows = $pdo->query('SELECT principal_name, country, vessel_count, deadline_150_day, stage FROM dmw_accreditations ORDER BY deadline_150_day ASC')->fetchAll();
    $sfRows = $pdo->query(
        "SELECT ref_id, anon_code, rank_title, vessel_class, peme_status, peme_clinic, peme_date,
                passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry, visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
         FROM seafarers
         WHERE approval_status = 'approved'
         ORDER BY id DESC"
    )->fetchAll();
    $chain = mc_verify_audit_chain($pdo, $config);

    $filename = 'SSSI_Compliance_Audit_Report_' . gmdate('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, ['Category', 'Reference', 'Subject', 'Status', 'Detail']);
        fputcsv($out, ['STATUTORY', 'POEA-043-SB-060221-R-MLC', 'DMW / POEA License', 'VERIFIED', 'MLC 2006 & STCW SRPS']);
        fputcsv($out, ['STATUTORY', 'PH187-QC / TQCSI (JAS-ANZ & IAF)', 'TQCSI ISO 9001:2015', 'VERIFIED', 'Provision of crew manning services (Valid until 23 Oct 2029)']);
        fputcsv($out, ['STATUTORY', 'MARINA MC DS-2020-02', 'MARINA Compliance', 'VERIFIED', 'STCW Certification Tracking']);
        fputcsv($out, ['RA_10173', 'DPO-QUEUE', 'Open Data Privacy Tickets', (string) $openDpo, 'dpo@seasunshineshipping.com.ph']);
        fputcsv($out, ['SECURITY', 'AUDIT-CHAIN', 'HMAC-SHA512 Audit Chain', $chain['verified'] ? 'VERIFIED' : 'ALERT', sprintf('%d/%d rows verified', $chain['checked_rows'], $chain['total_rows'])]);

        foreach ($dmwRows as $d) {
            fputcsv($out, [
                'DMW_2026_150D',
                mc_sanitize_csv_cell((string) $d['deadline_150_day']),
                mc_sanitize_csv_cell((string) $d['principal_name'] . ' (' . $d['country'] . ')'),
                mc_sanitize_csv_cell(strtoupper((string) $d['stage'])),
                mc_sanitize_csv_cell((string) $d['vessel_count'] . ' vessel(s)'),
            ]);
        }

        foreach ($sfRows as $sf) {
            $summary = mc_seafarer_expiry_summary($sf);
            $peme = (string) ($sf['peme_status'] ?? 'pending');
            if ($peme !== 'fit' || in_array($summary['status'], ['red', 'amber'], true)) {
                fputcsv($out, [
                    'RA_12021_AND_DOCS',
                    mc_sanitize_csv_cell((string) ($sf['anon_code'] ?: $sf['ref_id'])),
                    mc_sanitize_csv_cell((string) $sf['rank_title'] . ' — ' . $sf['vessel_class']),
                    mc_sanitize_csv_cell('PEME:' . strtoupper($peme) . ' | DOCS:' . strtoupper($summary['status'])),
                    mc_sanitize_csv_cell($summary['worst_doc'] !== '' ? ($summary['worst_doc'] . ' (' . $summary['min_days'] . 'd)') : 'Medical review pending'),
                ]);
            }
        }
        fclose($out);
    }
    exit;
}

sssi_set_json_headers(false);

if ($action === 'verify_audit_chain') {
    $chain = mc_verify_audit_chain($pdo, $config);
    mc_audit_log(
        $pdo,
        'AUDIT_CHAIN_VERIFY',
        'audit_logs',
        sprintf(
            'Result=%s, checked=%d/%d, broken=%d',
            $chain['verified'] ? 'VERIFIED' : 'TAMPER_ALERT',
            $chain['checked_rows'],
            $chain['total_rows'],
            count($chain['broken_ids'])
        ),
        (int) $user['id'],
        (string) $user['name']
    );
    sssi_json_response(200, ['ok' => true, 'chain' => $chain]);
}

if ($action === 'update_medical_audit') {
    $sfId = (int) ($input['seafarer_id'] ?? 0);
    $stmt = $pdo->prepare(
        "SELECT id, ref_id, anon_code, full_name, peme_status
         FROM seafarers
         WHERE id = :id AND approval_status = 'approved'
         LIMIT 1"
    );
    $stmt->execute([':id' => $sfId]);
    $sf = $stmt->fetch();
    if (!is_array($sf)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'Approved seafarer record not found.']);
    }

    $pemeStatus = trim((string) ($input['peme_status'] ?? 'pending'));
    if (!in_array($pemeStatus, ['pending', 'fit', 'unfit', 'third_doctor'], true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid RA 12021 PEME status value.']);
    }

    $pemeClinic = mc_normalize_nullable_str(isset($input['peme_clinic']) ? (string) $input['peme_clinic'] : null, 160);
    $pemeDate = mc_validate_date_or_null(isset($input['peme_date']) ? (string) $input['peme_date'] : null);
    $medicalExpiry = mc_validate_date_or_null(isset($input['medical_expiry']) ? (string) $input['medical_expiry'] : null);
    $rawThirdDoctor = isset($input['third_doctor_log']) ? (string) $input['third_doctor_log'] : '';

    $protected = mc_protect_seafarer_fields((string) $sf['ref_id'], [
        'third_doctor_log' => $rawThirdDoctor,
    ], $config);

    $upd = $pdo->prepare(
        'UPDATE seafarers
         SET peme_status = :ps,
             peme_clinic = :pc,
             peme_date = :pd,
             medical_expiry = :me,
             third_doctor_log = :td
         WHERE id = :id'
    );
    $upd->execute([
        ':ps' => $pemeStatus,
        ':pc' => $pemeClinic,
        ':pd' => $pemeDate,
        ':me' => $medicalExpiry,
        ':td' => $protected['third_doctor_log'] ?? null,
        ':id' => $sfId,
    ]);

    mc_audit_log(
        $pdo,
        'RA12021_MEDICAL_AUDIT',
        (string) ($sf['anon_code'] ?: $sf['ref_id']),
        sprintf('Updated PEME status=%s, clinic=%s, medical_expiry=%s', $pemeStatus, $pemeClinic ?? 'n/a', $medicalExpiry ?? 'n/a'),
        (int) $user['id'],
        (string) $user['name']
    );

    sssi_json_response(200, [
        'ok' => true,
        'seafarer_id' => $sfId,
        'peme_status' => $pemeStatus,
        'peme_clinic' => $pemeClinic,
        'peme_date' => $pemeDate,
        'medical_expiry' => $medicalExpiry,
    ]);
}

$reqId = (int) ($input['request_id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM privacy_requests WHERE id = :id LIMIT 1');
$stmt->execute([':id' => $reqId]);
$req = $stmt->fetch();
if (!is_array($req)) {
    sssi_json_response(404, ['ok' => false, 'error' => 'Privacy request ticket not found.']);
}

$nowUtc = gmdate('Y-m-d H:i:s');

if ($action === 'execute_deletion') {
    $sf = null;
    if (!empty($req['target_seafarer_id'])) {
        $sfStmt = $pdo->prepare('SELECT id, ref_id, cv_filename FROM seafarers WHERE id = :id LIMIT 1');
        $sfStmt->execute([':id' => (int) $req['target_seafarer_id']]);
        $sf = $sfStmt->fetch() ?: null;
    } elseif (!empty($req['requester_email'])) {
        $emailIdx = sssi_blind_index((string) $req['requester_email'], 'email', $config);
        if ($emailIdx !== null) {
            $sfStmt = $pdo->prepare('SELECT id, ref_id, cv_filename FROM seafarers WHERE email_blind_idx = :idx LIMIT 1');
            $sfStmt->execute([':idx' => $emailIdx]);
            $sf = $sfStmt->fetch() ?: null;
        }
        if ($sf === null) {
            $sfStmt = $pdo->prepare('SELECT id, ref_id, cv_filename FROM seafarers WHERE LOWER(email) = LOWER(:em) LIMIT 1');
            $sfStmt->execute([':em' => (string) $req['requester_email']]);
            $sf = $sfStmt->fetch() ?: null;
        }
    }

    $cvPurged = false;
    if (is_array($sf)) {
        $cvFile = trim((string) ($sf['cv_filename'] ?? ''));
        if ($cvFile !== '') {
            $safeName = basename($cvFile);
            $uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
            $realDir = $uploadDir !== '' ? realpath($uploadDir) : false;
            $realTarget = ($realDir !== false) ? realpath($realDir . DIRECTORY_SEPARATOR . $safeName) : false;
            if ($realDir !== false && $realTarget !== false && str_starts_with($realTarget, $realDir . DIRECTORY_SEPARATOR) && is_file($realTarget)) {
                $cvPurged = @unlink($realTarget);
            }
        }

        $scrub = $pdo->prepare(
            "UPDATE seafarers
             SET anon_code = NULL,
                 approval_status = 'rejected',
                 vetting_stage = 'archived',
                 rejection_note = 'RA 10173 Erasure Executed',
                 full_name = '[REDACTED - RA 10173]',
                 passport_no = NULL,
                 passport_blind_idx = NULL,
                 sirb_no = NULL,
                 sirb_blind_idx = NULL,
                 phone_whatsapp = '[PURGED]',
                 email = :redacted_email,
                 email_blind_idx = NULL,
                 cv_filename = NULL,
                 peme_clinic = NULL,
                 third_doctor_log = NULL,
                 notes = '[RA 10173 ERASURE EXECUTED]'
             WHERE id = :id"
        );
        $scrub->execute([
            ':redacted_email' => 'purged-' . (int) $sf['id'] . '@redacted.invalid',
            ':id' => (int) $sf['id'],
        ]);
    }

    $pdo->prepare("UPDATE privacy_requests SET status = 'resolved', resolved_by = :rb, resolved_at = :ra WHERE id = :id")
        ->execute([':rb' => (int) $user['id'], ':ra' => $nowUtc, ':id' => $reqId]);

    mc_audit_log(
        $pdo,
        'DPO_DELETION',
        sprintf('%s (%s)', $req['ref_code'], $req['requester_name']),
        sprintf('RA 10173 PII scrubbed, CV purged=%s, removed from Public Matrix', $cvPurged ? 'yes' : 'none'),
        (int) $user['id'],
        (string) $user['name']
    );

    sssi_json_response(200, ['ok' => true, 'cv_purged' => $cvPurged]);
}

if ($action === 'resolve_ticket') {
    $pdo->prepare("UPDATE privacy_requests SET status = 'resolved', resolved_by = :rb, resolved_at = :ra WHERE id = :id")
        ->execute([':rb' => (int) $user['id'], ':ra' => $nowUtc, ':id' => $reqId]);

    mc_audit_log(
        $pdo,
        'DPO_RESOLVE',
        sprintf('%s (%s)', $req['ref_code'], $req['request_type']),
        'Marked RA 10173 privacy request resolved',
        (int) $user['id'],
        (string) $user['name']
    );
    sssi_json_response(200, ['ok' => true]);
}

sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported compliance action.']);
