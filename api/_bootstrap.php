<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Shared API Security Bootstrap
 * Enforces strict typing, hidden errors, outside-webroot config loading,
 * Origin verification, SameSite=Strict CSRF tokens, honeypot handling,
 * atomic IP file rate limiting (10 req / 10 min -> 429), RA 10173 consent
 * enforcement, non-PII Crew Matrix allowlisting, and safe outbound delivery.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_bootstrap.php') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/_crypto.php';

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

const SSSI_APPROVED_VESSELS = [
    'Bulk / Capesize',
    'Wood Chip',
    'Container',
    'Car Carrier',
    'General Cargo',
    'Offshore Rigs',
    'Cruise & Yacht',
];

const SSSI_APPROVED_APPLY_VESSELS = [
    'Bulk / Capesize',
    'Wood Chip Carrier',
    'Container Vessel',
    'Car Carrier (PCTC)',
    'General Cargo',
    'Offshore Rig / Drilling',
    'Cruise Ship / Private Yacht',
];

const SSSI_CREW_MATRIX_ALLOWLIST = [
    'id',
    'rank',
    'dept',
    'senior',
    'vessel',
    'exp',
    'certs',
    'score',
    'avail',
];

/**
 * Resolve and load outside-webroot configuration.
 * Never loads secrets from inside public_html.
 *
 * @return array<string, mixed>
 */
function sssi_load_config(): array
{
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }

    $candidates = [];
    $envPath = getenv('SSSI_CONFIG_PATH');
    if (is_string($envPath) && $envPath !== '') {
        $candidates[] = $envPath;
    }

    $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if (is_string($docRoot) && $docRoot !== '') {
        $candidates[] = dirname(rtrim($docRoot, '/\\')) . '/sssi_config/config.php';
        // Hostinger subdomain fallback (e.g., /home/<user>/domains/<domain>/public_html/<subdomain>)
        $candidates[] = dirname(rtrim($docRoot, '/\\'), 2) . '/sssi_config/config.php';
    }

    // CLI fallback relative to public_html/scripts/ -> ../../sssi_config/config.php
    $candidates[] = dirname(__DIR__, 2) . '/sssi_config/config.php';
    // CLI fallback for subdomain docroot -> ../../../sssi_config/config.php
    $candidates[] = dirname(__DIR__, 3) . '/sssi_config/config.php';

    $loaded = [];
    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            $data = require $path;
            if (is_array($data)) {
                $loaded = $data;
                break;
            }
        }
    }

    $defaults = [
        'ALLOWED_ORIGINS' => [
            'https://seasunshineshipping.com.ph',
            'https://www.seasunshineshipping.com.ph',
        ],
        'UPLOAD_DIR' => dirname(__DIR__, 2) . '/sssi_uploads',
        'LOG_DIR' => dirname(__DIR__, 2) . '/sssi_logs',
        'RATE_LIMIT_DIR' => dirname(__DIR__, 2) . '/sssi_logs/ratelimit',
        'CREW_MATRIX_DATA_FILE' => dirname(__DIR__, 2) . '/sssi_config/live-crew-matrix.json',
        'MANNING_EMAIL' => 'manning@seasunshineshipping.com.ph',
        'APPLY_EMAIL' => 'apply@seasunshineshipping.com.ph',
        'DPO_EMAIL' => 'dpo@seasunshineshipping.com.ph',
        'SMTP_HOST' => '',
        'SMTP_PORT' => 465,
        'SMTP_ENCRYPTION' => 'ssl',
        'SMTP_USER' => '',
        'SMTP_PASS' => '',
        'MAIL_FROM' => 'noreply@seasunshineshipping.com.ph',
        'MAIL_FROM_NAME' => 'Sea Sunshine Shipping, Inc.',
        'CRM_WEBHOOK_B2B' => '',
        'CRM_WEBHOOK_B2C' => '',
        'CRM_WEBHOOK_NEWSLETTER' => '',
        'CRM_WEBHOOK_PRIVACY' => '',
        'CRM_SYNC_API_URL' => '',
        'CRM_API_KEY' => '',
        'B2B_WHATSAPP_NUMBER' => '639608407698',
        'B2C_WHATSAPP_NUMBER' => '639063581761',
        'WECHAT_OPS_ID' => 'SSSI_Manila_Ops',
        'RATE_LIMIT_MAX_REQUESTS' => 10,
        'RATE_LIMIT_WINDOW_SECONDS' => 600,
        'MAX_UPLOAD_BYTES' => 5 * 1024 * 1024,
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => 3306,
        'DB_NAME' => '',
        'DB_USER' => '',
        'DB_PASS' => '',
        'DB_CHARSET' => 'utf8mb4',
        'DB_DSN' => '',
        'SESSION_SECRET' => '',
        'MC_IDLE_TIMEOUT_SECONDS' => 1800,
        'MC_MAX_LOGIN_ATTEMPTS' => 5,
        'MC_LOCKOUT_SECONDS' => 900,
        'TOTP_ISSUER' => 'Sea Sunshine Shipping Mission Control',
        'ACTIVE_KEY_VERSION' => 'v1',
        'DATA_KEYS' => [],
        'BLIND_INDEX_KEY' => '',
        'AUDIT_CHAIN_KEY' => '',
        'BACKUP_ENCRYPTION_KEY' => '',
        'BACKUP_S3_ENDPOINT' => '',
        'BACKUP_S3_REGION' => '',
        'BACKUP_S3_BUCKET' => '',
        'BACKUP_S3_ACCESS_KEY' => '',
        'BACKUP_S3_SECRET_KEY' => '',
        'BACKUP_TMP_DIR' => dirname(__DIR__, 2) . '/sssi_backups_tmp',
    ];

    $cached = array_merge($defaults, $loaded);
    return $cached;
}

function sssi_is_placeholder(mixed $value): bool
{
    if (!is_string($value) || trim($value) === '') {
        return true;
    }
    return str_starts_with(trim($value), 'PLACEHOLDER_CONFIG_');
}

function sssi_set_json_headers(bool $allowCache = false, int $maxAgeSeconds = 0): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if ($allowCache && $maxAgeSeconds > 0) {
        header('Cache-Control: public, max-age=' . $maxAgeSeconds);
    } else {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}

/**
 * @param array<string, mixed> $payload
 */
function sssi_json_response(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function sssi_require_method(string $expected): void
{
    $actual = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($actual !== strtoupper($expected)) {
        header('Allow: ' . strtoupper($expected));
        sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
    }
}

function sssi_start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps =
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (($_SERVER['SERVER_PORT'] ?? null) === '443') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Strict');

    session_name('SSSI_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    session_start();
}

function sssi_get_or_create_csrf_token(): string
{
    sssi_start_secure_session();
    $existing = $_SESSION['sssi_csrf_token'] ?? null;
    if (!is_string($existing) || strlen($existing) !== 64) {
        $_SESSION['sssi_csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['sssi_csrf_token'];
}

function sssi_verify_csrf(?string $submittedToken): void
{
    sssi_start_secure_session();
    $expected = $_SESSION['sssi_csrf_token'] ?? null;
    if (
        !is_string($expected) ||
        !is_string($submittedToken) ||
        $submittedToken === '' ||
        !hash_equals($expected, $submittedToken)
    ) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Invalid or expired security token. Please refresh and try again.']);
    }
}

/**
 * Enforce same-origin Origin / Referer header verification on mutating requests.
 *
 * @param array<string, mixed> $config
 */
function sssi_assert_origin(array $config): void
{
    $allowed = is_array($config['ALLOWED_ORIGINS'] ?? null) ? $config['ALLOWED_ORIGINS'] : [];
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (is_string($host) && $host !== '') {
        $allowed[] = 'https://' . strtolower($host);
    }
    $allowedNormalized = array_values(array_unique(array_map(
        static fn (mixed $o): string => rtrim(strtolower((string) $o), '/'),
        $allowed
    )));

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';

    $candidate = '';
    if (is_string($origin) && $origin !== '') {
        $candidate = rtrim(strtolower($origin), '/');
    } elseif (is_string($referer) && $referer !== '') {
        $parts = parse_url($referer);
        if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $candidate = strtolower($parts['scheme'] . '://' . $parts['host'] . $port);
        }
    }

    if ($candidate === '' || !in_array($candidate, $allowedNormalized, true)) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Cross-origin request rejected.']);
    }
}

function sssi_check_honeypot(mixed $value): bool
{
    return is_string($value) && trim($value) !== '';
}

function sssi_require_dpa_consent(mixed $value): void
{
    if ((string) $value !== 'true') {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'Explicit RA 10173 / GDPR privacy consent is required before submission.',
        ]);
    }
}

function sssi_sanitize_header(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], '', $value));
}

function sssi_sanitize_text(mixed $value, int $maxLength = 255): string
{
    if (!is_string($value) && !is_numeric($value)) {
        return '';
    }
    $clean = trim((string) $value);
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? '';
    if (mb_strlen($clean, 'UTF-8') > $maxLength) {
        $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
    }
    return $clean;
}

function sssi_validate_email(mixed $value): ?string
{
    $clean = sssi_sanitize_header(sssi_sanitize_text($value, 254));
    if ($clean === '' || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }
    return $clean;
}

/**
 * Parse JSON request body safely.
 *
 * @return array<string, mixed>
 */
function sssi_read_json_body(int $maxBytes = 65536): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    if (strlen($raw) > $maxBytes) {
        sssi_json_response(413, ['ok' => false, 'error' => 'Request payload too large.']);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        sssi_json_response(400, ['ok' => false, 'error' => 'Invalid JSON payload.']);
    }
    return $decoded;
}

function sssi_ensure_private_dir(string $dir): bool
{
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
    }
    $htaccessPath = rtrim($dir, '/\\') . '/.htaccess';
    if (!is_file($htaccessPath)) {
        @file_put_contents($htaccessPath, "Require all denied\nOptions -Indexes\n");
        @chmod($htaccessPath, 0640);
    }
    return true;
}

/**
 * Private outside-webroot structured JSON event / error logger.
 *
 * @param array<string, mixed> $config
 * @param array<string, mixed> $context
 */
function sssi_log_event(array $config, string $channel, string $message, array $context = []): void
{
    $logDir = (string) ($config['LOG_DIR'] ?? '');
    if ($logDir === '' || !sssi_ensure_private_dir($logDir)) {
        return;
    }

    $safeChannel = preg_replace('/[^a-z0-9_-]/i', '', $channel) ?: 'app';
    $file = rtrim($logDir, '/\\') . '/' . $safeChannel . '-' . gmdate('Y-m') . '.log';
    $entry = json_encode([
        'ts' => gmdate('c'),
        'channel' => $safeChannel,
        'message' => $message,
        'context' => $context,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if (is_string($entry)) {
        @file_put_contents($file, $entry . "\n", FILE_APPEND | LOCK_EX);
        @chmod($file, 0640);
    }
}

/**
 * Atomic file-backed IP rate limiter stored outside webroot.
 * Default: max 10 POST requests per 10 minutes per IP -> HTTP 429.
 *
 * @param array<string, mixed> $config
 */
function sssi_enforce_rate_limit(array $config, string $bucket): void
{
    $maxRequests = (int) ($config['RATE_LIMIT_MAX_REQUESTS'] ?? 10);
    $windowSec = (int) ($config['RATE_LIMIT_WINDOW_SECONDS'] ?? 600);
    $dir = (string) ($config['RATE_LIMIT_DIR'] ?? '');
    if ($dir === '' || !sssi_ensure_private_dir($dir)) {
        return;
    }

    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $key = hash('sha512', $bucket . '|' . $ip);
    $file = rtrim($dir, '/\\') . '/' . $key . '.json';
    $now = time();

    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return;
    }

    try {
        if (!flock($fh, LOCK_EX)) {
            return;
        }
        $contents = stream_get_contents($fh);
        $timestamps = [];
        if (is_string($contents) && $contents !== '') {
            $parsed = json_decode($contents, true);
            if (is_array($parsed)) {
                $timestamps = array_values(array_filter(
                    $parsed,
                    static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) < $windowSec
                ));
            }
        }

        if (count($timestamps) >= $maxRequests) {
            $oldest = (int) min($timestamps);
            $retryAfter = max(1, $windowSec - ($now - $oldest));
            header('Retry-After: ' . $retryAfter);
            flock($fh, LOCK_UN);
            fclose($fh);
            sssi_json_response(429, [
                'ok' => false,
                'error' => 'Too many requests. Please wait a few minutes before submitting again.',
            ]);
        }

        $timestamps[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($timestamps));
        fflush($fh);
        flock($fh, LOCK_UN);
    } finally {
        if (is_resource($fh)) {
            fclose($fh);
        }
    }
}

/**
 * Strict 9-field non-PII allowlist + approved non-hazardous vessel allowlist.
 * Programmatically strips name, email, phone, passport, sirb, address, etc.
 *
 * @param array<int, mixed> $rows
 * @return array<int, array<string, mixed>>
 */
function sssi_filter_crew_matrix_rows(array $rows): array
{
    $cleanRows = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $vessel = sssi_sanitize_text($row['vessel'] ?? '', 80);
        if (!in_array($vessel, SSSI_APPROVED_VESSELS, true)) {
            continue;
        }

        $id = sssi_sanitize_text($row['id'] ?? '', 32);
        $rank = sssi_sanitize_text($row['rank'] ?? '', 64);
        $dept = sssi_sanitize_text($row['dept'] ?? '', 48);
        $exp = sssi_sanitize_text($row['exp'] ?? '', 120);
        $certs = sssi_sanitize_text($row['certs'] ?? '', 200);
        $avail = sssi_sanitize_text($row['avail'] ?? '', 32);
        $score = (int) ($row['score'] ?? 0);
        $senior = (bool) ($row['senior'] ?? false);

        if ($id === '' || $rank === '' || $dept === '') {
            continue;
        }

        $filtered = [
            'id' => $id,
            'rank' => $rank,
            'dept' => $dept,
            'senior' => $senior,
            'vessel' => $vessel,
            'exp' => $exp,
            'certs' => $certs,
            'score' => max(0, min(100, $score)),
            'avail' => $avail,
        ];

        // Double-enforce exact 9-key allowlist
        $cleanRows[] = array_intersect_key($filtered, array_flip(SSSI_CREW_MATRIX_ALLOWLIST));
    }

    return $cleanRows;
}

/**
 * Forward structured event to CRM webhook via TLS-verified cURL.
 *
 * @param array<string, mixed> $config
 * @param array<string, mixed> $payload
 */
function sssi_post_webhook(array $config, string $url, array $payload): bool
{
    if (sssi_is_placeholder($url) || !function_exists('curl_init')) {
        return false;
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }

    $headers = [
        'Content-Type: application/json; charset=utf-8',
        'Accept: application/json',
        'User-Agent: SSSI-cPanel-Bridge/1.0',
    ];
    $apiKey = (string) ($config['CRM_API_KEY'] ?? '');
    if (!sssi_is_placeholder($apiKey)) {
        $headers[] = 'X-API-Key: ' . sssi_sanitize_header($apiKey);
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $responseBody = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($responseBody === false || $httpCode < 200 || $httpCode >= 300) {
        sssi_log_event($config, 'webhook-errors', 'CRM webhook delivery failed', [
            'http_code' => $httpCode,
            'curl_error' => $curlErr !== '' ? $curlErr : 'non-2xx response',
        ]);
        return false;
    }

    return true;
}

/**
 * Send notification email with strict header-injection sanitization.
 * Uses cPanel local mail transport cleanly without exposing raw errors.
 *
 * @param array<string, mixed> $config
 */
function sssi_send_mail(
    array $config,
    string $to,
    string $subject,
    string $body,
    ?string $replyTo = null
): bool {
    $safeTo = sssi_validate_email($to);
    $safeFrom = sssi_validate_email($config['MAIL_FROM'] ?? 'noreply@seasunshineshipping.com.ph');
    if ($safeTo === null || $safeFrom === null) {
        return false;
    }

    $fromName = sssi_sanitize_header((string) ($config['MAIL_FROM_NAME'] ?? 'Sea Sunshine Shipping, Inc.'));
    $safeSubject = sssi_sanitize_header($subject);

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . $fromName . ' <' . $safeFrom . '>',
        'X-Mailer: SSSI-PHP-8.1',
    ];

    if ($replyTo !== null) {
        $safeReply = sssi_validate_email($replyTo);
        if ($safeReply !== null) {
            $headers[] = 'Reply-To: ' . $safeReply;
        }
    }

    $sent = @mail($safeTo, $safeSubject, $body, implode("\r\n", $headers));
    if (!$sent) {
        sssi_log_event($config, 'mail-errors', 'PHP mail() returned false', [
            'recipient' => $safeTo,
            'subject' => $safeSubject,
        ]);
    }
    return $sent;
}

function sssi_generate_ref_id(string $prefix = 'SSSI'): string
{
    $digits = (string) random_int(1000, 9999);
    return sprintf('%s-%s-%s', $prefix, gmdate('Y'), $digits);
}

/**
 * Resolve and return a cached PDO connection for MySQL 8 / MariaDB.
 * Supports optional explicit DB_DSN in config (e.g., for isolated test harnesses).
 * Never exposes database credentials in thrown exceptions.
 *
 * @param array<string, mixed>|null $config
 */
function sssi_db(?array $config = null): PDO
{
    static $pdo = null;
    static $cachedSignature = '';

    $cfg = $config ?? sssi_load_config();
    $explicitDsn = trim((string) ($cfg['DB_DSN'] ?? ''));

    if ($explicitDsn !== '' && !sssi_is_placeholder($explicitDsn)) {
        $dsn = $explicitDsn;
        $user = (string) ($cfg['DB_USER'] ?? '');
        $pass = (string) ($cfg['DB_PASS'] ?? '');
    } else {
        $host = trim((string) ($cfg['DB_HOST'] ?? '127.0.0.1'));
        $port = (int) ($cfg['DB_PORT'] ?? 3306);
        $name = trim((string) ($cfg['DB_NAME'] ?? ''));
        $user = trim((string) ($cfg['DB_USER'] ?? ''));
        $pass = (string) ($cfg['DB_PASS'] ?? '');
        $charset = preg_replace('/[^a-z0-9_]/i', '', (string) ($cfg['DB_CHARSET'] ?? 'utf8mb4')) ?: 'utf8mb4';

        if (
            sssi_is_placeholder($name) ||
            sssi_is_placeholder($user) ||
            sssi_is_placeholder($pass)
        ) {
            throw new RuntimeException('Database configuration is incomplete.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
    }

    $signature = hash('sha256', $dsn . '|' . $user);
    if ($pdo instanceof PDO && $cachedSignature === $signature) {
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
        $cachedSignature = $signature;
        return $pdo;
    } catch (PDOException $e) {
        sssi_log_event($cfg, 'db-errors', 'Database connection failed', [
            'driver' => explode(':', $dsn)[0] ?? 'unknown',
            'code' => (string) $e->getCode(),
        ]);
        throw new RuntimeException('Unable to connect to the database.');
    }
}
