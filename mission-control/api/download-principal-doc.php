<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Stream-Decrypt Principal Onboarding Document
 * Decrypts SSSIQCV1 (HKDF-SHA512 + AES-256-GCM) documents in memory from outside public_html.
 */

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_require_method('GET');
$config = sssi_load_config();
$pdo = sssi_db($config);
$user = require_any_permission(['rfq.view_match', 'compliance.manage'], false, $pdo);

$docId = (int) ($_GET['id'] ?? 0);
if ($docId <= 0) {
    http_response_code(400);
    echo 'Invalid document ID.';
    exit;
}

$stmt = $pdo->prepare(
    'SELECT d.id, d.application_id, d.doc_type, d.original_label, d.stored_filename, d.mime_type,
            p.app_code, p.company_name
     FROM principal_documents d
     INNER JOIN principal_applications p ON p.id = d.application_id
     WHERE d.id = :id
     LIMIT 1'
);
$stmt->execute([':id' => $docId]);
$row = $stmt->fetch();

if (!is_array($row) || empty($row['stored_filename'])) {
    http_response_code(404);
    echo 'Onboarding document record not found.';
    exit;
}

$safeFilename = basename((string) $row['stored_filename']);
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
    echo 'Onboarding document missing from secure outside-webroot storage.';
    exit;
}

$rawStored = file_get_contents($realFile);
if (!is_string($rawStored)) {
    http_response_code(500);
    echo 'Unable to read stored onboarding document.';
    exit;
}

$isEncrypted = str_starts_with($rawStored, SSSI_PQ_FILE_MAGIC);
if ($isEncrypted) {
    try {
        $aad = 'principal_doc:' . (string) $row['app_code'] . ':' . (string) $row['doc_type'];
        $outputBytes = sssi_decrypt_file_gcm($rawStored, $aad, $config);
    } catch (Throwable) {
        http_response_code(500);
        echo 'Unable to decrypt onboarding document from vault.';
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
    'PRINCIPAL_DOC_DOWNLOAD',
    sprintf('%s (%s)', $row['app_code'], $row['doc_type']),
    sprintf('Streamed onboarding doc for %s (encrypted=%s)', $row['company_name'], $isEncrypted ? 'yes' : 'no'),
    (int) $user['id'],
    (string) $user['name']
);

$downloadName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($row['original_label'] ?: ($row['doc_type'] . '.pdf')));
if ($downloadName === '' || $downloadName === null) {
    $downloadName = 'principal_doc.pdf';
}

header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="' . $downloadName . '"');
header('Content-Length: ' . strlen($outputBytes));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
echo $outputBytes;
