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

# Locked 10 Granular RBAC Permission Keys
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

# Authoritative References
- **Sprint Playbook:** `sssi_mission_control_playbook.md` (parent: `playbook.md`)
- **UI Reference:** `reference/mission-control.html` (brand/SVG reference: `reference/prototype.html`)
- **Statutory Lock:** `POEA-043-SB-060221-R-MLC` | ISO 9001 `Reg. 53Q19771` / UKAS `5965` | `MARINA MC DS-2020-02` | RA 12021 Sec. 31 & Sec. 57 | RA 10173 DPO

# Verification Checklist
- [ ] Every PHP file begins with `<?php declare(strict_types=1);` and passes `php -l`.
- [ ] All SQL queries use PDO prepared statements; all pool/KPI/matcher/matrix queries enforce `approval_status = 'approved'`.
- [ ] Every authenticated route enforces `X-Robots-Tag: noindex, nofollow`, CSRF validation on writes, RFC 6238 TOTP 2FA on login, and live `require_permission()`.
- [ ] Zero tanker terms (`tanker`, `oil tanker`, `chemical tanker`, `pumpman`, `oil/chem`, `vlcc`) anywhere in SQL `ENUM`s, forms, CSV imports, or templates.
- [ ] `/api/crew-matrix.php` and `/shortlist/index.php` expose zero PII (`full_name`, `email`, `phone_whatsapp`, `passport_no`, `sirb_no`, `cv_filename`).
- [ ] All sensitive events (login, approval, rejection, CV stream, shortlist token generation, RBAC edit, RA 10173 deletion) write to `audit_logs`.
