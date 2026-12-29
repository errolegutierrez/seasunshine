# AGENTS.md — Sea Sunshine Shipping, Inc. (`seasunshineshipping.com.ph`)

## Mission & Dual-Engine Objective
You are building and maintaining the production web platform for **Sea Sunshine Shipping, Inc. (SSSI)** (`https://seasunshineshipping.com.ph`).
The platform operates as a **Dual-Engine Maritime Visibility & Conversion System**:
1. **B2B Ship Principals Engine (Greece, Singapore, UK, Europe, China):** Maximize international principal trust, audit-readiness, and inbound RFQs / WhatsApp / WeChat fleet inquiries across Dry Cargo & Car Carriers (Wave 1), Offshore Drilling & Oil Rigs (Wave 2), and Cruise Ships & Private Yachts (Wave 3), anchored by ISO 9001 due diligence and the 2026 DMW 150-day provisional accreditation fast-track.
2. **B2C Filipino Seafarers Engine:** Maximize organic visibility and zero-friction mobile standby-pool applications (2-minute wizard -> direct CRM handoff, zero downloadable PDFs, RA 12021 Sec. 31 zero placement fee).

**Business North Star:** Support SSSI's scale from \$500,000 to \$3,000,000 in annual net manning fees by December 2027 through maximum organic search authority, Core Web Vitals excellence, and verified regulatory trust.

## Sole Sources of Truth
Before making any design, copy, compliance, or architectural decision, treat ONLY these two files (plus user-supplied JSON inside `src/data/`) as authoritative ground truth:
1. `playbook.md` — Master architecture, Verified Fact Registry, privacy/security specification, Wave 1–3 copywriting deck, and execution prompts.
2. `reference/prototype.html` — Locked Editorial Off-White + Restrained Crimson visual design system, exact inline SVG marks, and interactive component behaviors.

## cPanel-Native Architecture Lock
- **Frontend:** Astro (`output: 'static'`) + Tailwind CSS + lightweight Vanilla JS compiling exclusively to pure static HTML/CSS/JS inside `dist/`.
- **Backend:** Native PHP 8.1+ (`declare(strict_types=1);`) endpoints inside `cpanel-backend/api/` paired with Apache/LiteSpeed `.htaccess` and CLI-only nightly Cron (`cpanel-backend/scripts/sync_crew_matrix.php`).
- **Storage Isolation:** Secrets (`/home/<cpanel_user>/sssi_config/config.php`), uploaded CVs (`/home/<cpanel_user>/sssi_uploads/`), and private logs (`/home/<cpanel_user>/sssi_logs/`) MUST reside strictly outside `public_html/`.
- **Prohibited Stack:** ZERO Node.js SSR adapters, ZERO heavy SPA frameworks (no Next.js, Nuxt, Express), ZERO database-heavy CMS platforms (no WordPress/Drupal/Strapi), ZERO paid third-party form SaaS dependencies, ZERO login/user portals, and ZERO payment gateways.

## Hard 12-Route Scope Freeze
Build ONLY these exact 12 public routes (trailing-slash directory format):
1. `/` — Split-Funnel Homepage (Principal vs. Seafarer Router)
2. `/principals/` — B2B Risk-Mitigation Hub & 150-Day DMW Fast-Track
3. `/principals/crew-matrix/` — Live Anonymized Standby Crew Matrix
4. `/fleet/dry-cargo/` — Wave 1 SEO/Ads Landing (Bulk, Capesize, Wood Chip, Container, Car Carrier, General Cargo)
5. `/fleet/offshore/` — Wave 2 SEO/Ads Landing (Offshore Drilling & Oil Rigs — OPITO/BOSIET)
6. `/fleet/cruise-yacht/` — Wave 3 SEO/Ads Landing (Cruise Ships & Private Yachts — US C1/D & Schengen)
7. `/vetting-and-iso/` — ISO 9001 (`53Q19771` / UKAS `5965`) Audit Workflow & In-House Video Hub
8. `/seafarers/` — B2C Career Portal, Cadetship & Family Welfare
9. `/seafarers/apply/` — 2-Minute Mobile-First Application Wizard -> CRM
10. `/insights/` — MARINA & DMW Compliance Hub + Owned Newsletter
11. `/about/` — 21+ Year Manila Heritage, Pioneer Staff, Core Values & Manila HQ
12. `/legal/` — 2026 DMW Rules, RA 12021 Sec. 31, RA 10173 Privacy & DPO Portal, ISO Quality Policy

## Active Governance: Always-On Rules & Specialist Skills
All work in this workspace is strictly governed by four always-on rules in `.agents/rules/`:
- `.agents/rules/01-brand-and-ui-lock.md`
- `.agents/rules/02-cpanel-security-and-privacy.md`
- `.agents/rules/03-maritime-compliance.md`
- `.agents/rules/04-anti-hallucination-scope-lock.md`

Use the five specialist skills in `.agents/skills/` for domain execution:
- `maritime-ui-builder` — Brand UI, SVG extraction, Core Web Vitals, facades, and mobile CTAs.
- `cpanel-php-backend` — Hardened PHP 8.1+ APIs, CSRF, rate limiting, `finfo_file()` uploads, privacy requests, and `.htaccess`.
- `dmw-compliance-auditor` — Automated tanker purge, statutory registry verification, RA 12021/RA 10173/GDPR/2026 DMW compliance checks.
- `seo-analytics-wireup` — Schema.org JSON-LD, OpenGraph/Twitter metadata, sitemap, `robots.txt`, and consent-gated analytics (NO LinkedIn).
- `cpanel-release-packager` — Astro static build, backend merge, `php -l` linting, 12-route verification, `.cpanel.yml`, and `cpanel-release.zip`.

## Anti-Hallucination & Missing Asset Protocol
Never invent client names, testimonials, metrics, license numbers, officer names, staff names, or external IDs. When an external asset or credential is missing, insert `<!-- TODO: [EXACT ITEM] -->` or a `PLACEHOLDER_CONFIG_*` key in `.env.example` / `config.sample.php`, log it in `MISSING_ASSETS.md`, and flag it to the user before proceeding.

## Phase 2 Extension: Mission Control & Standby Pool Engine
The 12-route public website is managed and fed by the cPanel-native Mission Control backend.
- **Master Sprint Playbook:** `sssi_mission_control_playbook.md`
- **UI Reference Prototype:** `reference/mission-control.html`
- **Specialist Agent Skill:** `.agents/skills/standby-pool-mission-control/SKILL.md`
- **Authorized Phase 2 Routes:** `/mission-control/` (authenticated staff portal, `noindex`), `/shortlist/` (72-hour tokenized zero-PII principal room, `noindex`), and `/principal-portal/` (Principal Self-Registration, RFQ & Tokenized 150-Day Provisional Onboarding Engine, `noindex`)

