<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

$config = sssi_load_config();
$pdo = sssi_db($config);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    sssi_set_json_headers(false);
    require_permission('compliance.manage', true, $pdo);
    $reqs = $pdo->query('SELECT * FROM privacy_requests ORDER BY created_at DESC, id DESC')->fetchAll();
    $logs = $pdo->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 250')->fetchAll();
    sssi_json_response(200, ['ok' => true, 'privacy_requests' => $reqs, 'audit_logs' => $logs]);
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

$user = require_permission('compliance.manage', $action !== 'export_audit_csv', $pdo);
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, $action !== 'export_audit_csv');

if ($action === 'export_audit_csv') {
    $logs = $pdo->query('SELECT created_at, actor_label, action, target, details, ip_address FROM audit_logs ORDER BY id DESC LIMIT 5000')->fetchAll();
    $filename = 'SSSI_RA10173_Audit_Vault_' . gmdate('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, ['Timestamp_UTC', 'Staff_Actor', 'Action', 'Target', 'Details', 'IP_Address']);
        foreach ($logs as $l) {
            fputcsv($out, [
                mc_sanitize_csv_cell((string) $l['created_at']),
                mc_sanitize_csv_cell((string) $l['actor_label']),
                mc_sanitize_csv_cell((string) $l['action']),
                mc_sanitize_csv_cell((string) $l['target']),
                mc_sanitize_csv_cell((string) ($l['details'] ?? '')),
                mc_sanitize_csv_cell((string) ($l['ip_address'] ?? '')),
            ]);
        }
        fclose($out);
    }
    exit;
}

sssi_set_json_headers(false);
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
