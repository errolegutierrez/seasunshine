<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — cPanel-Compatible Post-Quantum Symmetric Cryptography
 *
 * Uses standard PHP 8.1+ OpenSSL + Hash extensions (100% cPanel shared/managed compatible):
 * - AES-256-GCM (256-bit AEAD -> 128-bit post-quantum security against Grover's algorithm)
 * - HKDF-SHA512 per-record & per-file key derivation (zero key reuse across values)
 * - HMAC-SHA512 (512-bit) blind indexes & tamper-evident audit log chaining
 * - SHA-512 (512-bit) token & rate-limit bucket hashing
 */

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_crypto.php') {
    http_response_code(403);
    exit;
}

const SSSI_PQ_FIELD_PREFIX = 'pq1:';
const SSSI_PQ_FILE_MAGIC = 'SSSIQCV1';

function sssi_crypto_is_placeholder(mixed $val): bool
{
    if (!is_string($val) || trim($val) === '') {
        return true;
    }
    return str_starts_with(trim($val), 'PLACEHOLDER_CONFIG_');
}

function sssi_derive_binary_secret(string $rawSecret, string $purpose): string
{
    $trimmed = trim($rawSecret);
    if (preg_match('/^[a-f0-9]{64,128}$/i', $trimmed) === 1 && (strlen($trimmed) % 2 === 0)) {
        $bin = hex2bin($trimmed);
        if (is_string($bin) && strlen($bin) >= 32) {
            return hash_hkdf('sha512', $bin, 64, 'sssi-root:' . $purpose);
        }
    }
    return hash_hkdf('sha512', $trimmed, 64, 'sssi-root:' . $purpose);
}

/**
 * Resolve active or specific key version from DATA_KEYS keyring.
 *
 * @param array<string, mixed> $config
 * @return array{version: string, key: string}|null
 */
function sssi_resolve_data_key(array $config, ?string $requestedVersion = null): ?array
{
    $keys = $config['DATA_KEYS'] ?? [];
    if (!is_array($keys)) {
        return null;
    }

    $version = $requestedVersion ?? (string) ($config['ACTIVE_KEY_VERSION'] ?? 'v1');
    $raw = $keys[$version] ?? null;
    if (sssi_crypto_is_placeholder($raw)) {
        return null;
    }

    return [
        'version' => $version,
        'key' => sssi_derive_binary_secret((string) $raw, 'data-key:' . $version),
    ];
}

function sssi_has_active_data_key(array $config): bool
{
    return sssi_resolve_data_key($config) !== null;
}

/**
 * Encrypt a sensitive string field using HKDF-SHA512 + AES-256-GCM with contextual AAD.
 * Envelope format: pq1:<version>:<b64url_salt16>.<b64url_iv12>.<b64url_tag16>.<b64url_ct>
 *
 * @param array<string, mixed> $config
 */
function sssi_encrypt_field(?string $plaintext, string $aad, array $config): ?string
{
    if ($plaintext === null || $plaintext === '') {
        return null;
    }
    if (str_starts_with($plaintext, SSSI_PQ_FIELD_PREFIX)) {
        return $plaintext;
    }

    $keyInfo = sssi_resolve_data_key($config);
    if ($keyInfo === null) {
        throw new RuntimeException('Post-quantum DATA_KEYS master key is not configured.');
    }

    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $derivedKey = hash_hkdf('sha512', $keyInfo['key'], 32, 'field:' . $aad, $salt);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $plaintext,
        'aes-256-gcm',
        $derivedKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad,
        16
    );

    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Field AES-256-GCM encryption failed.');
    }

    $b64 = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    return SSSI_PQ_FIELD_PREFIX . $keyInfo['version'] . ':'
        . $b64($salt) . '.' . $b64($iv) . '.' . $b64($tag) . '.' . $b64($ciphertext);
}

/**
 * Decrypt a pq1: AES-256-GCM field value, verifying auth tag & contextual AAD.
 * Legacy non-pq1 plaintext values pass through for seamless backwards compatibility.
 *
 * @param array<string, mixed> $config
 */
function sssi_decrypt_field(?string $stored, string $aad, array $config): ?string
{
    if ($stored === null || $stored === '') {
        return null;
    }
    if (!str_starts_with($stored, SSSI_PQ_FIELD_PREFIX)) {
        return $stored;
    }

    $rest = substr($stored, strlen(SSSI_PQ_FIELD_PREFIX));
    $colonPos = strpos($rest, ':');
    if ($colonPos === false) {
        throw new RuntimeException('Malformed encrypted field envelope.');
    }

    $version = substr($rest, 0, $colonPos);
    $payload = substr($rest, $colonPos + 1);
    $parts = explode('.', $payload, 4);
    if (count($parts) !== 4) {
        throw new RuntimeException('Malformed encrypted field segments.');
    }

    $keyInfo = sssi_resolve_data_key($config, $version);
    if ($keyInfo === null) {
        throw new RuntimeException('Missing decryption key version: ' . $version);
    }

    $unb64 = static function (string $str): string {
        $pad = (4 - (strlen($str) % 4)) % 4;
        $raw = base64_decode(strtr($str, '-_', '+/') . str_repeat('=', $pad), true);
        if (!is_string($raw)) {
            throw new RuntimeException('Invalid base64url segment.');
        }
        return $raw;
    };

    $salt = $unb64($parts[0]);
    $iv = $unb64($parts[1]);
    $tag = $unb64($parts[2]);
    $ciphertext = $unb64($parts[3]);

    if (strlen($salt) !== 16 || strlen($iv) !== 12 || strlen($tag) !== 16) {
        throw new RuntimeException('Invalid encrypted field lengths.');
    }

    $derivedKey = hash_hkdf('sha512', $keyInfo['key'], 32, 'field:' . $aad, $salt);
    $plaintext = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        $derivedKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad
    );

    if (!is_string($plaintext)) {
        throw new RuntimeException('AES-256-GCM authentication tag or AAD verification failed.');
    }
    return $plaintext;
}

/**
 * Compute a keyed 512-bit HMAC-SHA512 blind index (128 hex chars) for encrypted lookup/dedup.
 *
 * @param array<string, mixed> $config
 */
function sssi_blind_index(?string $value, string $domain, array $config): ?string
{
    if ($value === null) {
        return null;
    }
    $normalized = strtolower(preg_replace('/\s+/', '', trim($value)) ?? '');
    if ($normalized === '') {
        return null;
    }

    $rawKey = $config['BLIND_INDEX_KEY'] ?? '';
    if (sssi_crypto_is_placeholder($rawKey)) {
        $keyInfo = sssi_resolve_data_key($config);
        if ($keyInfo === null) {
            return null;
        }
        $secret = hash_hkdf('sha512', $keyInfo['key'], 64, 'blind-fallback');
    } else {
        $secret = sssi_derive_binary_secret((string) $rawKey, 'blind-index');
    }

    return hash_hmac('sha512', $domain . '|' . $normalized, $secret);
}

/**
 * Encrypt raw file bytes (e.g., uploaded CV) with HKDF-SHA512 + AES-256-GCM.
 * Binary format: "SSSIQCV1" (8B) | verLen (1B) | ver | salt (32B) | iv (12B) | tag (16B) | ciphertext
 *
 * @param array<string, mixed> $config
 */
function sssi_encrypt_file_gcm(string $bytes, string $aad, array $config): string
{
    $keyInfo = sssi_resolve_data_key($config);
    if ($keyInfo === null) {
        throw new RuntimeException('Post-quantum DATA_KEYS master key is not configured for file vault.');
    }

    $version = $keyInfo['version'];
    if (strlen($version) > 32 || $version === '') {
        throw new RuntimeException('Invalid key version identifier.');
    }

    $salt = random_bytes(32);
    $iv = random_bytes(12);
    $fileKey = hash_hkdf('sha512', $keyInfo['key'], 32, 'file:' . $aad, $salt);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $bytes,
        'aes-256-gcm',
        $fileKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad,
        16
    );

    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('CV vault AES-256-GCM encryption failed.');
    }

    return SSSI_PQ_FILE_MAGIC . chr(strlen($version)) . $version . $salt . $iv . $tag . $ciphertext;
}

/**
 * Decrypt an SSSIQCV1 encrypted vault file in memory and verify tag + AAD.
 *
 * @param array<string, mixed> $config
 */
function sssi_decrypt_file_gcm(string $blob, string $aad, array $config): string
{
    $magicLen = strlen(SSSI_PQ_FILE_MAGIC);
    if (!str_starts_with($blob, SSSI_PQ_FILE_MAGIC) || strlen($blob) < ($magicLen + 62)) {
        throw new RuntimeException('Invalid encrypted CV vault header.');
    }

    $verLen = ord($blob[$magicLen]);
    $offset = $magicLen + 1;
    if ($verLen < 1 || $verLen > 32 || strlen($blob) < ($offset + $verLen + 60)) {
        throw new RuntimeException('Invalid encrypted CV vault version header.');
    }

    $version = substr($blob, $offset, $verLen);
    $offset += $verLen;
    $salt = substr($blob, $offset, 32);
    $iv = substr($blob, $offset + 32, 12);
    $tag = substr($blob, $offset + 44, 16);
    $ciphertext = substr($blob, $offset + 60);

    $keyInfo = sssi_resolve_data_key($config, $version);
    if ($keyInfo === null) {
        throw new RuntimeException('Missing CV decryption key version: ' . $version);
    }

    $fileKey = hash_hkdf('sha512', $keyInfo['key'], 32, 'file:' . $aad, $salt);
    $plaintext = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        $fileKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad
    );

    if (!is_string($plaintext)) {
        throw new RuntimeException('CV vault decryption or authentication failed.');
    }
    return $plaintext;
}

function sssi_hash_token_512(string $rawToken): string
{
    return hash('sha512', $rawToken);
}

/**
 * Compute HMAC-SHA512 chain digest for tamper-evident audit_logs rows.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $config
 */
function sssi_audit_row_hmac(string $prevHash, array $row, array $config): string
{
    $rawKey = $config['AUDIT_CHAIN_KEY'] ?? '';
    if (sssi_crypto_is_placeholder($rawKey)) {
        $rawKey = $config['SESSION_SECRET'] ?? '';
    }
    if (sssi_crypto_is_placeholder($rawKey)) {
        $keyInfo = sssi_resolve_data_key($config);
        $secret = $keyInfo !== null
            ? hash_hkdf('sha512', $keyInfo['key'], 64, 'audit-chain-fallback')
            : hash('sha512', 'sssi-local-audit-fallback', true);
    } else {
        $secret = sssi_derive_binary_secret((string) $rawKey, 'audit-chain');
    }

    $canonical = implode('|', [
        $prevHash,
        (string) ($row['created_at'] ?? ''),
        (string) ($row['user_id'] ?? ''),
        (string) ($row['actor_label'] ?? ''),
        (string) ($row['action'] ?? ''),
        (string) ($row['target'] ?? ''),
        (string) ($row['details'] ?? ''),
        (string) ($row['ip_address'] ?? ''),
    ]);

    return hash_hmac('sha512', $canonical, $secret);
}
