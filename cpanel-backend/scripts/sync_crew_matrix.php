<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Nightly Standby Crew Matrix CRM Sync
 * CLI-ONLY cPanel Cron Job:
 * 0 2 * * * /usr/local/bin/php /home/<cpanel_user>/public_html/scripts/sync_crew_matrix.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    exit(1);
}

require_once dirname(__DIR__) . '/api/_bootstrap.php';

$config = sssi_load_config();
$syncUrl = (string) ($config['CRM_SYNC_API_URL'] ?? '');
$apiKey = (string) ($config['CRM_API_KEY'] ?? '');
$targetFile = (string) ($config['CREW_MATRIX_DATA_FILE'] ?? '');

if (sssi_is_placeholder($syncUrl)) {
    fwrite(STDERR, "[SSSI Cron] CRM_SYNC_API_URL is not configured yet. Skipping live sync.\n");
    exit(0);
}

if ($targetFile === '') {
    fwrite(STDERR, "[SSSI Cron] CREW_MATRIX_DATA_FILE is empty. Aborting.\n");
    exit(1);
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "[SSSI Cron] PHP cURL extension is required.\n");
    exit(1);
}

$ch = curl_init($syncUrl);
if ($ch === false) {
    fwrite(STDERR, "[SSSI Cron] Failed to initialize cURL.\n");
    exit(1);
}

$headers = [
    'Accept: application/json',
    'User-Agent: SSSI-CrewMatrix-Sync/1.0',
];
if (!sssi_is_placeholder($apiKey)) {
    $headers[] = 'Authorization: Bearer ' . sssi_sanitize_header($apiKey);
    $headers[] = 'X-API-Key: ' . sssi_sanitize_header($apiKey);
}

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);

$rawBody = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr = curl_error($ch);
curl_close($ch);

if (!is_string($rawBody) || $httpCode < 200 || $httpCode >= 300) {
    sssi_log_event($config, 'cron-sync', 'CRM Crew Matrix fetch failed', [
        'http_code' => $httpCode,
        'curl_error' => $curlErr,
    ]);
    fwrite(STDERR, "[SSSI Cron] CRM fetch failed (HTTP {$httpCode}).\n");
    exit(1);
}

$decoded = json_decode($rawBody, true);
if (!is_array($decoded)) {
    sssi_log_event($config, 'cron-sync', 'CRM response was not valid JSON');
    fwrite(STDERR, "[SSSI Cron] Invalid JSON payload from CRM.\n");
    exit(1);
}

$candidateRows = isset($decoded['crew']) && is_array($decoded['crew'])
    ? $decoded['crew']
    : $decoded;

// Strict 9-key non-PII allowlist + approved 7-vessel allowlist
$sanitizedRows = sssi_filter_crew_matrix_rows($candidateRows);

$targetDir = dirname($targetFile);
if (!sssi_ensure_private_dir($targetDir)) {
    fwrite(STDERR, "[SSSI Cron] Target directory is not writable: {$targetDir}\n");
    exit(1);
}

$outputPayload = json_encode([
    'synced_at' => gmdate('c'),
    'count' => count($sanitizedRows),
    'crew' => $sanitizedRows,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

if (!is_string($outputPayload)) {
    fwrite(STDERR, "[SSSI Cron] JSON encode failed.\n");
    exit(1);
}

// Atomic write: write temp file then rename into place
$tmpFile = $targetFile . '.tmp.' . bin2hex(random_bytes(8));
if (file_put_contents($tmpFile, $outputPayload . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "[SSSI Cron] Failed to write temporary sync file.\n");
    exit(1);
}
@chmod($tmpFile, 0640);

if (!rename($tmpFile, $targetFile)) {
    @unlink($tmpFile);
    fwrite(STDERR, "[SSSI Cron] Atomic rename failed.\n");
    exit(1);
}

sssi_log_event($config, 'cron-sync', 'Nightly Standby Crew Matrix sync succeeded', [
    'count' => count($sanitizedRows),
]);
fwrite(STDOUT, '[SSSI Cron] Synced ' . count($sanitizedRows) . " anonymized standby crew entries.\n");
exit(0);
