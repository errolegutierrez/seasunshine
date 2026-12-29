<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
 * Outside-Webroot Production Configuration Template
 *
 * DEPLOYMENT INSTRUCTIONS (cPanel / Hostinger):
 * 1. Copy this file strictly OUTSIDE public_html to:
 *    - cPanel:    /home/<cpanel_user>/sssi_config/config.php
 *    - Hostinger: /home/<hostinger_user>/domains/<domain>/sssi_config/config.php
 * 2. Set permissions to 0640 (never world-readable, never inside public_html).
 * 3. Create outside-webroot directories with 0750 permissions:
 *    - cPanel:    /home/<cpanel_user>/{sssi_uploads,sssi_logs,sssi_logs/ratelimit,sssi_backups_tmp}/
 *    - Hostinger: /home/<hostinger_user>/domains/<domain>/{sssi_uploads,sssi_logs,sssi_logs/ratelimit,sssi_backups_tmp}/
 * 4. Replace every PLACEHOLDER_CONFIG_* value with verified live credentials.
 */

return [
    // Canonical public website URL used by Mission Control links & shortlist URLs.
    // On staging, set to 'https://dev.seasunshineshipping.com.ph'.
    'PUBLIC_SITE_URL' => 'https://seasunshineshipping.com.ph',

    // Canonical allowed browser origins for Origin / Referer verification.
    // For staging deployments, add your staging origin (e.g., 'https://dev.seasunshineshipping.com.ph').
    // Note: _bootstrap.php also permits https://<HTTP_HOST> automatically.
    'ALLOWED_ORIGINS' => [
        'https://seasunshineshipping.com.ph',
        'https://www.seasunshineshipping.com.ph',
        'https://mc.seasunshineshipping.com.ph',
    ],

    // Outside-webroot isolated storage paths
    'UPLOAD_DIR' => '/home/PLACEHOLDER_CONFIG_CPANEL_USER/sssi_uploads',
    'LOG_DIR' => '/home/PLACEHOLDER_CONFIG_CPANEL_USER/sssi_logs',
    'RATE_LIMIT_DIR' => '/home/PLACEHOLDER_CONFIG_CPANEL_USER/sssi_logs/ratelimit',
    'CREW_MATRIX_DATA_FILE' => '/home/PLACEHOLDER_CONFIG_CPANEL_USER/sssi_config/live-crew-matrix.json',

    // Verified official SSSI recipient mailboxes (playbook.md Section 3)
    'MANNING_EMAIL' => 'manning@seasunshineshipping.com.ph',
    'APPLY_EMAIL' => 'apply@seasunshineshipping.com.ph',
    'DPO_EMAIL' => 'dpo@seasunshineshipping.com.ph',

    // Authenticated cPanel / Transactional SMTP settings
    'SMTP_HOST' => 'PLACEHOLDER_CONFIG_SMTP_HOST',
    'SMTP_PORT' => 465,
    'SMTP_ENCRYPTION' => 'ssl', // 'ssl' (465) or 'tls' (587)
    'SMTP_USER' => 'PLACEHOLDER_CONFIG_SMTP_USER',
    'SMTP_PASS' => 'PLACEHOLDER_CONFIG_SMTP_PASS',
    'MAIL_FROM' => 'noreply@seasunshineshipping.com.ph',
    'MAIL_FROM_NAME' => 'Sea Sunshine Shipping, Inc.',

    // CRM & Nightly Standby Matrix Sync endpoints
    'CRM_WEBHOOK_B2B' => 'PLACEHOLDER_CONFIG_CRM_WEBHOOK_B2B',
    'CRM_WEBHOOK_B2C' => 'PLACEHOLDER_CONFIG_CRM_WEBHOOK_B2C',
    'CRM_WEBHOOK_NEWSLETTER' => 'PLACEHOLDER_CONFIG_CRM_WEBHOOK_NEWSLETTER',
    'CRM_WEBHOOK_PRIVACY' => 'PLACEHOLDER_CONFIG_CRM_WEBHOOK_PRIVACY',
    'CRM_SYNC_API_URL' => 'PLACEHOLDER_CONFIG_CRM_SYNC_API_URL',
    'CRM_API_KEY' => 'PLACEHOLDER_CONFIG_CRM_API_KEY',

    // Isolated Dark Social handoff channels
    'B2B_WHATSAPP_NUMBER' => '639608407698',
    'B2C_WHATSAPP_NUMBER' => '639063581761',
    'WECHAT_OPS_ID' => 'SSSI_Manila_Ops',

    // Security tuning
    'RATE_LIMIT_MAX_REQUESTS' => 10,
    'RATE_LIMIT_WINDOW_SECONDS' => 600,
    'MAX_UPLOAD_BYTES' => 5 * 1024 * 1024, // 5MB

    // Phase 2 Mission Control — MySQL 8 / MariaDB PDO Credentials
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => 3306,
    'DB_NAME' => 'PLACEHOLDER_CONFIG_DB_NAME',
    'DB_USER' => 'PLACEHOLDER_CONFIG_DB_USER',
    'DB_PASS' => 'PLACEHOLDER_CONFIG_DB_PASS',
    'DB_CHARSET' => 'utf8mb4',

    // Phase 2 Mission Control — Session, Idle Timeout & Brute-Force Lockout
    'SESSION_SECRET' => 'PLACEHOLDER_CONFIG_SESSION_SECRET',
    'MC_IDLE_TIMEOUT_SECONDS' => 1800, // 30 minutes
    'MC_MAX_LOGIN_ATTEMPTS' => 5,
    'MC_LOCKOUT_SECONDS' => 900, // 15 minutes
    'TOTP_ISSUER' => 'Sea Sunshine Shipping Mission Control',

    // Post-Quantum Symmetric Keyring (HKDF-SHA512 + AES-256-GCM + HMAC-SHA512)
    // Generate each key via: openssl rand -hex 32
    'ACTIVE_KEY_VERSION' => 'v1',
    'DATA_KEYS' => [
        'v1' => 'PLACEHOLDER_CONFIG_DATA_KEY_V1',
    ],
    'BLIND_INDEX_KEY' => 'PLACEHOLDER_CONFIG_BLIND_INDEX_KEY',
    'AUDIT_CHAIN_KEY' => 'PLACEHOLDER_CONFIG_AUDIT_CHAIN_KEY',

    // Phase 2 Mission Control — AES-256-CBC Encrypted Off-Site Backup (S3 / Backblaze B2)
    'BACKUP_ENCRYPTION_KEY' => 'PLACEHOLDER_CONFIG_BACKUP_ENCRYPTION_KEY',
    'BACKUP_S3_ENDPOINT' => 'PLACEHOLDER_CONFIG_BACKUP_S3_ENDPOINT',
    'BACKUP_S3_REGION' => 'PLACEHOLDER_CONFIG_BACKUP_S3_REGION',
    'BACKUP_S3_BUCKET' => 'PLACEHOLDER_CONFIG_BACKUP_S3_BUCKET',
    'BACKUP_S3_ACCESS_KEY' => 'PLACEHOLDER_CONFIG_BACKUP_S3_ACCESS_KEY',
    'BACKUP_S3_SECRET_KEY' => 'PLACEHOLDER_CONFIG_BACKUP_S3_SECRET_KEY',
    'BACKUP_TMP_DIR' => '/home/PLACEHOLDER_CONFIG_CPANEL_USER/sssi_backups_tmp',
];
