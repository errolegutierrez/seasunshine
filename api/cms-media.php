<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Public CMS Cover Image Streamer
 * Serves validated cover images stored outside webroot (UPLOAD_DIR/cms_media/)
 * ONLY when attached to a publicly visible (published or due scheduled) article.
 */

require_once __DIR__ . '/_bootstrap.php';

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
$canonicalUrl = '/api/cms-media.php?f=' . $filename;

try {
    $pdo = sssi_db($config);
    $stmt = $pdo->prepare(
        "SELECT 1 FROM cms_posts
         WHERE cover_image_url = :url
           AND (
             status = 'published'
             OR (status = 'scheduled' AND published_at IS NOT NULL AND published_at <= UTC_TIMESTAMP())
           )
         LIMIT 1"
    );
    $stmt->execute([':url' => $canonicalUrl]);
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Media not found.';
        exit;
    }
} catch (Throwable) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Media unavailable.';
    exit;
}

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
header('Cache-Control: public, max-age=31536000, immutable');
if (is_int($size) && $size > 0) {
    header('Content-Length: ' . $size);
}
readfile($realFile);
exit;
