<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — CLI-Only Tamper-Evident Audit Log Chain Verifier
 * Walks audit_logs chronologically and verifies HMAC-SHA512 chaining across every row.
 *
 * Usage:
 *   php cpanel-backend/scripts/verify_audit_chain.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: CLI execution only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/api/_bootstrap.php';

$config = sssi_load_config();
$pdo = sssi_db($config);

$rows = $pdo->query(
    'SELECT id, user_id, actor_label, action, target, details, ip_address, prev_hash, row_hmac, created_at
     FROM audit_logs
     ORDER BY id ASC'
)->fetchAll();

$expectedPrev = str_repeat('0', 128);
$verified = 0;
$legacy = 0;
$tampered = [];

foreach ($rows as $row) {
    $prev = (string) ($row['prev_hash'] ?? '');
    $hmac = (string) ($row['row_hmac'] ?? '');

    if ($prev === '' && $hmac === '') {
        $legacy++;
        continue;
    }

    if (!hash_equals($expectedPrev, $prev)) {
        $tampered[] = [
            'id' => (int) $row['id'],
            'reason' => 'prev_hash chain mismatch (possible deletion or reordering)',
        ];
    } else {
        $calc = sssi_audit_row_hmac($prev, $row, $config);
        if (!hash_equals($calc, $hmac)) {
            $tampered[] = [
                'id' => (int) $row['id'],
                'reason' => 'row_hmac mismatch (row payload modified)',
            ];
        } else {
            $verified++;
        }
    }

    $expectedPrev = $hmac !== '' ? $hmac : $expectedPrev;
}

$ok = ($tampered === []);
echo json_encode([
    'ok' => $ok,
    'status' => $ok ? 'PASS' : 'FAIL',
    'total_rows' => count($rows),
    'verified_chained_rows' => $verified,
    'legacy_unchained_rows' => $legacy,
    'tampered_rows' => $tampered,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit($ok ? 0 : 1);
