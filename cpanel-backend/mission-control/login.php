<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Login (Argon2id + RFC 6238 TOTP 2FA)
 */

require_once __DIR__ . '/_auth.php';

mc_enforce_https();
mc_start_session();

$config = sssi_load_config();
$pdo = sssi_db($config);

$existingUser = mc_current_user($pdo);
if ($existingUser !== null) {
    header('Location: ' . mc_default_landing_page($existingUser), true, 302);
    exit;
}

$error = '';
$notice = '';

$reason = (string) ($_GET['reason'] ?? '');
if ($reason === 'timeout') {
    $notice = 'Your session expired after 30 minutes of inactivity. Please sign in again.';
} elseif ($reason === 'suspended') {
    $notice = 'Your Mission Control account session was terminated or disabled.';
} elseif ($reason === 'logout') {
    $notice = 'You have been signed out cleanly.';
}

$pendingUserId = (int) ($_SESSION['mc_pending_user_id'] ?? 0);
$pendingAt = (int) ($_SESSION['mc_pending_at'] ?? 0);
if ($pendingUserId > 0 && (time() - $pendingAt) > 600) {
    unset($_SESSION['mc_pending_user_id'], $_SESSION['mc_pending_at']);
    $pendingUserId = 0;
    $notice = 'Two-factor challenge timed out. Please re-enter your credentials.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    mc_verify_csrf($_POST['csrf_token'] ?? null, false);
    $action = (string) ($_POST['action'] ?? 'step1_password');
    $ip = mc_client_ip();

    if ($action === 'cancel_2fa') {
        unset($_SESSION['mc_pending_user_id'], $_SESSION['mc_pending_at']);
        header('Location: login.php', true, 302);
        exit;
    }

    if ($action === 'step1_password') {
        $email = sssi_validate_email($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');

        $lockout = mc_check_lockout($pdo, $email ?? '', $ip, $config);
        if ($lockout['locked']) {
            $mins = max(1, (int) ceil($lockout['retry_after'] / 60));
            $error = sprintf('Too many failed attempts. Login temporarily locked for %d minute(s).', $mins);
        } elseif ($email === null || $password === '') {
            $error = 'Enter a valid SSSI staff email and password.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT u.id, u.name, u.email, u.password_hash, u.totp_secret, u.totp_enabled, u.is_active
                 FROM users u
                 WHERE LOWER(u.email) = LOWER(:email)
                 LIMIT 1'
            );
            $stmt->execute([':email' => $email]);
            $user = $stmt->fetch();

            $validPassword = is_array($user)
                && (int) ($user['is_active'] ?? 0) === 1
                && password_verify($password, (string) ($user['password_hash'] ?? ''));

            if (!$validPassword) {
                mc_record_login_attempt($pdo, $email, $ip, false);
                mc_audit_log(
                    $pdo,
                    'LOGIN_FAILED',
                    $email,
                    'Invalid password or inactive account',
                    is_array($user) ? (int) $user['id'] : null,
                    $email
                );
                $error = 'Invalid credentials or inactive account.';
            } else {
                // Ensure a TOTP secret exists for mandatory 2FA enrollment (encrypted at rest)
                if (trim((string) ($user['totp_secret'] ?? '')) === '') {
                    $newSecret = mc_totp_generate_secret();
                    $encSecret = mc_encrypt_totp_secret($newSecret, (string) $user['email'], $config);
                    $upd = $pdo->prepare('UPDATE users SET totp_secret = :secret, totp_enabled = 0 WHERE id = :id');
                    $upd->execute([':secret' => $encSecret, ':id' => (int) $user['id']]);
                }

                session_regenerate_id(true);
                $_SESSION['mc_pending_user_id'] = (int) $user['id'];
                $_SESSION['mc_pending_at'] = time();
                $pendingUserId = (int) $user['id'];
            }
        }
    } elseif ($action === 'step2_totp') {
        if ($pendingUserId <= 0) {
            $error = 'Two-factor session expired. Please sign in with your password first.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT id, name, email, totp_secret, totp_enabled, is_active
                 FROM users
                 WHERE id = :id
                 LIMIT 1'
            );
            $stmt->execute([':id' => $pendingUserId]);
            $user = $stmt->fetch();

            if (!is_array($user) || (int) ($user['is_active'] ?? 0) !== 1) {
                unset($_SESSION['mc_pending_user_id'], $_SESSION['mc_pending_at']);
                $pendingUserId = 0;
                $error = 'Account is inactive or unavailable.';
            } else {
                $lockout = mc_check_lockout($pdo, (string) $user['email'], $ip, $config);
                if ($lockout['locked']) {
                    unset($_SESSION['mc_pending_user_id'], $_SESSION['mc_pending_at']);
                    $pendingUserId = 0;
                    $mins = max(1, (int) ceil($lockout['retry_after'] / 60));
                    $error = sprintf('Too many failed attempts. Login temporarily locked for %d minute(s).', $mins);
                } else {
                    $code = (string) ($_POST['totp_code'] ?? '');
                    $plainSecret = mc_decrypt_totp_secret((string) ($user['totp_secret'] ?? ''), (string) $user['email'], $config);
                    if (!mc_totp_verify($plainSecret, $code, 1)) {
                        mc_record_login_attempt($pdo, (string) $user['email'], $ip, false);
                        mc_audit_log(
                            $pdo,
                            'LOGIN_2FA_FAILED',
                            (string) $user['email'],
                            'Invalid RFC 6238 TOTP authenticator code',
                            (int) $user['id'],
                            (string) $user['name']
                        );
                        $error = 'Invalid 6-digit authenticator code. Please try again.';
                    } else {
                        $nowUtc = gmdate('Y-m-d H:i:s');
                        $upd = $pdo->prepare('UPDATE users SET totp_enabled = 1, last_login = :last_login WHERE id = :id');
                        $upd->execute([':last_login' => $nowUtc, ':id' => (int) $user['id']]);

                        mc_record_login_attempt($pdo, (string) $user['email'], $ip, true);

                        session_regenerate_id(true);
                        unset($_SESSION['mc_pending_user_id'], $_SESSION['mc_pending_at']);
                        $_SESSION['mc_user_id'] = (int) $user['id'];
                        $_SESSION['mc_2fa_verified'] = true;
                        $_SESSION['mc_last_activity'] = time();

                        mc_audit_log(
                            $pdo,
                            'LOGIN_SUCCESS',
                            (string) $user['email'],
                            'Argon2id password + RFC 6238 TOTP 2FA verified',
                            (int) $user['id'],
                            (string) $user['name']
                        );

                        $loggedInUser = mc_current_user($pdo, true);
                        header('Location: ' . ($loggedInUser !== null ? mc_default_landing_page($loggedInUser) : 'index.php'), true, 302);
                        exit;
                    }
                }
            }
        }
    }
}

$pendingUser = null;
$enrollmentUri = '';
if ($pendingUserId > 0) {
    $stmt = $pdo->prepare('SELECT id, name, email, totp_secret, totp_enabled FROM users WHERE id = :id AND is_active = 1 LIMIT 1');
    $stmt->execute([':id' => $pendingUserId]);
    $row = $stmt->fetch();
    if (is_array($row)) {
        $pendingUser = $row;
        if ((int) ($row['totp_enabled'] ?? 0) === 0 && !empty($row['totp_secret'])) {
            $issuer = (string) ($config['TOTP_ISSUER'] ?? 'Sea Sunshine Shipping Mission Control');
            $plainSecret = mc_decrypt_totp_secret((string) $row['totp_secret'], (string) $row['email'], $config);
            $pendingUser['_plain_totp_secret'] = $plainSecret;
            $enrollmentUri = mc_totp_provisioning_uri((string) $row['email'], $plainSecret, $issuer);
        }
    } else {
        unset($_SESSION['mc_pending_user_id'], $_SESSION['mc_pending_at']);
        $pendingUserId = 0;
    }
}

$csrfToken = mc_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Mission Control Sign In — Sea Sunshine Shipping, Inc.</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet" />
  <style>
    :root {
      --canvas: #FAF9F6;
      --stone: #F2F0EC;
      --surface: #FFFFFF;
      --hairline: #E5E2DC;
      --ink: #0F1C26;
      --muted: #4A5568;
      --subtle: #64748B;
      --crimson: #A80000;
      --crimson-hover: #850000;
      --crimson-tint: #FDF2F2;
      --crimson-border: #F0D4D4;
      --emerald: #0F766E;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      background: var(--canvas);
      color: var(--ink);
      font-family: 'Inter', system-ui, -apple-system, sans-serif;
      display: flex;
      flex-direction: column;
      justify-content: center;
      align-items: center;
      padding: 24px;
    }
    .shell { width: 100%; max-width: 440px; }
    .brand {
      display: flex;
      align-items: center;
      gap: 12px;
      margin-bottom: 18px;
      justify-content: center;
    }
    .brand-title {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-weight: 800;
      font-size: 15px;
      letter-spacing: 0.04em;
      color: var(--ink);
    }
    .brand-sub {
      font-family: 'JetBrains Mono', monospace;
      font-size: 10px;
      font-weight: 700;
      letter-spacing: 0.12em;
      color: var(--crimson);
      text-transform: uppercase;
      margin-top: 2px;
    }
    .card {
      background: var(--surface);
      border: 1px solid var(--hairline);
      border-top: 3px solid var(--crimson);
      border-radius: 16px;
      padding: 28px;
      box-shadow: 0 6px 24px rgba(15, 28, 38, 0.05);
    }
    h1 {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 21px;
      font-weight: 800;
      margin: 0 0 6px;
      letter-spacing: -0.02em;
    }
    .lead {
      font-size: 13px;
      color: var(--muted);
      line-height: 1.5;
      margin: 0 0 20px;
    }
    .alert {
      border-radius: 10px;
      padding: 11px 13px;
      font-size: 12px;
      font-weight: 600;
      line-height: 1.45;
      margin-bottom: 16px;
    }
    .alert-err {
      background: var(--crimson-tint);
      border: 1px solid var(--crimson-border);
      color: var(--crimson);
    }
    .alert-info {
      background: var(--stone);
      border: 1px solid var(--hairline);
      color: var(--ink);
    }
    label {
      display: block;
      font-family: 'JetBrains Mono', monospace;
      font-size: 10px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.08em;
      color: var(--subtle);
      margin-bottom: 6px;
    }
    input[type="email"],
    input[type="password"],
    input[type="text"] {
      width: 100%;
      padding: 11px 13px;
      border-radius: 10px;
      border: 1px solid var(--hairline);
      background: var(--canvas);
      color: var(--ink);
      font-size: 13px;
      font-family: inherit;
      margin-bottom: 14px;
      outline: none;
    }
    input:focus {
      border-color: var(--crimson);
      background: var(--surface);
    }
    .totp-input {
      font-family: 'JetBrains Mono', monospace !important;
      font-size: 20px !important;
      font-weight: 700;
      letter-spacing: 0.28em;
      text-align: center;
    }
    .btn-primary {
      width: 100%;
      padding: 12px 16px;
      border: none;
      border-radius: 10px;
      background: var(--crimson);
      color: #FFFFFF;
      font-weight: 700;
      font-size: 13px;
      cursor: pointer;
      transition: background 0.15s ease;
    }
    .btn-primary:hover { background: var(--crimson-hover); }
    .btn-secondary {
      width: 100%;
      margin-top: 10px;
      padding: 10px 14px;
      border: 1px solid var(--hairline);
      border-radius: 10px;
      background: var(--canvas);
      color: var(--ink);
      font-weight: 600;
      font-size: 12px;
      cursor: pointer;
    }
    .enroll-box {
      background: var(--canvas);
      border: 1px solid var(--hairline);
      border-radius: 10px;
      padding: 14px;
      margin-bottom: 16px;
      font-size: 12px;
      color: var(--muted);
    }
    .mono-box {
      font-family: 'JetBrains Mono', monospace;
      font-size: 11px;
      color: var(--ink);
      background: var(--surface);
      border: 1px solid var(--hairline);
      border-radius: 8px;
      padding: 8px 10px;
      word-break: break-all;
      margin-top: 8px;
    }
    .meta-footer {
      margin-top: 18px;
      text-align: center;
      font-family: 'JetBrains Mono', monospace;
      font-size: 10px;
      color: var(--subtle);
      line-height: 1.6;
    }
  </style>
</head>
<body>
  <div class="shell">
    <div class="brand">
      <svg width="52" height="26" viewBox="0 0 116 56" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
        <circle cx="62" cy="14" r="10.5" fill="#A80000" />
        <path d="M6 37 L18 37 L18 22 L23 22 L25 19 L31 19 L31 40 L98 40 L101 37 L112 37 L101 49 L16 49 Z" stroke="#0F1C26" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
        <rect x="37" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
        <rect x="52" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
        <rect x="67" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
        <rect x="82" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
      </svg>
      <div>
        <div class="brand-title">SEA SUNSHINE SHIPPING, INC.</div>
        <div class="brand-sub">Mission Control &bull; Restricted Staff Portal</div>
      </div>
    </div>

    <div class="card">
      <?php if ($error !== ''): ?>
        <div class="alert alert-err" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>
      <?php if ($notice !== ''): ?>
        <div class="alert alert-info"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <?php if ($pendingUser === null): ?>
        <h1>Staff Sign In</h1>
        <p class="lead">Authenticate with your SSSI staff account. Two-factor authenticator verification (RFC 6238 TOTP) is required on every session.</p>
        <form method="post" action="login.php" autocomplete="off">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
          <input type="hidden" name="action" value="step1_password" />

          <label for="mc-email">Staff Email</label>
          <input id="mc-email" type="email" name="email" required autofocus placeholder="staff@seasunshineshipping.com.ph" />

          <label for="mc-password">Password</label>
          <input id="mc-password" type="password" name="password" required placeholder="Enter Argon2id-protected password" />

          <button type="submit" class="btn-primary">Continue to 2FA Verification &rarr;</button>
        </form>
      <?php else: ?>
        <h1>Two-Factor Verification</h1>
        <p class="lead">Signed in as <strong><?= htmlspecialchars((string) $pendingUser['email'], ENT_QUOTES, 'UTF-8') ?></strong>. Enter the 6-digit code from your authenticator app.</p>

        <?php if ($enrollmentUri !== ''): ?>
          <div class="enroll-box">
            <strong>First-Time 2FA Enrollment:</strong> Add this account to Google Authenticator, Authy, or 1Password using the Base32 key or URI below, then enter the generated 6-digit code to activate your account.
            <div class="mono-box">Secret: <?= htmlspecialchars((string) ($pendingUser['_plain_totp_secret'] ?? $pendingUser['totp_secret']), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="mono-box">URI: <?= htmlspecialchars($enrollmentUri, ENT_QUOTES, 'UTF-8') ?></div>
          </div>
        <?php endif; ?>

        <form method="post" action="login.php" autocomplete="off">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
          <input type="hidden" name="action" value="step2_totp" />

          <label for="mc-totp">6-Digit Authenticator Code</label>
          <input id="mc-totp" class="totp-input" type="text" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autofocus placeholder="000000" />

          <button type="submit" class="btn-primary">Verify &amp; Enter Mission Control</button>
        </form>

        <form method="post" action="login.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
          <input type="hidden" name="action" value="cancel_2fa" />
          <button type="submit" class="btn-secondary">Cancel &amp; Switch Account</button>
        </form>
      <?php endif; ?>
    </div>

    <div class="meta-footer">
      ISO 9001: PH187-QC &bull; TQCSI / JAS-ANZ &bull; POEA-043-SB-060221-R-MLC<br />
      NOINDEX &bull; 30-Min Idle Timeout &bull; RA 10173 Audited Access
    </div>
  </div>
</body>
</html>
