<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — CLI-Only Nightly Post-Quantum AES-256-GCM Off-Site Backup Cron
 * Dumps MySQL, archives outside-webroot sssi_uploads/, encrypts with HKDF-SHA512 + OpenSSL AES-256-GCM,
 * and uploads via AWS SigV4 to S3 / Backblaze B2.
 *
 * Usage:
 *   php cpanel-backend/scripts/encrypted_backup_cron.php
 *   php cpanel-backend/scripts/encrypted_backup_cron.php --dry-run
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: CLI execution only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/api/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_auth.php';

$options = getopt('', ['dry-run']);
$dryRun = array_key_exists('dry-run', $options);
$config = sssi_load_config();

const SSSI_PQ_BACKUP_MAGIC = 'SSSIQBK1';

function sssi_encrypt_backup_gcm(string $plaintext, string $rawKey, string $aad): string
{
    $rootKey = sssi_derive_binary_secret($rawKey, 'offsite-backup');
    $salt = random_bytes(32);
    $iv = random_bytes(12);
    $encKey = hash_hkdf('sha512', $rootKey, 32, 'backup-gcm:' . $aad, $salt);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if (!is_string($cipher) || strlen($tag) !== 16) {
        throw new RuntimeException('OpenSSL AES-256-GCM backup encryption failed.');
    }
    return SSSI_PQ_BACKUP_MAGIC . $salt . $iv . $tag . $cipher;
}

function sssi_decrypt_backup_gcm(string $blob, string $rawKey, string $aad): string
{
    $magicLen = strlen(SSSI_PQ_BACKUP_MAGIC);
    if (!str_starts_with($blob, SSSI_PQ_BACKUP_MAGIC) || strlen($blob) < ($magicLen + 60)) {
        throw new RuntimeException('Invalid encrypted backup header.');
    }
    $rootKey = sssi_derive_binary_secret($rawKey, 'offsite-backup');
    $salt = substr($blob, $magicLen, 32);
    $iv = substr($blob, $magicLen + 32, 12);
    $tag = substr($blob, $magicLen + 44, 16);
    $cipher = substr($blob, $magicLen + 60);
    $encKey = hash_hkdf('sha512', $rootKey, 32, 'backup-gcm:' . $aad, $salt);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if (!is_string($plain)) {
        throw new RuntimeException('AES-256-GCM backup authentication or decryption failed.');
    }
    return $plain;
}

/**
 * Build AWS SigV4 Authorization + x-amz-* headers for S3 / Backblaze B2 PUT.
 *
 * @return array<int, string>
 */
function sssi_build_sigv4_headers(
    string $endpointUrl,
    string $region,
    string $bucket,
    string $objectKey,
    string $accessKey,
    string $secretKey,
    string $payloadSha256,
    int $contentLength
): array {
    $parsed = parse_url(rtrim($endpointUrl, '/'));
    $host = (string) ($parsed['host'] ?? 's3.us-west-004.backblazeb2.com');
    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');
    $canonicalUri = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($objectKey, '/'))));
    $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadSha256}\nx-amz-date:{$amzDate}\n";
    $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "PUT\n{$canonicalUri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadSha256}";

    $scope = "{$dateStamp}/{$region}/s3/aws4_request";
    $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n" . hash('sha256', $canonicalRequest);

    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $auth = sprintf(
        'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
        $accessKey,
        $scope,
        $signedHeaders,
        $signature
    );

    return [
        'Host: ' . $host,
        'x-amz-date: ' . $amzDate,
        'x-amz-content-sha256: ' . $payloadSha256,
        'Content-Type: application/octet-stream',
        'Content-Length: ' . $contentLength,
        'Authorization: ' . $auth,
    ];
}

if ($dryRun) {
    $testKey = !sssi_is_placeholder($config['BACKUP_ENCRYPTION_KEY'] ?? '')
        ? (string) $config['BACKUP_ENCRYPTION_KEY']
        : bin2hex(random_bytes(32));
    $sample = 'SSSI-PQ-BACKUP-DRY-RUN-' . gmdate('c');
    $testObjectKey = 'sssi-backups/dry-run/test.tar.gz.enc';
    $encrypted = sssi_encrypt_backup_gcm($sample, $testKey, $testObjectKey);
    $decrypted = sssi_decrypt_backup_gcm($encrypted, $testKey, $testObjectKey);
    $roundTripOk = ($decrypted === $sample);
    $sha512Digest = hash('sha512', $encrypted);

    $sigHeaders = sssi_build_sigv4_headers(
        'https://s3.us-west-004.backblazeb2.com',
        'us-west-004',
        'sssi-backups',
        $testObjectKey,
        'DRY_RUN_KEY',
        'DRY_RUN_SECRET',
        hash('sha256', $encrypted),
        strlen($encrypted)
    );

    $mysqldumpBin = trim((string) shell_exec('command -v mysqldump || true'));
    $tarBin = trim((string) shell_exec('command -v tar || true'));

    echo json_encode([
        'ok' => $roundTripOk,
        'dry_run' => true,
        'cipher' => 'HKDF-SHA512 + AES-256-GCM',
        'aes256_gcm_roundtrip' => $roundTripOk ? 'PASS' : 'FAIL',
        'sha512_manifest_len' => strlen($sha512Digest),
        'sigv4_header_count' => count($sigHeaders),
        'openssl_available' => function_exists('openssl_encrypt'),
        'curl_available' => function_exists('curl_init'),
        'mysqldump_path' => $mysqldumpBin !== '' ? $mysqldumpBin : 'not_found_in_local_env',
        'tar_path' => $tarBin !== '' ? $tarBin : 'not_found',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($roundTripOk ? 0 : 1);
}

$backupKey = (string) ($config['BACKUP_ENCRYPTION_KEY'] ?? '');
$s3Endpoint = rtrim((string) ($config['BACKUP_S3_ENDPOINT'] ?? ''), '/');
$s3Region = (string) ($config['BACKUP_S3_REGION'] ?? 'us-east-1');
$s3Bucket = (string) ($config['BACKUP_S3_BUCKET'] ?? '');
$s3Access = (string) ($config['BACKUP_S3_ACCESS_KEY'] ?? '');
$s3Secret = (string) ($config['BACKUP_S3_SECRET_KEY'] ?? '');
$uploadDir = (string) ($config['UPLOAD_DIR'] ?? '');
$tmpBase = (string) ($config['BACKUP_TMP_DIR'] ?? sys_get_temp_dir());

foreach ([$backupKey, $s3Endpoint, $s3Bucket, $s3Access, $s3Secret] as $reqVal) {
    if (sssi_is_placeholder($reqVal)) {
        fwrite(STDERR, "Encrypted backup aborted: missing BACKUP_* configuration in config.php.\n");
        exit(1);
    }
}

$workDir = rtrim($tmpBase, '/\\') . '/sssi_bak_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4));
if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
    fwrite(STDERR, "Unable to create temporary backup directory.\n");
    exit(1);
}

try {
    $sqlDump = $workDir . '/db.sql';
    $cnfFile = $workDir . '/my.cnf';
    $tarFile = $workDir . '/bundle.tar.gz';

    $dbHost = (string) ($config['DB_HOST'] ?? '127.0.0.1');
    $dbPort = (int) ($config['DB_PORT'] ?? 3306);
    $dbName = (string) ($config['DB_NAME'] ?? '');
    $dbUser = (string) ($config['DB_USER'] ?? '');
    $dbPass = (string) ($config['DB_PASS'] ?? '');

    $cnfContent = "[client]\nhost={$dbHost}\nport={$dbPort}\nuser={$dbUser}\npassword=\"{$dbPass}\"\n";
    file_put_contents($cnfFile, $cnfContent);
    chmod($cnfFile, 0600);

    $dumpCmd = sprintf(
        'mysqldump --defaults-extra-file=%s --single-transaction --quick %s > %s',
        escapeshellarg($cnfFile),
        escapeshellarg($dbName),
        escapeshellarg($sqlDump)
    );
    exec($dumpCmd, $outLines, $dumpCode);
    @unlink($cnfFile);
    if ($dumpCode !== 0 || !is_file($sqlDump)) {
        throw new RuntimeException('mysqldump failed with exit code ' . $dumpCode);
    }

    $tarExtra = '';
    if ($uploadDir !== '' && is_dir($uploadDir)) {
        $tarExtra = ' -C ' . escapeshellarg(dirname($uploadDir)) . ' ' . escapeshellarg(basename($uploadDir));
    }
    $tarCmd = sprintf('tar -czf %s -C %s db.sql%s', escapeshellarg($tarFile), escapeshellarg($workDir), $tarExtra);
    exec($tarCmd, $tOut, $tarCode);
    if ($tarCode !== 0 || !is_file($tarFile)) {
        throw new RuntimeException('tar archive creation failed.');
    }

    $rawTar = file_get_contents($tarFile);
    if (!is_string($rawTar)) {
        throw new RuntimeException('Failed reading tar archive.');
    }
    $objectKey = sprintf('sssi-backups/%s/sssi_%s.tar.gz.enc', gmdate('Y-m'), gmdate('Ymd_His'));
    $encryptedBlob = sssi_encrypt_backup_gcm($rawTar, $backupKey, $objectKey);
    $sha512Manifest = hash('sha512', $encryptedBlob);

    $putUrl = sprintf('%s/%s/%s', $s3Endpoint, rawurlencode($s3Bucket), $objectKey);
    $headers = sssi_build_sigv4_headers(
        $s3Endpoint,
        $s3Region,
        $s3Bucket,
        $objectKey,
        $s3Access,
        $s3Secret,
        hash('sha256', $encryptedBlob),
        strlen($encryptedBlob)
    );

    $ch = curl_init($putUrl);
    if ($ch === false) {
        throw new RuntimeException('cURL initialization failed.');
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => $encryptedBlob,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException("S3/B2 upload failed (HTTP {$httpCode}): {$curlErr}");
    }

    try {
        $pdo = sssi_db($config);
        mc_audit_log($pdo, 'BACKUP_CRON_OK', $objectKey, sprintf('HKDF-SHA512 + AES-256-GCM backup uploaded (%d bytes, sha512=%s)', strlen($encryptedBlob), substr($sha512Manifest, 0, 16)), null, 'CLI Backup Cron');
    } catch (Throwable) {
        // Non-fatal if audit log fails after upload
    }

    sssi_log_event($config, 'backup-cron', 'Encrypted AES-256-GCM backup uploaded', ['object_key' => $objectKey, 'bytes' => strlen($encryptedBlob), 'sha512' => $sha512Manifest]);
    echo "Backup uploaded: {$objectKey} (" . strlen($encryptedBlob) . " bytes, SHA-512=" . substr($sha512Manifest, 0, 16) . "...)\n";
} finally {
    if (is_dir($workDir)) {
        foreach (glob($workDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($workDir);
    }
}
