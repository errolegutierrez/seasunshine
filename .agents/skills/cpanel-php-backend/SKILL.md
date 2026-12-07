---
name: cpanel-php-backend
description: >-
  Implements and hardens native PHP 8.1+ API endpoints, outside-webroot file
  storage, CSRF protection, IP rate limiting, RA 10173 privacy handling, nightly
  CRM Crew Matrix sync, and Apache/LiteSpeed .htaccess security rules inside
  cpanel-backend/. Use this skill when creating or modifying PHP endpoints,
  upload handlers, cron scripts, or server security headers.
---

# cPanel PHP 8.1+ Hardened Backend Engineer

## Goal
Deliver a zero-dependency, audit-grade native PHP 8.1+ backend inside `cpanel-backend/` tailored for standard cPanel (Apache/LiteSpeed) hosting, enforcing strict typing, outside-webroot isolation, `finfo_file()` CV upload security, RA 10173 / GDPR consent gating, and hardened `.htaccess` headers.

## Prerequisites & Guardrails
- Obey `playbook.md` Section 4 and `.agents/rules/02-cpanel-security-and-privacy.md`.
- Every PHP file MUST start with `<?php declare(strict_types=1);`.
- Never place live SMTP passwords, API keys, or webhook URLs inside `cpanel-backend/` or `public_html/`. Commit only `cpanel-backend/config.sample.php` using `PLACEHOLDER_CONFIG_*` constants and document real keys in `MISSING_ASSETS.md`.

## Step-by-Step SOP

### 1. Outside-Webroot Configuration Template (`cpanel-backend/config.sample.php`)
- Provide strongly typed return array / constants for deployment at `/home/<cpanel_user>/sssi_config/config.php` (`0640`):
  - `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_ENCRYPTION`, `MAIL_FROM`
  - `MANNING_EMAIL` (`manning@seasunshineshipping.com.ph`), `APPLY_EMAIL` (`apply@seasunshineshipping.com.ph`), `DPO_EMAIL` (`dpo@seasunshineshipping.com.ph`)
  - `CRM_WEBHOOK_B2B`, `CRM_WEBHOOK_B2C`, `CRM_WEBHOOK_NEWSLETTER`, `CRM_WEBHOOK_PRIVACY`
  - `CRM_SYNC_API_URL`, `CRM_API_KEY`
  - `UPLOAD_DIR` (`/home/<cpanel_user>/sssi_uploads`), `LOG_DIR` (`/home/<cpanel_user>/sssi_logs`), `RATE_LIMIT_DIR` (`/home/<cpanel_user>/sssi_logs/ratelimit`)
  - `ALLOWED_ORIGINS` (`['https://seasunshineshipping.com.ph', 'https://www.seasunshineshipping.com.ph']`)

### 2. Shared Security Bootstrap (`cpanel-backend/api/_bootstrap.php`)
- Suppress public errors (`ini_set('display_errors', '0')`) and register private JSON error logging into `LOG_DIR`.
- Enforce strict JSON response headers (`Content-Type: application/json; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`).
- Configure secure session cookies (`SameSite=Strict`, `Secure`, `HttpOnly`, `use_strict_mode=1`).
- Implement helpers:
  - `sssi_assert_origin(array $allowedOrigins): void` — verifies `Origin` / `Referer` header.
  - `sssi_verify_csrf(?string $token): void` — `hash_equals()` check against `$_SESSION['csrf_token']`; returns HTTP `403` on failure.
  - `sssi_check_honeypot(?string $value): bool` — returns true if hidden `website_url` is non-empty (caller returns benign `200` without forwarding/emailing).
  - `sssi_enforce_rate_limit(string $bucket, int $max = 10, int $windowSec = 600): void` — atomic file lock per IP hash in outside-webroot `RATE_LIMIT_DIR`; returns HTTP `429` when exceeded.
  - `sssi_require_dpa_consent(mixed $value): void` — rejects with HTTP `422` unless `(string)$value === 'true'`.
  - `sssi_sanitize_header(string $str): string` — strips `\r` and `\n` to prevent email header injection.
  - `sssi_post_webhook(string $url, array $payload, string $apiKey = ''): bool` — cURL POST with 8s timeout, TLS verification enabled, and private error logging on non-2xx.

### 3. Implement Required API Endpoints (`cpanel-backend/api/`)
1. **`csrf.php` (GET):** Starts hardened session, generates `bin2hex(random_bytes(32))` token if absent, returns `{"csrf_token":"..."}`.
2. **`crew-matrix.php` (GET):** Reads `live-crew-matrix.json` (with safe fallback), filters every row through strict non-PII allowlist `['id','rank','dept','senior','vessel','exp','certs','score','avail']`, strips any PII keys, sends `Cache-Control: public, max-age=300`.
3. **`rfq.php` (POST JSON/Form):** Enforces Origin, CSRF, rate limit, honeypot, and `dpa_consent === 'true'`. Validates B2B inquiry fields, forwards to `CRM_WEBHOOK_B2B`, emails `manning@seasunshineshipping.com.ph`, returns JSON with WhatsApp/WeChat handoff metadata.
4. **`apply.php` (POST `multipart/form-data`):** Enforces Origin, CSRF, rate limit, honeypot, and `dpa_consent === 'true'`. Validates seafarer fields (rejecting any prohibited tanker values). For optional CV upload:
   - Check `$_FILES['cv']['error'] === UPLOAD_ERR_OK` and `size <= 5 * 1024 * 1024`.
   - Inspect real MIME via `finfo_open(FILEINFO_MIME_TYPE)` + `finfo_file()` — allow ONLY `application/pdf`, `image/jpeg`, `image/png`.
   - Map MIME strictly to safe extension (`pdf`, `jpg`, `png`) and rename to `bin2hex(random_bytes(16)) . '.' . $ext`.
   - Move exclusively to outside-webroot `UPLOAD_DIR` (`0640` file permissions).
   - Generate reference ID `SSSI-2026-XXXX`, forward metadata + server reference to `CRM_WEBHOOK_B2C`, notify `apply@seasunshineshipping.com.ph`, return reference ID + pre-filled Recruitment WhatsApp URL.
5. **`newsletter.php` (POST):** Enforces Origin, CSRF, rate limit, honeypot, valid email, audience tag, and `dpa_consent === 'true'`. Logs privately outside webroot and forwards to `CRM_WEBHOOK_NEWSLETTER`.
6. **`privacy-request.php` (POST):** Dedicated RA 10173 / GDPR DPO intake endpoint for data access, rectification, or erasure requests. Enforces Origin, CSRF, rate limit, honeypot, and explicit identity/consent verification; dispatches ticket to `dpo@seasunshineshipping.com.ph` and optional `CRM_WEBHOOK_PRIVACY`, returning a DPO tracking reference.

### 4. CLI-Only Nightly Crew Matrix Cron (`cpanel-backend/scripts/sync_crew_matrix.php`)
- Abort immediately (`http_response_code(403); exit(1);`) if `PHP_SAPI !== 'cli'`.
- Fetch standby roster from `CRM_SYNC_API_URL` using `CRM_API_KEY`, reject any tanker entries, apply the strict 9-field non-PII allowlist, and write `live-crew-matrix.json` atomically (`file_put_contents` temp file + `rename`).

### 5. Apache / LiteSpeed Security Fortress (`cpanel-backend/.htaccess`)
- Force HTTPS (301) and canonical trailing slashes.
- Enable `mod_deflate` / Brotli and `mod_expires` 1-year caching for immutable static assets.
- Set `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, and tight `Content-Security-Policy` (excluding LinkedIn).
- Deny HTTP access (`Require all denied`) to dotfiles, `config*.php`, `*.log`, `scripts/`, and private JSON files.

## Verification Checklist
- [ ] Every `.php` file starts with `<?php declare(strict_types=1);` and passes `php -l`.
- [ ] `apply.php` verifies MIME via `finfo_file()`, caps uploads at `<= 5MB`, randomizes filenames, and writes outside `public_html`.
- [ ] Every POST endpoint enforces CSRF, Origin check, honeypot, rate limiting (`429`), and `dpa_consent === 'true'` (`422`).
- [ ] `crew-matrix.php` and `sync_crew_matrix.php` enforce the 9-key non-PII allowlist.
- [ ] `sync_crew_matrix.php` refuses non-CLI execution.
- [ ] `.htaccess` blocks dotfiles, `config*.php`, `*.log`, and `scripts/` and sets all required security headers.
