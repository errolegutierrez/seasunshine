<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';

sssi_require_method('GET');
$config = sssi_load_config();
$pdo = sssi_db($config);

$id = (int) ($_GET['id'] ?? 0);
$isQuarantine = ((string) ($_GET['quarantine'] ?? '')) === '1';

if ($isQuarantine) {
    $user = require_permission('intake.review_approve', false, $pdo);
    $stmt = $pdo->prepare(
        "SELECT id, ref_id, full_name, cv_filename
         FROM seafarers
         WHERE id = :id AND approval_status = 'pending_ops'
         LIMIT 1"
    );
} else {
    $user = require_permission('pool.download_cv', false, $pdo);
    $stmt = $pdo->prepare(
        "SELECT id, ref_id, full_name, cv_filename
         FROM seafarers
         WHERE id = :id AND approval_status = 'approved'
         LIMIT 1"
    );
}

if ($id <= 0) {
    http_response_code(400);
    echo 'Invalid seafarer ID.';
    exit;
}

$stmt->execute([':id' => $id]);
$row = $stmt->fetch();

if (!is_array($row) || empty($row['cv_filename'])) {
    http_response_code(404);
    echo 'CV file record not found.';
    exit;
}

$safeFilename = basename((string) $row['cv_filename']);
$uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
$realUploadDir = $uploadDir !== '' ? realpath($uploadDir) : false;
$realFile = ($realUploadDir !== false) ? realpath($realUploadDir . DIRECTORY_SEPARATOR . $safeFilename) : false;

if (
    $realUploadDir === false ||
    $realFile === false ||
    !str_starts_with($realFile, $realUploadDir . DIRECTORY_SEPARATOR) ||
    !is_file($realFile) ||
    !is_readable($realFile)
) {
    http_response_code(404);
    echo 'CV file missing from secure outside-webroot storage.';
    exit;
}

$rawStored = file_get_contents($realFile);
if (!is_string($rawStored)) {
    http_response_code(500);
    echo 'Unable to read stored CV.';
    exit;
}

if (str_starts_with($rawStored, SSSI_PQ_FILE_MAGIC)) {
    try {
        $outputBytes = sssi_decrypt_file_gcm($rawStored, (string) $row['ref_id'], $config);
    } catch (Throwable) {
        http_response_code(500);
        echo 'Unable to decrypt CV from vault.';
        exit;
    }
} else {
    $outputBytes = $rawStored;
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = $finfo !== false ? (string) finfo_buffer($finfo, $outputBytes) : 'application/octet-stream';
if ($finfo !== false) {
    finfo_close($finfo);
}

$allowedMimes = ['application/pdf', 'image/jpeg', 'image/png'];
if (!in_array($mime, $allowedMimes, true)) {
    $mime = 'application/octet-stream';
}

mc_audit_log(
    $pdo,
    'CV_DOWNLOAD',
    sprintf('%s (%s)', $row['ref_id'], $safeFilename),
    sprintf('Streamed outside-webroot CV for %s (encrypted=%s, quarantine=%s)', $row['full_name'], str_starts_with($rawStored, SSSI_PQ_FILE_MAGIC) ? 'yes' : 'no', $isQuarantine ? 'yes' : 'no'),
    (int) $user['id'],
    (string) $user['name']
);

$cleanBase = preg_replace('/\.enc$/i', '', $safeFilename) ?? $safeFilename;
$downloadName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $row['ref_id'] . '_' . $cleanBase);
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) strlen($outputBytes));
header('Content-Disposition: inline; filename="' . $downloadName . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

echo $outputBytes;
exit;
