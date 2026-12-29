# Missing Assets & Environment Placeholders Registry

Track every external credential, media asset, and live endpoint required before production go-live on `seasunshineshipping.com.ph`. Never fabricate placeholder IDs as live values; replace each `PLACEHOLDER_CONFIG_*` item only with verified client-supplied values.

## 1. Analytics & Consent-Gated Marketing IDs (`.env.example`)
- [ ] `PUBLIC_GTM_ID` — Google Tag Manager Container ID (e.g., `GTM-XXXXXXX`)
- [ ] `PUBLIC_GA4_ID` — Google Analytics 4 Measurement ID (e.g., `G-XXXXXXXXXX`)
- [ ] `PUBLIC_GOOGLE_ADS_ID` — Google Ads Conversion / Remarketing ID (e.g., `AW-XXXXXXXXX`)
- [ ] `PUBLIC_META_PIXEL_ID` — Meta Pixel ID (gated behind GDPR/RA 10173 consent)
- [ ] `PUBLIC_TIKTOK_PIXEL_ID` — TikTok Pixel ID (gated behind GDPR/RA 10173 consent)
- *Note: LinkedIn Insight Tag is permanently excluded by strategy and compliance rules.*

## 2. In-House Media & Operations Assets (2026 DMW Rules: SSSI In-House Only)
- [ ] `PUBLIC_YT_VETTING_WALKTHROUGH_ID` — Official SSSI YouTube video ID for "ISO 9001 Strict Vetting Walkthrough" (2:45)
- [ ] `PUBLIC_YT_MANILA_HQ_TOUR_ID` — Official SSSI YouTube video ID for "Manila HQ & Training Facility Tour" (3:10)
- [ ] `PUBLIC_YT_DMW_FAST_TRACK_ID` — Official SSSI YouTube video ID for "150-Day DMW Fast-Track Explainer" (2:15)
- [ ] `PUBLIC_WECHAT_OPS_ID` & Verified Operations WeChat QR image/SVG (confirm whether `SSSI_Manila_Ops` from `reference/prototype.html` is live production WeChat ID)
- [ ] Official OpenGraph social preview image (`public/og-default.webp` or `.jpg`, 1200x630)
- [ ] Official SSSI Social Media Profile URLs in `.env`: `PUBLIC_SOCIAL_INSTAGRAM_URL`, `PUBLIC_SOCIAL_TIKTOK_URL`, `PUBLIC_SOCIAL_FACEBOOK_URL`, `PUBLIC_SOCIAL_SUBSTACK_URL`, `PUBLIC_SOCIAL_YOUTUBE_URL`
- [ ] Optional B2B Capability Deck PDF (only if supplied by SSSI; do not fabricate)
- [ ] GlobalGROUP ISO 9001 certificate scan (file present untracked at `reference/PH187-QC Sea Sunshine Shipping Inc. - ISO 9001 Certificate (1).pdf`, excluded from `cpanel-release.zip`; pending approval to publish/link from `public/` on the homepage audit panel and `/vetting-and-iso/`)
- [ ] Verified in-house Manila HQ / vessel operations photography (WebP/AVIF) if replacing editorial cards

## 3. cPanel PHP 8.1+ Server Configuration (`/home/<cpanel_user>/sssi_config/config.php`)
- [ ] `CPANEL_USER` — Actual cPanel account username for outside-webroot paths (`/home/<cpanel_user>/sssi_config/`, `sssi_uploads/`, `sssi_logs/`)
- [ ] `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_ENCRYPTION` — Authenticated cPanel/transactional SMTP credentials
- [ ] `CRM_WEBHOOK_B2B` — Live CRM webhook endpoint for B2B Principal RFQs (`/api/rfq.php`)
- [ ] `CRM_WEBHOOK_B2C` — Live CRM webhook endpoint for Seafarer Applications (`/api/apply.php`)
- [ ] `CRM_WEBHOOK_NEWSLETTER` — Live CRM / mailing list webhook for `/api/newsletter.php`
- [ ] `CRM_WEBHOOK_PRIVACY` — Optional DPO ticket webhook for `/api/privacy-request.php`
- [ ] `CRM_SYNC_API_URL` & `CRM_API_KEY` — Live authenticated CRM endpoint for nightly Cron (`sync_crew_matrix.php`)

## 4. Mission Control Database, Auth & Off-Site Backup (`cpanel-backend/config.sample.php`)
- [ ] `DB_NAME`, `DB_USER`, `DB_PASS` (plus `DB_HOST` / `DB_PORT`) — cPanel MySQL 8 / MariaDB database credentials for PDO
- [ ] `SESSION_SECRET` — Cryptographic HMAC/session secret (`openssl rand -hex 32`)
- [ ] `DATA_KEYS['v1']`, `BLIND_INDEX_KEY`, `AUDIT_CHAIN_KEY` — 64-hex (256-bit) Post-Quantum AES-256-GCM & HMAC-SHA512 keys (`openssl rand -hex 32` each)
- [ ] `BACKUP_ENCRYPTION_KEY` — 32-byte / 64-hex AES-256-GCM key for nightly encrypted off-site backups
- [ ] `BACKUP_S3_ENDPOINT`, `BACKUP_S3_REGION`, `BACKUP_S3_BUCKET`, `BACKUP_S3_ACCESS_KEY`, `BACKUP_S3_SECRET_KEY` — Off-site S3 / Backblaze B2 object storage credentials for `encrypted_backup_cron.php`
