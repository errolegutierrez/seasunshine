<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$user = require_permission('intake.review_approve', true);
sssi_require_method('POST');

$input = sssi_read_json_body();
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? ''));
$seafarerId = (int) ($input['seafarer_id'] ?? 0);

if ($seafarerId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Invalid intake review action or seafarer ID.']);
}

$config = sssi_load_config();
$pdo = sssi_db($config);

$stmt = $pdo->prepare(
    "SELECT id, ref_id, full_name, approval_status, cv_filename
     FROM seafarers
     WHERE id = :id AND approval_status = 'pending_ops'
     LIMIT 1"
);
$stmt->execute([':id' => $seafarerId]);
$record = $stmt->fetch();

if (!is_array($record)) {
    sssi_json_response(404, ['ok' => false, 'error' => 'Quarantined seafarer record not found or already processed.']);
}

$nowUtc = gmdate('Y-m-d H:i:s');

if ($action === 'approve') {
    $upd = $pdo->prepare(
        "UPDATE seafarers
         SET approval_status = 'approved',
             approved_by = :approved_by,
             approved_at = :approved_at,
             vetting_stage = 'intake'
         WHERE id = :id AND approval_status = 'pending_ops'"
    );
    $upd->execute([
        ':approved_by' => (int) $user['id'],
        ':approved_at' => $nowUtc,
        ':id' => $seafarerId,
    ]);

    mc_audit_log(
        $pdo,
        'INTAKE_APPROVED',
        sprintf('%s (%s)', $record['ref_id'], $record['full_name']),
        'Approved from Ops Quarantine Gate into Stage 1 (intake)',
        (int) $user['id'],
        (string) $user['name']
    );

    sssi_json_response(200, [
        'ok' => true,
        'seafarer_id' => $seafarerId,
        'approval_status' => 'approved',
    ]);
}

// Reject & Purge CV
$rejectionNote = sssi_sanitize_text($input['rejection_note'] ?? '', 500);
if ($rejectionNote === '') {
    sssi_json_response(422, ['ok' => false, 'error' => 'A rejection reason is mandatory.']);
}

$purgedFile = false;
$cvFile = trim((string) ($record['cv_filename'] ?? ''));
if ($cvFile !== '') {
    $safeName = basename($cvFile);
    $uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
    if ($uploadDir !== '' && is_dir($uploadDir)) {
        $realUploadDir = realpath($uploadDir);
        $targetPath = $uploadDir . '/' . $safeName;
        $realTarget = realpath($targetPath);
        if (
            $realUploadDir !== false &&
            $realTarget !== false &&
            str_starts_with($realTarget, $realUploadDir . DIRECTORY_SEPARATOR) &&
            is_file($realTarget)
        ) {
            $purgedFile = @unlink($realTarget);
        }
    }
}

$upd = $pdo->prepare(
    "UPDATE seafarers
     SET approval_status = 'rejected',
         approved_by = :approved_by,
         approved_at = :approved_at,
         rejection_note = :rejection_note,
         cv_filename = NULL
     WHERE id = :id AND approval_status = 'pending_ops'"
);
$upd->execute([
    ':approved_by' => (int) $user['id'],
    ':approved_at' => $nowUtc,
    ':rejection_note' => $rejectionNote,
    ':id' => $seafarerId,
]);

mc_audit_log(
    $pdo,
    'INTAKE_REJECTED_PURGED',
    sprintf('%s (%s)', $record['ref_id'], $record['full_name']),
    sprintf('Rejected (%s). CV purged from sssi_uploads: %s', $rejectionNote, $purgedFile ? 'yes' : 'none/missing'),
    (int) $user['id'],
    (string) $user['name']
);

sssi_json_response(200, [
    'ok' => true,
    'seafarer_id' => $seafarerId,
    'approval_status' => 'rejected',
    'cv_purged' => $purgedFile,
]);
