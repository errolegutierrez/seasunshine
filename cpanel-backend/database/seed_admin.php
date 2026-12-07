<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — CLI-Only RBAC & Head of Operations Admin Seeder
 *
 * Usage:
 *   php cpanel-backend/database/seed_admin.php
 *   php cpanel-backend/database/seed_admin.php --email=ops@seasunshineshipping.com.ph --name="SSSI Head of Operations"
 *   php cpanel-backend/database/seed_admin.php --reset-admin
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: CLI execution only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/mission-control/_auth.php';

$options = getopt('', ['email::', 'name::', 'password::', 'reset-admin']);
$email = is_string($options['email'] ?? null) && trim($options['email']) !== ''
    ? strtolower(trim($options['email']))
    : 'ops.admin@seasunshineshipping.com.ph';
$name = is_string($options['name'] ?? null) && trim($options['name']) !== ''
    ? trim($options['name'])
    : 'SSSI Head of Operations';
$providedPassword = is_string($options['password'] ?? null) && $options['password'] !== ''
    ? $options['password']
    : null;
$resetAdmin = array_key_exists('reset-admin', $options);

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Invalid --email provided.\n");
    exit(1);
}

$config = sssi_load_config();
$pdo = sssi_db($config);

$systemRoles = [
    'admin' => 'Head of Operations (Admin)',
    'crewing' => 'Crewing Officer',
    'editor' => 'Content Editor (Zero PII)',
];

$pdo->beginTransaction();

try {
    $roleIds = [];
    $findRole = $pdo->prepare('SELECT id FROM roles WHERE slug = :slug LIMIT 1');
    $insertRole = $pdo->prepare(
        'INSERT INTO roles (slug, label, is_system, created_at) VALUES (:slug, :label, 1, :created_at)'
    );
    $insertPerm = $pdo->prepare(
        'INSERT INTO role_permissions (role_id, permission_key) VALUES (:role_id, :permission_key)'
    );
    $checkPerm = $pdo->prepare(
        'SELECT 1 FROM role_permissions WHERE role_id = :role_id AND permission_key = :permission_key LIMIT 1'
    );

    foreach ($systemRoles as $slug => $label) {
        $findRole->execute([':slug' => $slug]);
        $existingId = $findRole->fetchColumn();
        if ($existingId === false) {
            $insertRole->execute([
                ':slug' => $slug,
                ':label' => $label,
                ':created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $roleId = (int) $pdo->lastInsertId();
        } else {
            $roleId = (int) $existingId;
        }
        $roleIds[$slug] = $roleId;

        foreach (MC_DEFAULT_ROLE_PERMISSIONS[$slug] as $permKey) {
            $checkPerm->execute([':role_id' => $roleId, ':permission_key' => $permKey]);
            if ($checkPerm->fetchColumn() === false) {
                $insertPerm->execute([':role_id' => $roleId, ':permission_key' => $permKey]);
            }
        }
    }

    // Seed baseline public site controls from Verified Fact Registry (idempotent)
    $defaultSettings = [
        'desk_online' => '1',
        'active_wave' => 'Wave 1: Dry Cargo & Car Carriers',
        'urgent_ranks_json' => json_encode([
            'Master (Capesize)',
            'Chief Engineer (Bulk)',
            'Chief Officer (Container)',
            '2nd Engineer (Car Carrier)',
            'OPITO Chief Engineer (Offshore)',
        ], JSON_UNESCAPED_SLASHES),
        'whatsapp_b2b' => (string) ($config['B2B_WHATSAPP_NUMBER'] ?? '639608407698'),
        'wechat_b2b' => (string) ($config['WECHAT_OPS_ID'] ?? 'SSSI_Manila_Ops'),
        'whatsapp_seafarer' => (string) ($config['B2C_WHATSAPP_NUMBER'] ?? '639063581761'),
        'youtube_vetting_id' => '',
        'capability_deck_filename' => '',
        'capability_deck_version' => '',
    ];

    $checkSetting = $pdo->prepare('SELECT 1 FROM site_settings WHERE setting_key = :k LIMIT 1');
    $insertSetting = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :u)'
    );
    foreach ($defaultSettings as $sKey => $sVal) {
        $checkSetting->execute([':k' => $sKey]);
        if ($checkSetting->fetchColumn() === false) {
            $insertSetting->execute([
                ':k' => $sKey,
                ':v' => (string) $sVal,
                ':u' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    // Seed or reset Head of Operations admin user
    $findUser = $pdo->prepare('SELECT id, email, totp_secret FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
    $findUser->execute([':email' => $email]);
    $existingUser = $findUser->fetch();

    $plainPassword = null;
    $totpSecret = null;
    $adminUserId = null;

    if (!is_array($existingUser)) {
        $plainPassword = $providedPassword ?? bin2hex(random_bytes(10));
        $passwordHash = password_hash($plainPassword, PASSWORD_ARGON2ID);
        $totpSecret = mc_totp_generate_secret();
        $storedTotpSecret = mc_encrypt_totp_secret($totpSecret, $email, $config);

        $insUser = $pdo->prepare(
            'INSERT INTO users (name, email, password_hash, role_id, totp_secret, totp_enabled, is_active, created_at)
             VALUES (:name, :email, :password_hash, :role_id, :totp_secret, 1, 1, :created_at)'
        );
        $insUser->execute([
            ':name' => $name,
            ':email' => $email,
            ':password_hash' => $passwordHash,
            ':role_id' => $roleIds['admin'],
            ':totp_secret' => $storedTotpSecret,
            ':created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $adminUserId = (int) $pdo->lastInsertId();
        mc_audit_log($pdo, 'ADMIN_SEEDED', $email, 'Initial Head of Operations account and default RBAC matrix seeded', $adminUserId, 'CLI Seeder');
    } elseif ($resetAdmin) {
        $plainPassword = $providedPassword ?? bin2hex(random_bytes(10));
        $passwordHash = password_hash($plainPassword, PASSWORD_ARGON2ID);
        $totpSecret = mc_totp_generate_secret();
        $storedTotpSecret = mc_encrypt_totp_secret($totpSecret, $email, $config);

        $updUser = $pdo->prepare(
            'UPDATE users SET name = :name, password_hash = :password_hash, role_id = :role_id, totp_secret = :totp_secret, totp_enabled = 1, is_active = 1 WHERE id = :id'
        );
        $updUser->execute([
            ':name' => $name,
            ':password_hash' => $passwordHash,
            ':role_id' => $roleIds['admin'],
            ':totp_secret' => $storedTotpSecret,
            ':id' => (int) $existingUser['id'],
        ]);
        $adminUserId = (int) $existingUser['id'];
        mc_audit_log($pdo, 'ADMIN_RESET', $email, 'Admin password and TOTP secret reset via CLI', $adminUserId, 'CLI Seeder');
    } else {
        $adminUserId = (int) $existingUser['id'];
        $totpSecret = (string) ($existingUser['totp_secret'] ?? '');
    }

    $pdo->commit();

    echo "=== SSSI Mission Control Seed Complete ===\n";
    echo "Roles seeded: admin (10 perms), crewing (4 perms), editor (2 perms)\n";
    echo "Admin Email: {$email}\n";
    if ($plainPassword !== null) {
        $issuer = (string) ($config['TOTP_ISSUER'] ?? 'Sea Sunshine Shipping Mission Control');
        $uri = mc_totp_provisioning_uri($email, (string) $totpSecret, $issuer);
        echo "Generated Password: {$plainPassword}\n";
        echo "TOTP Base32 Secret: {$totpSecret}\n";
        echo "TOTP Provisioning URI: {$uri}\n";
    } else {
        echo "Admin account already exists (pass --reset-admin to rotate password & TOTP secret).\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}
