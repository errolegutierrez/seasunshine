<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Authentication, 2FA & Dynamic RBAC Core
 *
 * Enforces:
 * - X-Robots-Tag: noindex, nofollow, noarchive + strict no-cache headers
 * - HTTPS redirect on production hosts
 * - Dedicated SameSite=Strict HttpOnly session + CSRF protection
 * - 30-minute idle timeout
 * - 5-attempt / 15-minute brute-force lockout via login_attempts
 * - Pure-PHP RFC 6238 TOTP 2FA
 * - Live database-driven RBAC via require_permission() & has_permission()
 * - Immutable audit logging to audit_logs
 */

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_auth.php') {
    http_response_code(403);
    exit;
}

$bootstrapPath = is_file(__DIR__ . '/_core/_bootstrap.php')
    ? __DIR__ . '/_core/_bootstrap.php'
    : dirname(__DIR__) . '/api/_bootstrap.php';
require_once $bootstrapPath;

const MC_PERMISSIONS = [
    'intake.review_approve' => 'Review, approve, or reject/purge quarantined self-registrations',
    'pool.view' => 'View approved seafarers (Table, Kanban, Dossier)',
    'pool.edit_vetting' => 'Update vetting stages, expiry dates, medical audit & add crew',
    'pool.download_cv' => 'Stream CVs from outside public_html',
    'pool.bulk_import' => 'Run deduplicated Bulk CSV Importer',
    'rfq.view_match' => 'Manage B2B Principal RFQs & 72-Hour Shortlist Rooms',
    'cms.publish' => 'Write and publish MARINA/DMW briefs via Quill.js',
    'site.controls' => 'Toggle Crewing Desk online status, waves, video IDs & Deck PDF',
    'compliance.manage' => 'Control Compliance Dashboard: RA 10173 DPO, RA 12021 Medical Audit, 2026 DMW, Security & Audit Vault',
    'rbac.manage' => 'Manage staff accounts, roles & live permission matrix',
];

const MC_DEFAULT_ROLE_PERMISSIONS = [
    'admin' => [
        'intake.review_approve',
        'pool.view',
        'pool.edit_vetting',
        'pool.download_cv',
        'pool.bulk_import',
        'rfq.view_match',
        'cms.publish',
        'site.controls',
        'compliance.manage',
        'rbac.manage',
    ],
    'crewing' => [
        'pool.view',
        'pool.edit_vetting',
        'pool.download_cv',
        'rfq.view_match',
    ],
    'editor' => [
        'cms.publish',
        'site.controls',
    ],
    'compliance' => [
        'compliance.manage',
    ],
];

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
}

function mc_is_https_request(): bool
{
    return (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (($_SERVER['SERVER_PORT'] ?? null) === '443') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    );
}

function mc_is_subpath_mode(): bool
{
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    return str_starts_with($scriptName, '/mission-control/');
}

function mc_cookie_path(): string
{
    return mc_is_subpath_mode() ? '/mission-control/' : '/';
}

function mc_public_site_url(): string
{
    if (mc_is_subpath_mode()) {
        return '';
    }
    $config = sssi_load_config();
    $configured = rtrim(trim((string) ($config['PUBLIC_SITE_URL'] ?? 'https://seasunshineshipping.com.ph')), '/');
    return $configured !== '' ? $configured : 'https://seasunshineshipping.com.ph';
}

function mc_enforce_https(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $hostOnly = explode(':', $host)[0];
    if ($hostOnly === '' || $hostOnly === 'localhost' || $hostOnly === '127.0.0.1') {
        return;
    }
    if (!mc_is_https_request()) {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: https://' . $host . $uri, true, 301);
        exit;
    }
}

function mc_start_session(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = mc_is_https_request();
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Strict');

    session_name('SSSI_MC_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => mc_cookie_path(),
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    session_start();
}

function mc_destroy_session(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        mc_start_session();
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => (string) ($params['path'] ?? mc_cookie_path()),
                'domain' => (string) ($params['domain'] ?? ''),
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => 'Strict',
            ]
        );
    }
    session_destroy();
}

function mc_csrf_token(): string
{
    mc_start_session();
    $existing = $_SESSION['mc_csrf_token'] ?? null;
    if (!is_string($existing) || strlen($existing) !== 64) {
        $_SESSION['mc_csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['mc_csrf_token'];
}

function mc_is_json_request(): bool
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if (str_contains($uri, '/mission-control/api/') || str_starts_with($uri, '/api/')) {
        return true;
    }
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html')) {
        return true;
    }
    $xrw = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    return $xrw === 'xmlhttprequest';
}

function mc_verify_csrf(?string $submittedToken, ?bool $jsonMode = null): void
{
    mc_start_session();
    $expected = $_SESSION['mc_csrf_token'] ?? null;
    $isValid = (
        is_string($expected) &&
        is_string($submittedToken) &&
        $submittedToken !== '' &&
        hash_equals($expected, $submittedToken)
    );

    if ($isValid) {
        return;
    }

    $isJson = $jsonMode ?? mc_is_json_request();
    if ($isJson) {
        sssi_set_json_headers(false);
        sssi_json_response(403, ['ok' => false, 'error' => 'Invalid or expired security token.']);
    }

    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="robots" content="noindex,nofollow"><title>403 Forbidden</title></head><body style="font-family:Inter,sans-serif;background:#FAF9F6;color:#0F1C26;padding:40px;"><div style="max-width:480px;margin:0 auto;background:#fff;border:1px solid #E5E2DC;border-top:3px solid #A80000;border-radius:12px;padding:24px;"><h1 style="margin:0 0 8px;font-size:18px;">Security Token Invalid</h1><p style="margin:0 0 16px;font-size:14px;color:#4A5568;">Your session security token is missing or expired. Please reload and try again.</p><a href="login.php" style="color:#A80000;font-weight:600;font-size:13px;">Return to Mission Control Login</a></div></body></html>';
    exit;
}

function mc_client_ip(): string
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    if ($ip === '') {
        return '0.0.0.0';
    }
    return substr($ip, 0, 45);
}

function mc_user_agent(): string
{
    $ua = sssi_sanitize_text($_SERVER['HTTP_USER_AGENT'] ?? '', 255);
    return $ua;
}

/**
 * Base32 encode raw bytes for RFC 6238 TOTP secrets.
 */
function mc_totp_base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    $len = strlen($bytes);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $encoded = '';
    $bitLen = strlen($bits);
    for ($i = 0; $i < $bitLen; $i += 5) {
        $chunk = substr($bits, $i, 5);
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $encoded .= $alphabet[bindec($chunk)];
    }
    return $encoded;
}

/**
 * Base32 decode a TOTP secret into raw bytes.
 */
function mc_totp_base32_decode(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');
    if ($clean === '') {
        return '';
    }

    $bits = '';
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $pos = strpos($alphabet, $clean[$i]);
        if ($pos === false) {
            return '';
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }

    $bytes = '';
    $bitLen = strlen($bits);
    for ($i = 0; $i + 8 <= $bitLen; $i += 8) {
        $bytes .= chr(bindec(substr($bits, $i, 8)));
    }
    return $bytes;
}

function mc_totp_generate_secret(int $byteLength = 20): string
{
    return mc_totp_base32_encode(random_bytes($byteLength));
}

function mc_totp_code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
{
    $key = mc_totp_base32_decode($secret);
    if ($key === '') {
        return '';
    }

    $ts = $timestamp ?? time();
    $counter = intdiv($ts, $period);
    $high = ($counter >> 32) & 0xFFFFFFFF;
    $low = $counter & 0xFFFFFFFF;
    $binaryCounter = pack('N2', $high, $low);

    $hash = hash_hmac('sha1', $binaryCounter, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $truncated = (
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF)
    );

    $otp = $truncated % (10 ** $digits);
    return str_pad((string) $otp, $digits, '0', STR_PAD_LEFT);
}

function mc_totp_verify(string $secret, string $submittedCode, int $window = 1, ?int $timestamp = null): bool
{
    $code = preg_replace('/[\s-]+/', '', trim($submittedCode)) ?? '';
    if (!preg_match('/^\d{6}$/', $code)) {
        return false;
    }

    $ts = $timestamp ?? time();
    for ($offset = -$window; $offset <= $window; $offset++) {
        $expected = mc_totp_code($secret, $ts + ($offset * 30));
        if ($expected !== '' && hash_equals($expected, $code)) {
            return true;
        }
    }
    return false;
}

function mc_totp_provisioning_uri(
    string $email,
    string $secret,
    string $issuer = 'Sea Sunshine Shipping Mission Control'
): string {
    $label = rawurlencode($issuer . ':' . $email);
    $params = http_build_query([
        'secret' => $secret,
        'issuer' => $issuer,
        'algorithm' => 'SHA1',
        'digits' => 6,
        'period' => 30,
    ], '', '&', PHP_QUERY_RFC3986);
    return 'otpauth://totp/' . $label . '?' . $params;
}

/**
 * Check brute-force login lockout (max 5 failed attempts within 15 minutes).
 *
 * @param array<string, mixed>|null $config
 * @return array{locked: bool, failures: int, retry_after: int}
 */
function mc_check_lockout(PDO $pdo, string $email, string $ip, ?array $config = null): array
{
    $cfg = $config ?? sssi_load_config();
    $maxAttempts = max(1, (int) ($cfg['MC_MAX_LOGIN_ATTEMPTS'] ?? 5));
    $lockoutSec = max(60, (int) ($cfg['MC_LOCKOUT_SECONDS'] ?? 900));
    $now = time();
    $since = gmdate('Y-m-d H:i:s', $now - $lockoutSec);
    $normalizedEmail = strtolower(trim($email));

    $stmt = $pdo->prepare(
        'SELECT attempted_at, was_success
         FROM login_attempts
         WHERE attempted_at >= :since
           AND (LOWER(email) = :email OR ip_address = :ip)
         ORDER BY attempted_at DESC, id DESC
         LIMIT 50'
    );
    $stmt->execute([
        ':since' => $since,
        ':email' => $normalizedEmail,
        ':ip' => $ip,
    ]);
    $rows = $stmt->fetchAll();

    $failures = 0;
    $latestFailureTs = null;
    foreach ($rows as $row) {
        if ((int) ($row['was_success'] ?? 0) === 1) {
            break;
        }
        $failures++;
        if ($latestFailureTs === null) {
            $parsed = strtotime((string) ($row['attempted_at'] ?? '') . ' UTC');
            $latestFailureTs = $parsed !== false ? $parsed : $now;
        }
    }

    if ($failures >= $maxAttempts) {
        $retryAfter = max(1, $lockoutSec - ($now - ($latestFailureTs ?? $now)));
        return [
            'locked' => true,
            'failures' => $failures,
            'retry_after' => $retryAfter,
        ];
    }

    return [
        'locked' => false,
        'failures' => $failures,
        'retry_after' => 0,
    ];
}

function mc_record_login_attempt(PDO $pdo, string $email, string $ip, bool $success): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO login_attempts (email, ip_address, attempted_at, was_success)
         VALUES (:email, :ip, :attempted_at, :was_success)'
    );
    $stmt->execute([
        ':email' => strtolower(sssi_sanitize_text($email, 190)),
        ':ip' => substr($ip, 0, 45),
        ':attempted_at' => gmdate('Y-m-d H:i:s'),
        ':was_success' => $success ? 1 : 0,
    ]);
}

function mc_encrypt_totp_secret(string $secret, string $email, ?array $config = null): string
{
    $cfg = $config ?? sssi_load_config();
    if ($secret === '' || !sssi_has_active_data_key($cfg)) {
        return $secret;
    }
    return (string) sssi_encrypt_field($secret, 'users:totp_secret:' . strtolower(trim($email)), $cfg);
}

function mc_decrypt_totp_secret(string $stored, string $email, ?array $config = null): string
{
    $cfg = $config ?? sssi_load_config();
    if ($stored === '') {
        return '';
    }
    return (string) sssi_decrypt_field($stored, 'users:totp_secret:' . strtolower(trim($email)), $cfg);
}

function mc_audit_log(
    PDO $pdo,
    string $action,
    string $target,
    string $details = '',
    ?int $userId = null,
    ?string $actorLabel = null
): void {
    $resolvedUserId = $userId;
    $resolvedActor = $actorLabel;

    if ($resolvedActor === null && isset($GLOBALS['mc_cached_user']) && is_array($GLOBALS['mc_cached_user'])) {
        $resolvedUserId ??= (int) ($GLOBALS['mc_cached_user']['id'] ?? 0) ?: null;
        $resolvedActor = (string) ($GLOBALS['mc_cached_user']['name'] ?? 'Staff');
    }

    if ($resolvedActor === null || trim($resolvedActor) === '') {
        $resolvedActor = PHP_SAPI === 'cli' ? 'CLI System' : 'System';
    }

    $cfg = sssi_load_config();
    $createdAt = gmdate('Y-m-d H:i:s');
    $safeActor = sssi_sanitize_text($resolvedActor, 160);
    $safeAction = sssi_sanitize_text($action, 64);
    $safeTarget = sssi_sanitize_text($target, 220);
    $safeDetails = sssi_sanitize_text($details, 2000);
    $ipAddr = PHP_SAPI === 'cli' ? '127.0.0.1' : mc_client_ip();
    $ua = PHP_SAPI === 'cli' ? 'PHP-CLI' : mc_user_agent();

    $prevRow = $pdo->query('SELECT row_hmac FROM audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
    $prevHash = is_string($prevRow) && $prevRow !== '' ? $prevRow : str_repeat('0', 128);
    $rowHmac = sssi_audit_row_hmac($prevHash, [
        'created_at' => $createdAt,
        'user_id' => $resolvedUserId,
        'actor_label' => $safeActor,
        'action' => $safeAction,
        'target' => $safeTarget,
        'details' => $safeDetails,
        'ip_address' => $ipAddr,
    ], $cfg);

    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, actor_label, action, target, details, ip_address, user_agent, prev_hash, row_hmac, created_at)
         VALUES (:user_id, :actor_label, :action, :target, :details, :ip_address, :user_agent, :prev_hash, :row_hmac, :created_at)'
    );
    $stmt->execute([
        ':user_id' => $resolvedUserId,
        ':actor_label' => $safeActor,
        ':action' => $safeAction,
        ':target' => $safeTarget,
        ':details' => $safeDetails,
        ':ip_address' => $ipAddr,
        ':user_agent' => $ua,
        ':prev_hash' => $prevHash,
        ':row_hmac' => $rowHmac,
        ':created_at' => $createdAt,
    ]);
}

/**
 * Cryptographically verify the HMAC-SHA512 chain across audit_logs.
 *
 * @param array<string, mixed>|null $config
 * @return array{verified: bool, total_rows: int, checked_rows: int, legacy_unhashed: int, broken_ids: list<int>}
 */
function mc_verify_audit_chain(PDO $pdo, ?array $config = null): array
{
    $cfg = $config ?? sssi_load_config();
    $rows = $pdo->query(
        'SELECT id, user_id, actor_label, action, target, details, ip_address, prev_hash, row_hmac, created_at
         FROM audit_logs
         ORDER BY id ASC'
    )->fetchAll();

    $total = count($rows);
    $checked = 0;
    $legacy = 0;
    $brokenIds = [];
    $expectedPrev = str_repeat('0', 128);

    foreach ($rows as $row) {
        $storedHmac = (string) ($row['row_hmac'] ?? '');
        $storedPrev = (string) ($row['prev_hash'] ?? '');
        if ($storedHmac === '') {
            $legacy++;
            continue;
        }

        $checked++;
        $recomputed = sssi_audit_row_hmac($storedPrev, [
            'created_at' => (string) ($row['created_at'] ?? ''),
            'user_id' => $row['user_id'] !== null && $row['user_id'] !== '' ? (int) $row['user_id'] : null,
            'actor_label' => (string) ($row['actor_label'] ?? ''),
            'action' => (string) ($row['action'] ?? ''),
            'target' => (string) ($row['target'] ?? ''),
            'details' => (string) ($row['details'] ?? ''),
            'ip_address' => (string) ($row['ip_address'] ?? ''),
        ], $cfg);

        $linkOk = ($checked === 1 && $legacy > 0)
            ? true
            : hash_equals($expectedPrev, $storedPrev);
        $hmacOk = hash_equals($recomputed, $storedHmac);

        if (!$linkOk || !$hmacOk) {
            $brokenIds[] = (int) $row['id'];
        }
        $expectedPrev = $storedHmac;
    }

    return [
        'verified' => ($brokenIds === []),
        'total_rows' => $total,
        'checked_rows' => $checked,
        'legacy_unhashed' => $legacy,
        'broken_ids' => $brokenIds,
    ];
}

/**
 * Resolve current authenticated Mission Control user and live DB permissions.
 * Returns null if unauthenticated, timed out, or suspended.
 *
 * @return array<string, mixed>|null
 */
function mc_current_user(?PDO $pdo = null, bool $forceRefresh = false): ?array
{
    if ($forceRefresh) {
        unset($GLOBALS['mc_cached_user']);
    }

    mc_start_session();

    $userId = (int) ($_SESSION['mc_user_id'] ?? 0);
    $twoFaVerified = (bool) ($_SESSION['mc_2fa_verified'] ?? false);
    if ($userId <= 0 || !$twoFaVerified) {
        return null;
    }

    $cfg = sssi_load_config();
    $idleTimeout = max(60, (int) ($cfg['MC_IDLE_TIMEOUT_SECONDS'] ?? 1800));
    $lastActivity = (int) ($_SESSION['mc_last_activity'] ?? 0);
    if ($lastActivity > 0 && (time() - $lastActivity) > $idleTimeout) {
        $GLOBALS['mc_auth_failure_reason'] = 'timeout';
        mc_destroy_session();
        unset($GLOBALS['mc_cached_user']);
        return null;
    }

    $db = $pdo ?? sssi_db($cfg);

    $stmt = $db->prepare(
        'SELECT u.id, u.name, u.email, u.role_id, u.totp_enabled, u.is_active, u.last_login,
                r.slug AS role_slug, r.label AS role_label, r.is_system AS role_is_system
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE u.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $userId]);
    $user = $stmt->fetch();

    if (!is_array($user) || (int) ($user['is_active'] ?? 0) !== 1 || (int) ($user['totp_enabled'] ?? 0) !== 1) {
        $GLOBALS['mc_auth_failure_reason'] = 'suspended';
        mc_destroy_session();
        unset($GLOBALS['mc_cached_user']);
        return null;
    }

    $permStmt = $db->prepare('SELECT permission_key FROM role_permissions WHERE role_id = :role_id');
    $permStmt->execute([':role_id' => (int) $user['role_id']]);
    $permKeys = [];
    foreach ($permStmt->fetchAll() as $row) {
        $key = (string) ($row['permission_key'] ?? '');
        if ($key !== '') {
            $permKeys[] = $key;
        }
    }

    $_SESSION['mc_last_activity'] = time();

    $resolved = [
        'id' => (int) $user['id'],
        'name' => (string) $user['name'],
        'email' => (string) $user['email'],
        'role_id' => (int) $user['role_id'],
        'role_slug' => (string) $user['role_slug'],
        'role_label' => (string) $user['role_label'],
        'role_is_system' => (int) $user['role_is_system'] === 1,
        'totp_enabled' => true,
        'is_active' => true,
        'last_login' => $user['last_login'],
        'permissions' => $permKeys,
    ];

    $GLOBALS['mc_cached_user'] = $resolved;
    return $resolved;
}

function has_permission(string $key, ?PDO $pdo = null): bool
{
    $user = mc_current_user($pdo);
    if ($user === null) {
        return false;
    }
    return in_array($key, $user['permissions'], true);
}

/**
 * Resolve default Mission Control landing module for an authenticated user.
 *
 * @param array<string, mixed> $user
 */
function mc_default_landing_page(array $user): string
{
    $perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
    if (in_array('pool.view', $perms, true)) {
        return 'index.php';
    }
    if (in_array('compliance.manage', $perms, true)) {
        return 'compliance.php';
    }
    if (in_array('cms.publish', $perms, true)) {
        return 'cms.php';
    }
    return 'index.php';
}

/**
 * Require a fully authenticated + 2FA-verified Mission Control staff session.
 * Returns HTTP 401 JSON for API requests, or HTTP 302 redirect to login.php for HTML views.
 *
 * @return array<string, mixed>
 */
function require_auth(?bool $jsonMode = null, ?PDO $pdo = null): array
{
    mc_enforce_https();
    $user = mc_current_user($pdo);
    if ($user !== null) {
        return $user;
    }

    $isJson = $jsonMode ?? mc_is_json_request();
    $reason = (string) ($GLOBALS['mc_auth_failure_reason'] ?? '');

    if ($isJson) {
        sssi_set_json_headers(false);
        sssi_json_response(401, [
            'ok' => false,
            'error' => 'Authentication required.',
            'reason' => $reason !== '' ? $reason : 'unauthenticated',
        ]);
    }

    $target = 'login.php';
    if ($reason !== '') {
        $target .= '?reason=' . rawurlencode($reason);
    }
    header('Location: ' . $target, true, 302);
    exit;
}

/**
 * Require both authenticated session AND at least one live database permission key.
 * Logs RBAC_DENIED to audit_logs and returns HTTP 403 on unauthorized access.
 *
 * @param list<string> $keys
 * @return array<string, mixed>
 */
function require_any_permission(array $keys, ?bool $jsonMode = null, ?PDO $pdo = null): array
{
    $user = require_auth($jsonMode, $pdo);
    foreach ($keys as $key) {
        if (in_array($key, $user['permissions'], true)) {
            return $user;
        }
    }

    $label = implode(' | ', $keys);
    $db = $pdo ?? sssi_db();
    mc_audit_log(
        $db,
        'RBAC_DENIED',
        $label,
        sprintf('Role %s (%s) denied access to %s', $user['role_slug'], $user['email'], $_SERVER['REQUEST_URI'] ?? 'unknown'),
        (int) $user['id'],
        (string) $user['name']
    );

    $isJson = $jsonMode ?? mc_is_json_request();
    if ($isJson) {
        sssi_set_json_headers(false);
        sssi_json_response(403, [
            'ok' => false,
            'error' => 'Forbidden: missing required permission (' . $label . ').',
        ]);
    }

    http_response_code(403);
    $safeKey = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars((string) $user['role_label'], ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>403 Access Blocked — SSSI Mission Control</title>
</head>
<body style="margin:0;background:#FAF9F6;color:#0F1C26;font-family:Inter,system-ui,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;">
  <div style="max-width:480px;width:100%;background:#FFFFFF;border:1px solid #E5E2DC;border-top:3px solid #A80000;border-radius:14px;padding:28px;box-shadow:0 4px 18px rgba(15,28,38,0.06);">
    <div style="font-family:'JetBrains Mono',monospace;font-size:11px;font-weight:700;color:#A80000;letter-spacing:0.08em;text-transform:uppercase;">HTTP 403 &bull; RBAC Access Blocked</div>
    <h1 style="margin:8px 0 10px;font-size:20px;line-height:1.25;">Permission Required: <code style="font-family:'JetBrains Mono',monospace;font-size:15px;">{$safeKey}</code></h1>
    <p style="margin:0 0 18px;font-size:13px;line-height:1.6;color:#4A5568;">Your active role (<strong>{$safeRole}</strong>) does not hold the required database permission for this module. This attempt has been recorded in the RA 10173 Audit Vault.</p>
    <a href="index.php" style="display:inline-block;padding:10px 16px;border-radius:8px;background:#A80000;color:#FFFFFF;text-decoration:none;font-size:12px;font-weight:600;">Return to Mission Control</a>
  </div>
</body>
</html>
HTML;
    exit;
}

/**
 * Require both authenticated session AND live database permission key.
 * Logs RBAC_DENIED to audit_logs and returns HTTP 403 on unauthorized access.
 *
 * @return array<string, mixed>
 */
function require_permission(string $key, ?bool $jsonMode = null, ?PDO $pdo = null): array
{
    $user = require_auth($jsonMode, $pdo);
    if (in_array($key, $user['permissions'], true)) {
        return $user;
    }

    $db = $pdo ?? sssi_db();
    mc_audit_log(
        $db,
        'RBAC_DENIED',
        $key,
        sprintf('Role %s (%s) denied access to %s', $user['role_slug'], $user['email'], $_SERVER['REQUEST_URI'] ?? 'unknown'),
        (int) $user['id'],
        (string) $user['name']
    );

    $isJson = $jsonMode ?? mc_is_json_request();
    if ($isJson) {
        sssi_set_json_headers(false);
        sssi_json_response(403, [
            'ok' => false,
            'error' => 'Forbidden: missing required permission (' . $key . ').',
        ]);
    }

    http_response_code(403);
    $safeKey = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars((string) $user['role_label'], ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>403 Access Blocked — SSSI Mission Control</title>
</head>
<body style="margin:0;background:#FAF9F6;color:#0F1C26;font-family:Inter,system-ui,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;">
  <div style="max-width:480px;width:100%;background:#FFFFFF;border:1px solid #E5E2DC;border-top:3px solid #A80000;border-radius:14px;padding:28px;box-shadow:0 4px 18px rgba(15,28,38,0.06);">
    <div style="font-family:'JetBrains Mono',monospace;font-size:11px;font-weight:700;color:#A80000;letter-spacing:0.08em;text-transform:uppercase;">HTTP 403 &bull; RBAC Access Blocked</div>
    <h1 style="margin:8px 0 10px;font-size:20px;line-height:1.25;">Permission Required: <code style="font-family:'JetBrains Mono',monospace;font-size:15px;">{$safeKey}</code></h1>
    <p style="margin:0 0 18px;font-size:13px;line-height:1.6;color:#4A5568;">Your active role (<strong>{$safeRole}</strong>) does not hold the required database permission for this module. This attempt has been recorded in the RA 10173 Audit Vault.</p>
    <a href="index.php" style="display:inline-block;padding:10px 16px;border-radius:8px;background:#A80000;color:#FFFFFF;text-decoration:none;font-size:12px;font-weight:600;">Return to Mission Control</a>
  </div>
</body>
</html>
HTML;
    exit;
}
