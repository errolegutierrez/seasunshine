<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Logout (POST + CSRF Only)
 */

require_once __DIR__ . '/_auth.php';

mc_enforce_https();
mc_start_session();

$user = mc_current_user();

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . ($user !== null ? 'index.php' : 'login.php'), true, 302);
    exit;
}

mc_verify_csrf($_POST['csrf_token'] ?? null, false);

if ($user !== null) {
    $pdo = sssi_db();
    mc_audit_log(
        $pdo,
        'LOGOUT',
        (string) $user['email'],
        'Staff user signed out cleanly',
        (int) $user['id'],
        (string) $user['name']
    );
}

mc_destroy_session();
header('Location: login.php?reason=logout', true, 302);
exit;
