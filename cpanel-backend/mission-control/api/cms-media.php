<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Authenticated CMS Cover Image Streamer
 * Enables editors to preview cover images on draft/scheduled articles under img-src 'self' CSP.
 */

require_once dirname(__DIR__) . '/_auth.php';

require_permission('cms.publish', false);

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$filename = trim((string) ($_GET['f'] ?? ''));
if (preg_match('/^[a-f0-9]{32}\.(jpg|jpeg|png|webp)$/', $filename) !== 1) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid media identifier.';
    exit;
}

$config = sssi_load_config();
$uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
$baseDir = $uploadDir . DIRECTORY_SEPARATOR . 'cms_media';
$filePath = $baseDir . DIRECTORY_SEPARATOR . $filename;

$realBase = realpath($baseDir);
$realFile = realpath($filePath);
if ($realBase === false || $realFile === false || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Media file not found.';
    exit;
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = $finfo !== false ? (string) finfo_file($finfo, $realFile) : '';
if ($finfo !== false) {
    finfo_close($finfo);
}

$allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
if (!in_array($mime, $allowedMimes, true)) {
    http_response_code(403);
    exit;
}

$size = filesize($realFile);
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
if (is_int($size) && $size > 0) {
    header('Content-Length: ' . $size);
}
readfile($realFile);
exit;
