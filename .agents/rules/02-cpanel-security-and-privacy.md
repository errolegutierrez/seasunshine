---
trigger: always_on
---

# Rule 02: cPanel Security, PHP 8.1+ Hardening & Data Privacy (RA 10173 / GDPR)

All backend scripts in `cpanel-backend/`, frontend forms in `src/`, and server routing rules MUST adhere to cPanel Apache/LiteSpeed + PHP 8.1+ security and RA 10173 / EU-UK GDPR privacy standards.

## 1. cPanel Static + Native PHP Hosting Boundary
- Target standard cPanel shared/managed hosting (Apache/LiteSpeed + PHP 8.1+).
- **ZERO** Node.js SSR adapters (`@astrojs/node`, `@astrojs/vercel`, etc.), **ZERO** Express/Next.js/Nuxt servers, and **ZERO** paid third-party form SaaS dependencies.
- Frontend compiles to pure static assets in `dist/`; all form handling, CSRF issuance, CV uploads, and CRM sync run in native PHP 8.1+ inside `cpanel-backend/api/` and `cpanel-backend/scripts/`.

## 2. Mandatory PHP 8.1+ Security Controls
Every PHP file under `cpanel-backend/` MUST enforce:
1. **Strict Typing:** Begin every PHP file with `<?php declare(strict_types=1);`.
2. **Error Suppression & Private Logging:** Never expose stack traces, PHP notices, or raw error details in HTTP responses (`ini_set('display_errors', '0')`). Log operational errors privately outside `public_html` in `/home/<cpanel_user>/sssi_logs/` (`0750`).
3. **Outside-Webroot Secrets:** Load live SMTP keys, CRM webhook URLs, and API keys exclusively from `/home/<cpanel_user>/sssi_config/config.php` (`0640`). Commit only `cpanel-backend/config.sample.php` with `PLACEHOLDER_CONFIG_*` defaults.
4. **CSRF & Origin Enforcement (`api/_bootstrap.php`, `api/csrf.php`):**
   - Validate same-origin `Origin` / `Referer` against `ALLOWED_ORIGINS`.
   - Issue session-bound CSRF tokens via `/api/csrf.php` with `SameSite=Strict`, `Secure`, and `HttpOnly` cookie flags; verify with `hash_equals()` on every POST endpoint.
5. **Honeypot & IP Rate Limiting:**
   - Include hidden honeypot input (`website_url`); silently accept/drop bot submissions when populated without emailing or forwarding to CRM.
   - Enforce IP-based file rate limiting stored outside webroot (max **10 POST requests per 10 minutes per IP**; respond with HTTP `429 Too Many Requests`).
6. **Input Sanitization:** Sanitize all fields (`trim`, `filter_var`, `htmlspecialchars`), validate email formats, and strip `\r` / `\n` to prevent SMTP/mail header injection.

## 3. Strict CV File Upload Security (`cpanel-backend/api/apply.php`)
- Inspect uploaded bytes using PHP `finfo_file()` (never trust client `$_FILES['cv']['type']`).
- Allow ONLY `application/pdf`, `image/jpeg`, and `image/png` with matching extension allowlist (`pdf`, `jpg`, `jpeg`, `png`).
- Enforce hard max file size `<= 5MB` (`5 * 1024 * 1024` bytes).
- Discard the user-supplied filename completely; rename using `bin2hex(random_bytes(16)) . '.' . $ext`.
- Store files strictly **outside `public_html`** in `/home/<cpanel_user>/sssi_uploads/` (`0750`) with a deny-all `.htaccess` fallback so uploaded files can never be executed or requested via HTTP.

## 4. RA 10173 (Philippine DPA) & EU/UK GDPR Controls
1. **Unchecked-by-Default Explicit Consent:** Every public intake form (`/seafarers/apply/`, B2B RFQ modal, Newsletter signup, and DPO Privacy Request form) MUST include an **unchecked-by-default** consent checkbox linking to `/legal/#privacy-policy` and citing `dpo@seasunshineshipping.com.ph`.
2. **Server-Side Consent Gate:** Every PHP POST endpoint (`rfq.php`, `apply.php`, `newsletter.php`, `privacy-request.php`) MUST reject requests with HTTP `422` unless `dpa_consent === 'true'`.
3. **Google Consent Mode v2 & Consent-Gated Pixels (`CookieConsent.astro` / `ConsentBanner.astro`):**
   - Default `ad_storage`, `ad_user_data`, `ad_personalization`, and `analytics_storage` to `denied` until explicit opt-in (`Accept All` vs. `Essential Only`).
   - Block Meta Pixel, TikTok Pixel, and Google Ads remarketing scripts until visitor opt-in.
4. **DPO Access / Deletion Endpoint (`/api/privacy-request.php`):**
   - Provide a dedicated PHP endpoint and legal-page portal allowing seafarers and principals to request data access, correction, or erasure directly to `dpo@seasunshineshipping.com.ph` (with CSRF, honeypot, rate limiting, and explicit consent check).
5. **Zero Public PII in Crew Matrix (`/api/crew-matrix.php` & `sync_crew_matrix.php`):**
   - Enforce a strict field allowlist: `['id', 'rank', 'dept', 'senior', 'vessel', 'exp', 'certs', 'score', 'avail']`.
   - Programmatically strip `name`, `email`, `phone`, `passport`, `sirb`, `address`, and all unapproved keys before writing or serving `live-crew-matrix.json`.
6. **Data Retention Disclosure:** Explicitly document on `/legal/#privacy-policy` that CVs and intake logs are used strictly for active crew pooling and purged upon DPO request or after 24 months of inactivity.

## 5. Hardened Apache / LiteSpeed `.htaccess`
`cpanel-backend/.htaccess` MUST enforce:
- 301 redirect from HTTP to HTTPS and canonical host + consistent trailing slashes.
- Gzip/Brotli compression and 1-year immutable caching for static CSS/JS/fonts/images.
- Security response headers:
  - `Strict-Transport-Security: max-age=31536000; includeSubDomains; preload`
  - `X-Content-Type-Options: nosniff`
  - `X-Frame-Options: SAMEORIGIN`
  - `Referrer-Policy: strict-origin-when-cross-origin`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=()`
  - Tight `Content-Security-Policy` allowing ONLY `'self'`, Google Fonts, GTM/GA4/Google Ads, `https://www.youtube-nocookie.com`, Meta Pixel, and TikTok Pixel (NEVER LinkedIn).
- Explicit HTTP `403 Forbidden` blocks on dotfiles (`.env`, `.git`, `.htaccess`), `config*.php`, `*.log`, private JSON data, and `scripts/`.
