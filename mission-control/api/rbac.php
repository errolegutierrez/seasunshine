<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);

function mc_fetch_rbac_snapshot(PDO $pdo): array
{
    $users = $pdo->query(
        'SELECT u.id, u.name, u.email, u.role_id, u.totp_enabled, u.is_active, u.last_login, u.created_at,
                r.slug AS role_slug, r.label AS role_label
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         ORDER BY u.id ASC'
    )->fetchAll();

    $roles = $pdo->query('SELECT id, slug, label, is_system, created_at FROM roles ORDER BY is_system DESC, id ASC')->fetchAll();
    $permsRaw = $pdo->query('SELECT role_id, permission_key FROM role_permissions')->fetchAll();
    $rolePerms = [];
    foreach ($permsRaw as $rp) {
        $rid = (int) $rp['role_id'];
        $rolePerms[$rid][] = (string) $rp['permission_key'];
    }

    foreach ($roles as &$role) {
        $role['id'] = (int) $role['id'];
        $role['is_system'] = (int) $role['is_system'] === 1;
        $role['permissions'] = $rolePerms[$role['id']] ?? [];
    }
    unset($role);

    foreach ($users as &$u) {
        $u['id'] = (int) $u['id'];
        $u['role_id'] = (int) $u['role_id'];
        $u['totp_enabled'] = (int) $u['totp_enabled'] === 1;
        $u['is_active'] = (int) $u['is_active'] === 1;
    }
    unset($u);

    return [
        'users' => $users,
        'roles' => $roles,
        'permission_catalog' => MC_PERMISSIONS,
    ];
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_permission('rbac.manage', true, $pdo);
    sssi_json_response(200, array_merge(['ok' => true], mc_fetch_rbac_snapshot($pdo)));
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$actor = require_permission('rbac.manage', true, $pdo);
$input = sssi_read_json_body();
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? ''));

if ($action === 'create_user') {
    $name = sssi_sanitize_text($input['name'] ?? '', 120);
    $email = sssi_validate_email($input['email'] ?? '');
    $roleId = (int) ($input['role_id'] ?? 0);
    $password = (string) ($input['password'] ?? '');

    if ($name === '' || $email === null || $roleId <= 0 || strlen($password) < 10) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Name, valid email, role, and password (>= 10 characters) are required.']);
    }

    $chkEmail = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
    $chkEmail->execute([':email' => $email]);
    if ($chkEmail->fetchColumn() !== false) {
        sssi_json_response(409, ['ok' => false, 'error' => 'A staff account with this email already exists.']);
    }

    $chkRole = $pdo->prepare('SELECT slug FROM roles WHERE id = :id LIMIT 1');
    $chkRole->execute([':id' => $roleId]);
    $roleSlug = $chkRole->fetchColumn();
    if ($roleSlug === false) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Selected role does not exist.']);
    }

    $totpSecret = mc_totp_generate_secret();
    $storedTotpSecret = mc_encrypt_totp_secret($totpSecret, strtolower($email), $config);
    $passwordHash = password_hash($password, PASSWORD_ARGON2ID);
    $ins = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role_id, totp_secret, totp_enabled, is_active, created_at)
         VALUES (:name, :email, :hash, :role_id, :secret, 0, 1, :created_at)'
    );
    $ins->execute([
        ':name' => $name,
        ':email' => strtolower($email),
        ':hash' => $passwordHash,
        ':role_id' => $roleId,
        ':secret' => $storedTotpSecret,
        ':created_at' => gmdate('Y-m-d H:i:s'),
    ]);

    $issuer = (string) ($config['TOTP_ISSUER'] ?? 'Sea Sunshine Shipping Mission Control');
    $uri = mc_totp_provisioning_uri(strtolower($email), $totpSecret, $issuer);

    mc_audit_log($pdo, 'RBAC_USER_CREATE', strtolower($email), "Created staff account with role {$roleSlug}", (int) $actor['id'], (string) $actor['name']);
    sssi_json_response(201, array_merge([
        'ok' => true,
        'totp_provisioning' => ['secret' => $totpSecret, 'uri' => $uri],
    ], mc_fetch_rbac_snapshot($pdo)));
}

if ($action === 'update_user') {
    $targetId = (int) ($input['user_id'] ?? 0);
    $roleId = (int) ($input['role_id'] ?? 0);
    $isActive = !empty($input['is_active']) ? 1 : 0;
    $newPassword = (string) ($input['password'] ?? '');
    $reset2fa = !empty($input['reset_2fa']);

    $stmt = $pdo->prepare('SELECT id, name, email, role_id, is_active FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $targetId]);
    $target = $stmt->fetch();
    if (!is_array($target)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'Staff user not found.']);
    }

    // Anti-self-lockout guard 1: block suspending yourself
    if ($targetId === (int) $actor['id'] && $isActive === 0) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Anti-Self-Lockout: You cannot suspend your own active admin account.']);
    }

    // Anti-self-lockout guard 2: block removing rbac.manage from yourself via role change
    $permChk = $pdo->prepare("SELECT 1 FROM role_permissions WHERE role_id = :rid AND permission_key = 'rbac.manage' LIMIT 1");
    $permChk->execute([':rid' => $roleId]);
    $targetRoleHasRbac = $permChk->fetchColumn() !== false;
    if ($targetId === (int) $actor['id'] && !$targetRoleHasRbac) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Anti-Self-Lockout: Your own role must retain rbac.manage.']);
    }

    $fields = ['role_id = :role_id', 'is_active = :is_active'];
    $params = [':role_id' => $roleId, ':is_active' => $isActive, ':id' => $targetId];

    if ($newPassword !== '') {
        if (strlen($newPassword) < 10) {
            sssi_json_response(422, ['ok' => false, 'error' => 'Replacement password must be at least 10 characters.']);
        }
        $fields[] = 'password_hash = :hash';
        $params[':hash'] = password_hash($newPassword, PASSWORD_ARGON2ID);
    }

    $provisioning = null;
    if ($reset2fa) {
        $newSecret = mc_totp_generate_secret();
        $fields[] = 'totp_secret = :secret';
        $fields[] = 'totp_enabled = 0';
        $params[':secret'] = mc_encrypt_totp_secret($newSecret, (string) $target['email'], $config);
        $issuer = (string) ($config['TOTP_ISSUER'] ?? 'Sea Sunshine Shipping Mission Control');
        $provisioning = ['secret' => $newSecret, 'uri' => mc_totp_provisioning_uri((string) $target['email'], $newSecret, $issuer)];
    }

    $sql = 'UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = :id';
    $pdo->prepare($sql)->execute($params);

    mc_audit_log(
        $pdo,
        'RBAC_USER_UPDATE',
        (string) $target['email'],
        sprintf('role_id=%d, active=%d, pwd_reset=%s, 2fa_reset=%s', $roleId, $isActive, $newPassword !== '' ? 'yes' : 'no', $reset2fa ? 'yes' : 'no'),
        (int) $actor['id'],
        (string) $actor['name']
    );

    sssi_json_response(200, array_merge([
        'ok' => true,
        'totp_provisioning' => $provisioning,
    ], mc_fetch_rbac_snapshot($pdo)));
}

if ($action === 'create_role') {
    $slug = strtolower(preg_replace('/[^a-z0-9_-]/', '', (string) ($input['slug'] ?? '')) ?? '');
    $label = sssi_sanitize_text($input['label'] ?? '', 120);
    if ($slug === '' || $label === '') {
        sssi_json_response(422, ['ok' => false, 'error' => 'Valid role slug and label are required.']);
    }

    $chk = $pdo->prepare('SELECT 1 FROM roles WHERE slug = :slug LIMIT 1');
    $chk->execute([':slug' => $slug]);
    if ($chk->fetchColumn() !== false) {
        sssi_json_response(409, ['ok' => false, 'error' => 'Role slug already exists.']);
    }

    $ins = $pdo->prepare('INSERT INTO roles (slug, label, is_system, created_at) VALUES (:slug, :label, 0, :created_at)');
    $ins->execute([':slug' => $slug, ':label' => $label, ':created_at' => gmdate('Y-m-d H:i:s')]);
    $newRoleId = (int) $pdo->lastInsertId();

    $perms = is_array($input['permissions'] ?? null) ? $input['permissions'] : [];
    $insPerm = $pdo->prepare('INSERT INTO role_permissions (role_id, permission_key) VALUES (:rid, :pk)');
    foreach ($perms as $pk) {
        $pkStr = (string) $pk;
        if (array_key_exists($pkStr, MC_PERMISSIONS)) {
            $insPerm->execute([':rid' => $newRoleId, ':pk' => $pkStr]);
        }
    }

    mc_audit_log($pdo, 'RBAC_ROLE_CREATE', $slug, "Created custom role {$label}", (int) $actor['id'], (string) $actor['name']);
    sssi_json_response(201, array_merge(['ok' => true], mc_fetch_rbac_snapshot($pdo)));
}

if ($action === 'delete_role') {
    $roleId = (int) ($input['role_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id, slug, label, is_system FROM roles WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $roleId]);
    $role = $stmt->fetch();
    if (!is_array($role)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'Role not found.']);
    }
    if ((int) $role['is_system'] === 1) {
        sssi_json_response(422, ['ok' => false, 'error' => 'System roles (admin, crewing, editor, compliance) cannot be deleted.']);
    }

    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role_id = :id');
    $cntStmt->execute([':id' => $roleId]);
    if ((int) $cntStmt->fetchColumn() > 0) {
        sssi_json_response(409, ['ok' => false, 'error' => 'Reassign assigned staff members before deleting this role.']);
    }

    $pdo->prepare('DELETE FROM roles WHERE id = :id')->execute([':id' => $roleId]);
    mc_audit_log($pdo, 'RBAC_ROLE_DELETE', (string) $role['slug'], "Deleted custom role {$role['label']}", (int) $actor['id'], (string) $actor['name']);
    sssi_json_response(200, array_merge(['ok' => true], mc_fetch_rbac_snapshot($pdo)));
}

if ($action === 'toggle_permission') {
    $roleId = (int) ($input['role_id'] ?? 0);
    $permKey = trim((string) ($input['permission_key'] ?? ''));
    $enabled = !empty($input['enabled']);

    if (!array_key_exists($permKey, MC_PERMISSIONS)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Unknown RBAC permission key.']);
    }

    $stmt = $pdo->prepare('SELECT id, slug, is_system FROM roles WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $roleId]);
    $role = $stmt->fetch();
    if (!is_array($role)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'Role not found.']);
    }

    // Anti-self-lockout guard 3: never allow removing rbac.manage from admin or actor's own role
    if (!$enabled && $permKey === 'rbac.manage' && ((string) $role['slug'] === 'admin' || $roleId === (int) $actor['role_id'])) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Anti-Self-Lockout: rbac.manage cannot be revoked from admin or your active role.']);
    }

    if ($enabled) {
        $chk = $pdo->prepare('SELECT 1 FROM role_permissions WHERE role_id = :rid AND permission_key = :pk LIMIT 1');
        $chk->execute([':rid' => $roleId, ':pk' => $permKey]);
        if ($chk->fetchColumn() === false) {
            $pdo->prepare('INSERT INTO role_permissions (role_id, permission_key) VALUES (:rid, :pk)')->execute([':rid' => $roleId, ':pk' => $permKey]);
        }
    } else {
        $pdo->prepare('DELETE FROM role_permissions WHERE role_id = :rid AND permission_key = :pk')->execute([':rid' => $roleId, ':pk' => $permKey]);
    }

    mc_audit_log(
        $pdo,
        'RBAC_PERM_UPDATE',
        sprintf('%s:%s', $role['slug'], $permKey),
        $enabled ? 'Granted permission' : 'Revoked permission',
        (int) $actor['id'],
        (string) $actor['name']
    );

    sssi_json_response(200, array_merge(['ok' => true], mc_fetch_rbac_snapshot($pdo)));
}

sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported RBAC action.']);
