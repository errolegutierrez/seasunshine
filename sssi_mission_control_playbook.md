# `mission-control-playbook.md`: Sea Sunshine Shipping Mission Control & Standby Pool Engine

**Parent Playbook:** `playbook.md` (Phase 1 — 12-Route Public Website)  
**UI References:** `reference/prototype.html` (Public Site) & `reference/mission-control.html` (Mission Control)  
**Target Environment:** Standard cPanel (Apache/LiteSpeed + PHP 8.1+ + MySQL 8/MariaDB via PDO)  
**Sprint Window:** 36-Hour Weekend Build (Dec 5–6, 2026) → Monday Cutover (Dec 7, 2026)

---

## Pick Up Seamlessly From `playbook.md`

This playbook extends the Phase 1 static Astro website built from `playbook.md` without breaking any existing public routes, design tokens, or compliance rules. Before running **Prompt MC-1**, Antigravity must execute **Prompt MC-0** (via the Initiation Super Prompt below) to apply three exact handoff links:

1. **Append to `playbook.md` & `AGENTS.md`:**
   ```markdown
   ## Phase 2 Extension: Mission Control & Standby Pool Engine
   The 12-route public website is managed and fed by the cPanel-native Mission Control backend.
   - **Master Sprint Playbook:** `mission-control-playbook.md`
   - **UI Reference Prototype:** `reference/mission-control.html`
   - **Specialist Agent Skill:** `.agents/skills/standby-pool-mission-control/SKILL.md`
   - **Authorized Phase 2 Routes:** `/mission-control/` (authenticated staff portal, `noindex`) and `/shortlist/` (72-hour tokenized zero-PII principal room, `noindex`)
   ```
2. **Amend `.agents/rules/04-anti-hallucination-scope-lock.md`:**
   Keep the 12 public routes strictly frozen. Replace the "no logins, no CMS, no databases" clause with authorization for `/mission-control/`, `/shortlist/`, and cPanel MySQL 8/MariaDB (PDO) strictly as specified in `mission-control-playbook.md`.
3. **Update `public/robots.txt`:**
   Add `Disallow: /mission-control/` and `Disallow: /shortlist/`.

---

## Lock the cPanel-Native Architecture & File Map

Mission Control runs on the same cPanel server as the static Astro website—PHP 8.1+ (`declare(strict_types=1);`), MySQL 8/MariaDB (PDO prepared statements), Tailwind CSS, Alpine.js, and locally bundled Quill.js. Zero Node.js server runtimes, zero WordPress, zero paid SaaS dependencies.

```text
sssi-website/
├── playbook.md                                # Phase 1 Public Site Playbook (Parent)
├── mission-control-playbook.md                # Phase 2A + 2B Master Sprint Playbook (This File)
├── reference/
│   ├── prototype.html                         # Locked Public Website UI Reference
│   └── mission-control.html                   # Locked Mission Control UI Reference
├── .agents/
│   ├── rules/04-anti-hallucination-scope-lock.md
│   └── skills/standby-pool-mission-control/SKILL.md
└── cpanel-backend/
    ├── config.sample.php                      # DB, SMTP, TOTP, B2/S3 backup & upload paths
    ├── database/
    │   ├── schema.sql                         # Full MySQL 8 / MariaDB schema + indexes
    │   └── seed_admin.php                     # CLI-only Head of Ops + default RBAC seeder
    ├── api/                                   # Public endpoints (MySQL-backed, zero PII leakage)
    │   ├── apply.php                          # Writes self-registrations to Ops Quarantine (`pending_ops`)
    │   ├── crew-matrix.php                    # Serves approved, standby, >30d valid crew (zero PII)
    │   ├── rfq.php                            # Writes B2B inquiries to Mission Control + email/webhook
    │   ├── insights.php                       # Serves published MARINA & DMW CMS briefs
    │   ├── site-blocks.php                    # Serves Crewing Desk status, wave priority & video IDs
    │   └── privacy-request.php                # Writes RA 10173 DPO requests to Compliance Queue
    ├── shortlist/                             # Public zero-login Tokenized Principal Shortlist Room
    │   └── index.php                          # Validates 72h token; renders zero-PII officer cards + actions
    ├── scripts/                               # CLI-only cPanel Cron Jobs (blocked from web)
    │   ├── expiry_alerts_cron.php             # Daily 90/60/30-day expiry outreach + Ops digest
    │   └── encrypted_backup_cron.php          # Nightly MySQL + sssi_uploads AES-256 off-site push
    └── mission-control/                       # Protected admin portal (noindex, Argon2id + 2FA)
        ├── .htaccess                          # Blocks indexing, enforces HTTPS, denies direct includes
        ├── _auth.php                          # Session, CSRF, TOTP 2FA, live `require_permission()`
        ├── _layout.php                        # Shared Off-White/Crimson shell + RBAC-filtered sidebar
        ├── login.php                          # Argon2id + TOTP 2FA + 5-attempt brute-force lockout
        ├── logout.php                         # Session destruction + audit log
        ├── index.php                          # Executive Overview (KPIs, Alerts, Open RFQs)
        ├── intake-queue.php                   # Manual SSSI Ops Approval Quarantine Gate
        ├── pool.php                           # Seafarer Standby Pool (Table + 5-Stage Kanban + Drawer)
        ├── rfqs.php                           # B2B RFQ Matcher, Shortlist Room Generator & 150-Day DMW Tracker
        ├── cms.php                            # Light CMS + 7-Button Local Quill.js WYSIWYG
        ├── site-controls.php                  # Desk Online Toggle, Wave Priorities, Video IDs & Deck PDF
        ├── compliance.php                     # RA 10173 DPO Deletion Queue & Immutable Audit Log
        ├── users-rbac.php                     # Staff Directory & Live Role-Permission Matrix Editor
        └── api/                               # Authenticated JSON & file-stream endpoints
            ├── approve-intake.php             # Approve & Release or Reject & Purge quarantined crew
            ├── seafarers.php                  # Approved-only CRUD, vetting stages, medical audit tab
            ├── import-csv.php                 # Bulk CSV importer with Passport/SIRB dedup + tanker block
            ├── download-cv.php                # Audited outside-webroot file streamer
            ├── match-rfq.php                  # Crew matching, zero-PII CSV export, 72h shortlist tokens
            ├── dmw-accreditation.php          # 150-day provisional principal accreditation tracker CRUD
            ├── publish-cms.php                # Sanitized WYSIWYG save/publish + SSSI media check
            └── rbac.php                       # Live user & role-permission CRUD (anti-self-lockout)
```

---

## Enforce Non-Negotiable Operational Invariants

* **Manual Ops Intake Quarantine Gate:** Every self-registration from `/seafarers/apply/` enters `seafarers` with `approval_status = 'pending_ops'`. Unapproved records are hard-blocked at the SQL layer (`WHERE approval_status = 'approved'`) from `pool.php`, KPIs, `match-rfq.php`, and `/api/crew-matrix.php`. Only staff holding `intake.review_approve` can **Approve & Release** or **Reject & Purge CV**.
* **Dynamic Database-Driven RBAC:** Replace static role enums with `roles` and `role_permissions` tables. Check permissions live on every request via `require_permission('key')`. Hard-block deleting `is_system = 1` roles, removing `rbac.manage` from `admin`, or self-suspending an active admin.
* **Mandatory 2FA (TOTP) & Audit Vault:** Require RFC 6238 TOTP authenticator codes on `/mission-control/` login, Argon2id password hashing, 30-minute idle timeout, and 15-minute lockout after 5 failed attempts. Log every login, approval, rejection, CV stream, shortlist generation, RBAC edit, and RA 10173 deletion to `audit_logs`.
* **100% Tanker Purge:** Restrict vessel classes strictly to Wave 1 (`Bulk Carrier`, `Capesize`, `Wood Chip`, `Container`, `General Cargo`, `Car Carrier`), Wave 2 (`Offshore Rig`), and Wave 3 (`Cruise Ship`, `Private Yacht`). Reject `tanker`, `oil tanker`, `chemical tanker`, `pumpman`, `oil/chem`, and `vlcc` across SQL `ENUM`s, PHP forms, and the Bulk CSV Importer.
* **Statutory Grounding:** Maintain locked SSSI credentials (`POEA-043-SB-060221-R-MLC`, ISO 9001 `Reg. 53Q19771` / UKAS `5965`, MARINA `MC DS-2020-02`), RA 12021 Sec. 31 zero-fee rules, RA 12021 Sec. 57 third-doctor medical trails, RA 10173 DPO controls, and 2026 DMW in-house media validation.
* **Visual Continuity:** Match `reference/mission-control.html` and `reference/prototype.html`—Editorial Off-White (`#FAF9F6`), Soft Stone (`#F2F0EC`), Pure White (`#FFFFFF`), Hairline Borders (`#E5E2DC`), Charcoal Ink (`#0F1C26`), Deep Crimson Accent (`#A80000`), and `Plus Jakarta Sans` / `Inter` / `JetBrains Mono`.

### Lock the 10 Granular RBAC Permission Keys

| Permission Key | Capability Controlled | Default: Admin | Default: Crewing | Default: Editor |
| :--- | :--- | :---: | :---: | :---: |
| `intake.review_approve` | Review, approve, or reject/purge quarantined self-registrations | Locked On | Off | Off |
| `pool.view` | View approved seafarers (Table, Kanban, Dossier) | Locked On | On | Off |
| `pool.edit_vetting` | Update vetting stages, expiry dates, medical audit & add crew | Locked On | On | Off |
| `pool.download_cv` | Stream CVs from outside `public_html` | Locked On | On | Off |
| `pool.bulk_import` | Run deduplicated Bulk CSV Importer | Locked On | Off | Off |
| `rfq.view_match` | Manage RFQs, Tokenized Shortlist Rooms & 150-Day DMW Tracker | Locked On | On | Off |
| `cms.publish` | Write and publish MARINA/DMW briefs via Quill.js | Locked On | Off | On |
| `site.controls` | Toggle Crewing Desk online status, waves, video IDs & Deck PDF | Locked On | Off | On |
| `compliance.manage` | Process RA 10173 DPO deletions & export `audit_logs` | Locked On | Off | Off |
| `rbac.manage` | Manage staff accounts, roles & live permission matrix | Locked On | Off | Off |

---

## Install the Hyper-Specialized Agent Skill

Create `.agents/skills/standby-pool-mission-control/SKILL.md`:

```markdown
---
name: standby-pool-mission-control
description: Architects and builds the cPanel-native PHP 8.1+ and MySQL Mission Control platform for Sea Sunshine Shipping, integrating the Ops Intake Quarantine Gate, Seafarer Standby Pool Power Tool, Dynamic RBAC, 2FA, Bulk CSV Importer, Tokenized Principal Shortlist Rooms, 150-Day DMW Tracker, RA 12021 Medical Audit Tab, Light Quill.js CMS, and Automated Cron Jobs.
---

# Goal
Build a cPanel-native operational command center at `/mission-control/` matching `reference/mission-control.html` that manages SSSI's 300–500 pre-vetted seafarer standby pool, quarantines self-registrations until manual Ops sign-off, matches crews to global principals within a 1-hour SLA, and manages website content via a 7-button WYSIWYG CMS.

# Mandatory Invariants
1. **cPanel Native Only:** PHP 8.1+ (`declare(strict_types=1);`), PDO prepared statements, MySQL 8/MariaDB, Tailwind CSS, Alpine.js, local Quill.js. Zero Node.js server runtimes.
2. **Quarantine Enforcement:** Every Standby Pool, KPI, RFQ Match, and Public Matrix query MUST enforce `approval_status = 'approved'`. Unapproved records live exclusively in `intake-queue.php`.
3. **Live Dynamic RBAC + 2FA:** Enforce TOTP 2FA on login and live DB permission verification (`require_permission()`) on every page and API endpoint. Block admin self-lockout.
4. **Zero PII Leakage:** `/api/crew-matrix.php` and `/shortlist/?token=...` strictly allowlist anonymized fields only. Never serve CVs from `public_html`.
5. **100% Tanker Purge:** Hard-block tanker classes and pumpman roles across SQL `ENUM`s, PHP forms, and CSV imports.
6. **RA 10173 & 2026 DMW Compliance:** Log all sensitive reads/writes to `audit_logs`, sanitize all Quill HTML via DOMDocument allowlist, and validate CMS video embeds against official SSSI channels.
```

---

## Execute the 36-Hour Weekend Build Prompts (MC-1 to MC-5)

Run one prompt per block. Do not proceed until each verification gate clears.

### Prompt MC-1: Build MySQL Schema, Dynamic RBAC, Argon2id + 2FA Auth & Audit Engine (Sat 4:00 PM – 7:00 PM)
```markdown
Activate `standby-pool-mission-control` and `cpanel-php-backend`. Build the database and security core inside `cpanel-backend/`:

1. Update `cpanel-backend/config.sample.php` with MySQL PDO credentials, `SESSION_SECRET`, `BACKUP_ENCRYPTION_KEY`, off-site S3/Backblaze B2 endpoint config, and outside-webroot `UPLOAD_DIR`.
2. Create `cpanel-backend/database/schema.sql` with InnoDB utf8mb4 tables and indexes:
   - `roles` (id, slug UNIQUE, label, is_system, created_at)
   - `role_permissions` (role_id, permission_key, PRIMARY KEY)
   - `users` (id, name, email UNIQUE, password_hash, role_id FK, totp_secret, totp_enabled, is_active, last_login, created_at)
   - `seafarers` (id, ref_id UNIQUE, anon_code UNIQUE, approval_status ENUM('pending_ops','approved','rejected') DEFAULT 'pending_ops', approved_by, approved_at, rejection_note, full_name, passport_no UNIQUE, sirb_no UNIQUE, rank_title, department, vessel_class ENUM('Bulk Carrier','Capesize','Wood Chip','Container','General Cargo','Car Carrier','Offshore Rig','Cruise Ship','Private Yacht'), availability_window, vetting_stage ENUM('intake','doc_audit','interview','medical','standby','deployed','archived') DEFAULT 'intake', vetting_score, phone_whatsapp, email, cv_filename, passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry, visa_schengen_expiry, medical_expiry, opito_bosiet_expiry, peme_clinic, peme_status ENUM('pending','fit','unfit','third_doctor') DEFAULT 'pending', peme_date, third_doctor_log TEXT, dpa_consent_at, notes, updated_at, created_at)
   - `rfq_inquiries` (id, principal_name, company_name, fleet_size, country_region, preferred_channel, vessel_class, requested_ranks, notes, status ENUM('new','shortlisted','contacted','closed'), assigned_to, created_at)
   - `shortlist_rooms` (id, token CHAR(64) UNIQUE, rfq_id FK, seafarer_ids_json, principal_feedback_json, expires_at, created_by, created_at)
   - `dmw_accreditations` (id, principal_name, country, vessel_count, provisional_start_date, deadline_150_day, stage ENUM('filing','provisional_active','audit_review','full_accredited'), notes, updated_at)
   - `cms_posts`, `site_settings`, `privacy_requests`, `audit_logs`, `login_attempts`.
3. Create `cpanel-backend/database/seed_admin.php` (CLI-only) seeding the 3 default roles (`admin`, `crewing`, `editor`), their 10 permission keys, and the initial Head of Operations account (`PASSWORD_ARGON2ID` + initial TOTP QR provisioning URI).
4. Create `cpanel-backend/mission-control/_auth.php`, `login.php`, `logout.php`, and `.htaccess`:
   - Enforce `X-Robots-Tag: noindex, nofollow`, HTTPS, CSRF tokens, 30-min idle timeout, 5-attempt brute-force lockout, pure-PHP RFC 6238 TOTP 2FA verification, and live DB `require_permission(string $key)` + `has_permission(string $key)`.

Run `php -l` on all PHP files, confirm unauthenticated requests return `302`/`401`, and wait for my approval before Prompt MC-2.
```

### Prompt MC-2: Build Ops Quarantine Gate, Standby Pool, Bulk CSV Importer & B2B RFQ Matcher (Sat 7:30 PM – 11:00 PM)
```markdown
Activate `standby-pool-mission-control` and `maritime-ui-builder`. Inspect `reference/mission-control.html` for exact UI layout, tokens, and SVG logos, then build the core crewing modules inside `cpanel-backend/mission-control/`:

1. Build `_layout.php` matching `reference/mission-control.html` (World Maritime Clocks, RBAC-filtered sidebar, `⌘K` Command Palette) and `index.php` (Executive Dashboard KPIs strictly counting `approval_status = 'approved'`, plus a separate Pending Ops Approval alert badge visible only to `intake.review_approve`).
2. Build `intake-queue.php` and `api/approve-intake.php` (`require_permission('intake.review_approve')`):
   - Lists all `approval_status = 'pending_ops'` self-registrations from `/api/apply.php` with Reference ID, Rank, Vessel Class, RA 10173 consent timestamp, and audited CV preview.
   - **Approve & Release:** sets `approval_status = 'approved'`, stamps `approved_by`/`approved_at`, logs to `audit_logs`, releases candidate to Stage 1 (`intake`) of the Power Tool.
   - **Reject & Purge:** requires rejection reason, sets `approval_status = 'rejected'`, permanently deletes CV from `sssi_uploads/`, logs to `audit_logs`.
3. Build `pool.php`, `api/seafarers.php`, `api/download-cv.php`, and `api/import-csv.php`:
   - Hard-code `WHERE approval_status = 'approved'` on all pool queries.
   - Support Table + 5-Stage ISO 9001 Kanban view, Expiry Radar filters (`<30d` Red, `31–90d` Amber, `>90d` Green), Slide-over Dossier Drawer (including the **RA 12021 Sec. 57 PEME & Third-Doctor Medical Audit Tab**), audited outside-webroot CV streaming, and one-click WhatsApp renewal links.
   - Build Bulk CSV Importer (`require_permission('pool.bulk_import')`) with column preview, Passport/SIRB deduplication, and automatic row rejection on any forbidden tanker term.
4. Build `rfqs.php` and `api/match-rfq.php` (`require_permission('rfq.view_match')`):
   - Live SLA timers (green <30m, amber 30–50m, red >50m), matching strictly against `approval_status = 'approved' AND vetting_stage = 'standby'` with valid docs >30 days, plus zero-PII CSV/Printable Dossier export.
5. Upgrade public `cpanel-backend/api/apply.php` (writes to `pending_ops`), `rfq.php` (writes to `rfq_inquiries`), and `crew-matrix.php` (serves strictly approved, standby, >30d valid anonymized JSON).

Verify `pending_ops` rows never appear in Pool/KPIs/Matrix, confirm 0 tanker terms, run `php -l`, and wait for approval before Prompt MC-3.
```

### Prompt MC-3: Build Light Quill.js CMS, Site Controls, Dynamic RBAC Editor & DPO Queue (Sun 9:00 AM – 12:30 PM)
```markdown
Activate `standby-pool-mission-control` and `maritime-ui-builder`. Build content, RBAC, and privacy modules inside `cpanel-backend/mission-control/`:

1. Bundle local Quill.js (Snow theme CSS + JS) in `mission-control/assets/quill/` (zero external CDN).
2. Build `cms.php` and `api/publish-cms.php` (`require_permission('cms.publish')`):
   - 7-button Quill WYSIWYG (Bold, Italic, H2/H3, Bullet, Numbered, Link, Clean), paste-scrubbing, server-side PHP DOMDocument HTML allowlist sanitizer, MARINA circular code field, official SSSI YouTube/TikTok domain validator (2026 DMW rule), and Draft/Publish toggle.
3. Build `site-controls.php` (`require_permission('site.controls')`):
   - Manila Crewing Desk Online/After-Hours toggle, active Wave Priority, Urgent Hiring Ranks, WhatsApp/WeChat routing IDs, YouTube Vetting Video IDs, and B2B Capability Deck PDF upload.
4. Build `users-rbac.php` and `api/rbac.php` (`require_permission('rbac.manage')`):
   - Tab 1 (Staff Directory): Create staff (Argon2id + TOTP setup), assign role, reset password/2FA, toggle Active/Suspended (immediately terminating suspended sessions).
   - Tab 2 (Role & Permission Matrix): Create custom roles and toggle the 10 permission keys live. Hard-block deleting `is_system = 1` roles, removing `rbac.manage` from `admin`, or self-suspending. Log every change to `audit_logs`.
5. Build `compliance.php` (`require_permission('compliance.manage')`):
   - RA 10173 DPO Queue with one-click PII anonymization + physical CV deletion from `sssi_uploads/`, plus searchable/CSV-exportable `audit_logs`.
6. Create public `cpanel-backend/api/insights.php` and `site-blocks.php`, and wire live hydration with static fallback into the Astro frontend (`insights/index.astro`, `CrewingDeskWidget.astro`, `vetting-and-iso.astro`).

Test revoking a permission live and confirming immediate `403`, run `npm run build` and `php -l`, and wait for approval before Prompt MC-4.
```

### Prompt MC-4: Build Phase 2B B2B Closers & Automated cPanel Cron Jobs (Sun 1:30 PM – 5:00 PM)
```markdown
Activate `standby-pool-mission-control` and `cpanel-php-backend`. Build the B2B Closers and resilience automation:

1. **Tokenized Principal Shortlist Rooms (`cpanel-backend/shortlist/index.php` + integration in `rfqs.php`):**
   - From any RFQ match in `rfqs.php`, generate a 64-char cryptographically random token valid for 72 hours (`shortlist_rooms`).
   - Public `/shortlist/?token=<token>` renders a clean SSSI-branded, zero-login page displaying ONLY anonymized officer profiles (Code, Rank, Vessel Class, Certifications, Vetting Score, PEME Fit status, Availability). Zero PII.
   - Allow the principal to click **Request Interview** or **Select for Vessel** and leave a note; sync actions immediately back to `rfqs.php` and email `manning@seasunshineshipping.com.ph`.
2. **150-Day DMW Provisional Accreditation Tracker (tab inside `rfqs.php` + `api/dmw-accreditation.php`):**
   - Track foreign principals onboarding under the July 2026 DMW 150-day provisional rule with live countdown badges (Green >45d, Amber 15–45d, Red <15d) and filing stage status.
3. **Daily Document Expiry Cron (`cpanel-backend/scripts/expiry_alerts_cron.php`):**
   - CLI-only script checking approved seafarers with documents expiring at exactly 90, 60, or 30 days; sends renewal email reminders to seafarers and a morning summary digest to Crewing Ops. Supports `--dry-run`.
4. **Nightly Encrypted Off-Site Backup Cron (`cpanel-backend/scripts/encrypted_backup_cron.php`):**
   - CLI-only script dumping MySQL (`mysqldump`), archiving `sssi_uploads/`, encrypting with AES-256-CBC via OpenSSL using `BACKUP_ENCRYPTION_KEY`, and uploading to configured S3/Backblaze B2 endpoint via cURL AWS SigV4. Supports `--dry-run`.

Verify tokenized room exposes zero PII, run `--dry-run` on both cron scripts, run `php -l`, and wait for approval before Prompt MC-5.
```

### Prompt MC-5: Audit Compliance, Harden Security & Package for Monday Cutover (Sun 6:00 PM – 8:30 PM)
```markdown
Activate `dmw-compliance-auditor`, `standby-pool-mission-control`, and `cpanel-release-packager`:

1. Run a full security and compliance audit across `src/` and `cpanel-backend/`:
   - Confirm 0 occurrences of forbidden tanker keywords (`tanker`, `pumpman`, `oil/chem`, `vlcc`).
   - Confirm `/api/crew-matrix.php` and `/shortlist/index.php` never expose `full_name`, `email`, `phone_whatsapp`, `passport_no`, `sirb_no`, or `cv_filename`.
   - Confirm `mission-control/.htaccess` blocks indexing and direct access to `_auth.php`, `_layout.php`, `database/`, `scripts/`, and `config.php`.
   - Confirm `public/robots.txt` includes `Disallow: /mission-control/` and `Disallow: /shortlist/`.
   - Confirm every write endpoint validates CSRF tokens, checks live `require_permission()`, and uses PDO prepared statements.
2. Update `scripts/build-cpanel-zip.sh` and `.cpanel.yml` to compile Astro `dist/` + bundle `cpanel-backend/` (excluding real `config.php`) into `cpanel-release.zip`.
3. Execute the full build and output the exact Monday Morning cPanel Cutover commands (MySQL import, `seed_admin.php`, 2FA enrollment, and both cPanel Cron schedules).
```

---

## Initiation Super Prompt (Paste Into Antigravity Now)

```markdown
# MISSION: INITIALIZE PHASE 2 SPRINT — SSSI MISSION CONTROL & STANDBY POOL ENGINE

You are the Lead Systems Architect for **Sea Sunshine Shipping, Inc. (`seasunshineshipping.com.ph`)**. The Phase 1 12-route public website from `playbook.md` is complete. Your mission is to pick up directly from that workspace and execute the 36-hour weekend sprint building the cPanel-native **Mission Control & Seafarer Standby Pool Power Tool** (Phase 2A Core + Survival + Phase 2B B2B Closers).

## STEP 0: INGEST GROUND TRUTH (MANDATORY BEFORE ANY ACTION)
Read all four ground-truth files in full before modifying a single file:
1. `playbook.md` (Phase 1 public site architecture & statutory lock)
2. `mission-control-playbook.md` (Phase 2A + 2B Master Sprint Playbook)
3. `reference/prototype.html` (Locked brand tokens & official inline SVGs)
4. `reference/mission-control.html` (Locked Mission Control UI layout, Kanban, Drawer, RFQ Matcher & CMS design)

Treat these files as your **sole sources of truth**. Do NOT invent company metrics, license numbers, or extra public routes.

---

## STEP 1: EXECUTE PROMPT MC-0 (WORKSPACE CROSS-REFERENCE & SKILL INSTALL)
1. **Cross-Reference `playbook.md` and `AGENTS.md`:** Append the Phase 2 Mission Control reference block pointing to `mission-control-playbook.md`, `.agents/skills/standby-pool-mission-control/SKILL.md`, `/mission-control/`, and `/shortlist/`.
2. **Amend `.agents/rules/04-anti-hallucination-scope-lock.md`:**
   - Keep the 12 public routes strictly frozen.
   - Authorize `/mission-control/` (authenticated staff portal, `noindex`) and `/shortlist/` (72-hour tokenized zero-PII principal room, `noindex`) powered by native cPanel PHP 8.1+ and MySQL 8/MariaDB (PDO) strictly per `mission-control-playbook.md`.
3. **Install Specialist Skill:** Create `.agents/skills/standby-pool-mission-control/SKILL.md` using the exact YAML frontmatter and mandatory invariants defined in `mission-control-playbook.md`.
4. **Update `public/robots.txt`:** Add `Disallow: /mission-control/` and `Disallow: /shortlist/`.

---

## STEP 2: VERIFICATION GATE (STOP AFTER MC-0)
Do NOT build `schema.sql` or PHP pages yet. Complete Step 1, then:
1. Validate YAML frontmatter across all `.agents/rules/*.md` and `.agents/skills/*/SKILL.md` files.
2. Run `npm run build` to confirm the Phase 1 Astro public site still builds cleanly with zero errors.
3. Confirm `reference/mission-control.html` is readable and ready for UI extraction.
4. Output a brief confirmation summary and **WAIT FOR MY APPROVAL** to execute **Prompt MC-1** from `mission-control-playbook.md`.
```