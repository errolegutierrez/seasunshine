# Sea Sunshine Shipping, Inc. (`seasunshineshipping.com.ph`)

## Antigravity cPanel Build Playbook: Visibility, Privacy, Security & Anti-Hallucination Guardrails

**Primary Objective:** Maximize **online visibility, organic search authority, and inbound lead conversion** for **Sea Sunshine Shipping, Inc. (SSSI)**—transforming `seasunshineshipping.com.ph` into a high-trust Dual-Engine Maritime Platform (B2B International Ship Principals + B2C Filipino Seafarers) hosted cleanly on **standard cPanel (Apache/LiteSpeed + PHP 8.1+)** to support scaling from \$500,000 to \$3,000,000 in annual net manning fees by December 2027.

---

## 1. Anti-Hallucination & Scope-Creep Guardrails (Mandatory for Antigravity)

Every agent and skill executing this playbook MUST obey these hard logical guardrails. Any violation halts the build.

### A. Single Source of Truth (Anti-Hallucination Lock)
Antigravity is **strictly forbidden** from inventing facts, statistics, client names, testimonials, certifications, or maritime credentials.
* **Allowed Fact Sources ONLY:** `playbook.md` (Section 3 Verified Fact Registry), `reference/prototype.html`, and user-supplied JSON files in `src/data/`.
* **Forbidden Inventions:**
  * NEVER fabricate ship principal names, vessel names, client logos, or fake testimonials.
  * NEVER invent crew counts, deployment numbers, or officer names outside the anonymized `src/data/crew-matrix-seed.json` schema.
  * NEVER invent DMW/POEA/MARINA/ISO registration numbers or expiry dates.
  * NEVER invent office addresses, phone numbers, or staff names.
* **Stop-and-Ask Trigger:** If a required asset (e.g., actual YouTube video IDs, live CRM webhook URL, GTM/GA4/Meta/TikTok IDs, or Capability Deck PDF) is not yet provided, insert a clearly labeled `PLACEHOLDER_CONFIG` constant in `config.sample.php` or `.env.example` and log it in `MISSING_ASSETS.md`—never guess or hardcode fake IDs.

### B. Hard Scope-Creep Boundary (What Is Strictly OUT of Scope)
To keep the site fast, maintainable on cPanel, and laser-focused on **visibility and conversion**, Antigravity MUST NOT build:
* ❌ **No Custom Login / User Portal / Seafarer Dashboard** (CRM handles applicant tracking; the website is a high-speed public visibility and intake engine).
* ❌ **No Database-Heavy CMS (WordPress/Drupal/Strapi)** or **Node.js SSR Server** (Static Astro + JSON + Native PHP 8.1+ only).
* ❌ **No Payment Gateways** (SSSI charges **zero placement fees** under RA 12021 Sec. 31; B2B billing is offline).
* ❌ **No Tanker Content** (100% purge of oil tankers, chemical tankers, VLCC, and pumpman across all routes, copy, meta tags, and JSON).
* ❌ **No LinkedIn Ads / LinkedIn Insight Tag** (Excluded by strategy; focus strictly on Google Search/YouTube, Meta, TikTok, and Dark Social WhatsApp/WeChat).
* ❌ **No Third-Party Vlogger Embeds** (2026 DMW Seabased Rules prohibit unaccredited external recruitment vloggers; embed SSSI in-house media only).
* ❌ **No Extra Unrequested Pages** (Strictly locked to the **12 production routes** defined in Section 2).

### C. Visibility-First Optimization Mandate
Every technical and copy decision must serve **online visibility and discoverability**:
1. **Crawlable Static HTML:** Every route compiles to clean, semantic HTML5 with zero client-side-only rendering blockers.
2. **Core Web Vitals Lock:** Target **< 1.5s LCP**, **< 0.05 CLS**, and **95+ Lighthouse SEO/Performance** on 3G/4G mobile and shipboard VSAT (WebP/AVIF images, inline SVGs, YouTube click-to-load facades, zero bloated JS).
3. **Search Intent Mapping:** Every inside page targets a distinct commercial or regulatory keyword cluster (e.g., *"Philippines dry bulk manning agency"*, *"OPITO BOSIET Filipino rig crew"*, *"MARINA COC COP renewal Manila"*).

---

## 2. cPanel-Native Architecture & 12-Route Map

| Layer | Technology Choice | cPanel Compatibility & Visibility Advantage |
| :--- | :--- | :--- |
| **Frontend Generator** | **Astro (`output: 'static'`) + Tailwind CSS + Vanilla JS** | Compiles all 12 routes into pure static HTML/CSS/JS in `dist/`. Zero Node.js runtime needed on cPanel; instant Googlebot crawling. |
| **Backend APIs** | **Native PHP 8.1+ (`/public_html/api/*.php`)** | Runs natively on every cPanel host. Handles CSRF, B2B RFQs, B2C Applications + CV uploads, newsletter signups, and CRM webhooks. |
| **Storage & Sync** | **Outside-Webroot Uploads + Flat JSON + cPanel Cron** | CVs store in `/home/<cpanel_user>/sssi_uploads/` (0750, unreachable via HTTP). Standby Crew Matrix refreshes nightly via cPanel Cron. |
| **Security & Routing** | **Apache/LiteSpeed `.htaccess`** | Forces HTTPS, enforces trailing slashes, enables Gzip/Brotli + 1-year caching, enforces CSP/HSTS/XSS headers, blocks config/logs. |
| **Deployment** | **`.cpanel.yml` + `scripts/build-cpanel-zip.sh`** | One-click cPanel Git Version Control deploy or single `cpanel-release.zip` upload-and-extract into `public_html/`. |

### Locked 12-Route Sitemap
```text
seasunshineshipping.com.ph
├── /                           [Split-Funnel Homepage: Principal vs. Seafarer Router]
├── /principals/                [B2B Risk-Mitigation Hub & 150-Day DMW Fast-Track]
├── /principals/crew-matrix/    [Live Anonymized Standby Crew Matrix]
├── /fleet/dry-cargo/           [Wave 1 SEO/Ads Landing: Bulk, Capesize, Wood Chip, Container, Car Carrier, Gen Cargo]
├── /fleet/offshore/            [Wave 2 SEO/Ads Landing: Offshore Drilling & Oil Rigs (OPITO/BOSIET)]
├── /fleet/cruise-yacht/        [Wave 3 SEO/Ads Landing: Cruise Ships & Private Yachts]
├── /vetting-and-iso/           [ISO 9001 (53Q19771 / UKAS 5965) Audit Workflow & Video Hub]
├── /seafarers/                 [B2C Career Portal, Cadetship & Family Welfare]
├── /seafarers/apply/           [2-Minute Mobile-First Application Wizard -> CRM]
├── /insights/                  [MARINA & DMW Compliance Hub + Owned Newsletter]
├── /about/                     [21+ Year Manila Heritage, Pioneer Staff & Manila HQ]
└── /legal/                     [2026 DMW Rules, RA 12021 Sec. 31, RA 10173 Privacy & DPO Portal]
```

---

## 3. Verified Fact Registry & Locked Design System

### Verified Corporate & Statutory Facts (Only Approved Values)
* **Legal Name:** Sea Sunshine Shipping, Inc. (SSSI)
* **Tagline:** *"Our experience, your advantage & from here you're almost there."*
* **Operating Heritage:** 21+ years in maritime manning (Manila, Philippines)
* **Core Values:** Sacrifice, Nurture, Enthusiasm
* **ISO 9001 Certification:** GlobalGROUP ISO 9001:2015 | Registration No. **`53Q19771`** | Accreditation Body: **UKAS Management Systems `5965`**
* **DMW / POEA License:** **`POEA-043-SB-060221-R-MLC`** (2026 DMW 150-day discretionary provisional principal accreditation ready)
* **MARINA Tracking:** **`MARINA MC DS-2020-02`**
* **Manila HQ:** 3rd Floor Delgado Building, 637 Bonifacio Drive, Port Area, Manila, Philippines 1018
* **Landlines:** `+632-8-400-1013` / `+632-8-400-6074` / `+632-8-523-0599`
* **Mobile:** `+63960-840-7698` (Smart) / `+63906-358-1761` (Globe)
* **Emails:** `manning@seasunshineshipping.com.ph` (B2B) | `apply@seasunshineshipping.com.ph` (B2C) | `dpo@seasunshineshipping.com.ph` (Data Protection Officer)

### Locked Visual Design Tokens ("Editorial Off-White + Restrained Crimson")
* **Canvas:** `#FAF9F6` | **Alternating Stone:** `#F2F0EC` | **Cards/Modals:** `#FFFFFF` (`1px solid #E5E2DC`)
* **Primary Ink:** `#0F1C26` | **Muted Body:** `#4A5568` | **Subtle Meta:** `#64748B`
* **Restrained Accent:** `#A80000` (SSSI Deep Crimson) | Hover: `#850000` | Tint: `#FDF2F2` | Tint Border: `#F0D4D4` *(Never use `#A80000` as a full-page/section background)*
* **Typography:** `Plus Jakarta Sans` (Display), `Inter` (Body), `JetBrains Mono` (Licenses, Crew IDs, KPIs)
* **Official SVGs:** Reuse the exact inline SVG geometry from `reference/prototype.html` for the SSSI Logo (Header, Stacked Footer, Modal, Favicon) and GlobalGROUP ISO 9001 + UKAS `5965` (`53Q19771`) mark.

---

## 4. Data Privacy (RA 10173 / GDPR) & cPanel Security Hardening Specification

All frontend forms, analytics, and PHP 8.1+ endpoints MUST implement the following security and privacy controls:

### A. Data Privacy Compliance (RA 10173 Philippine DPA + EU/UK GDPR Alignment)
1. **Explicit Unchecked-by-Default Consent:** Every form (`/seafarers/apply/`, B2B RFQ modal, Newsletter signup) MUST include an unchecked-by-default consent checkbox linking to `/legal/#privacy-policy` and displaying the DPO contact (`dpo@seasunshineshipping.com.ph`). Backend PHP MUST reject submissions where `dpa_consent !== 'true'`.
2. **Consent-Gated Analytics Banner:** Implement a lightweight, non-intrusive Cookie & Privacy Consent Bar (Accept / Essential Only) that blocks Meta Pixel, TikTok Pixel, and Google Ads remarketing tags until the visitor opts in—protecting EU/UK ship principals under GDPR while keeping GA4 cookieless/consent-mode compliant.
3. **Zero Public PII in Crew Matrix:** `/api/crew-matrix.php` and `sync_crew_matrix.php` MUST enforce a strict field allowlist (`id`, `rank`, `dept`, `senior`, `vessel`, `exp`, `certs`, `score`, `avail`). Any PII fields (`name`, `email`, `phone`, `passport`, `sirb`, `address`) are programmatically stripped before writing `live-crew-matrix.json`.
4. **Data Minimization & Retention Disclosure:** State clearly on `/legal/` that seafarer CVs and intake logs are retained strictly for active crew pooling and deleted upon written DPO request or after 24 months of inactivity.

### B. cPanel & PHP 8.1+ Security Hardening
1. **Outside-Webroot Secrets & Uploads:**
   * Store `config.php` in `/home/<cpanel_user>/sssi_config/config.php` (`0640`)—never inside `public_html/`.
   * Store uploaded CVs in `/home/<cpanel_user>/sssi_uploads/` (`0750`) with a deny-all `.htaccess` fallback.
2. **Strict File Upload Verification (`api/apply.php`):**
   * Verify real MIME type using PHP `finfo_file()` (allow ONLY `application/pdf`, `image/jpeg`, `image/png`) + verify extension allowlist + enforce `<= 5MB` size limit.
   * Strip original filename completely; rename to `bin2hex(random_bytes(16)) . '.' . $ext` so path traversal or PHP execution is impossible.
3. **CSRF, Honeypot & Rate Limiting (`api/_bootstrap.php`):**
   * Enforce same-origin `Origin`/`Referer` checks and session-bound CSRF tokens issued by `/api/csrf.php` (`SameSite=Strict`, `Secure`, `HttpOnly`).
   * Include a hidden honeypot field (`website_url`) that silently drops bot submissions.
   * Enforce IP-based file rate limiting (max 10 POST requests per 10 minutes per IP; return HTTP `429`).
4. **Input Sanitization & Safe Headers:**
   * Sanitize all inputs (`filter_var`, `htmlspecialchars`), prevent email header injection (`\r`/`\n` stripping), and suppress PHP `display_errors` in production (log privately outside webroot).
5. **Apache/LiteSpeed `.htaccess` Fortress:**
   * Force `HTTPS` (301) and canonical non-www (or www) host.
   * Set `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, and a tight `Content-Security-Policy` (allowing only self, Google Fonts, GTM/GA4, YouTube nocookie, Meta, TikTok).
   * Block all HTTP access to dotfiles (`.env`, `.git`, `.htaccess`), `*.log`, `*.json` in private folders, `config*.php`, and `scripts/`.

---

## 5. Production Copywriting Deck — Vertical Landing Pages

Antigravity must use this exact, visibility-optimized copy on the three vertical landing pages:

### Wave 1: Dry Cargo & Car Carriers (`/fleet/dry-cargo/`)
* **SEO Title:** `Philippines Dry Bulk, Container & Car Carrier Manning Agency | Sea Sunshine Shipping`
* **Meta Description:** `ISO 9001-certified Manila manning agency supplying strict-vetted Filipino full crews for Capesize Bulk Carriers, Wood Chip, Containers, General Cargo & PCTC Car Carriers.`
* **Pre-Filtered Matrix Default:** `Bulk / Capesize` (with quick-toggle pills for `Wood Chip`, `Container`, `Car Carrier`, `General Cargo`)
* **WhatsApp Pre-Fill:** `"Hi SSSI Operations, I am inquiring about vetted Dry Bulk / Container / Car Carrier crews for our fleet."`
* **Eyebrow:** `WAVE 1 CORE FLEET • ISO 9001 (53Q19771) • ZERO TANKERS`
* **H1:** `Strict-Vetted Filipino Crews for Dry Bulk, Containers & Car Carriers.`
* **Subheadline:** `Cut Port State Control (PSC) detentions, RightShip deficiencies, and officer turnover. Deploy pre-vetted full crews or senior officers from Manila—backed by 21+ years of ISO 9001 due diligence and the 150-day DMW provisional accreditation fast-track.`
* **3 Pillars:**
  1. **RightShip & Paris/Tokyo MoU PSC Readiness:** *Pre-departure technical auditing aligned with RightShip dry-bulk inspections, hatch-cover/cargo-hold protocols, and zero-deficiency PSC checklists.*
  2. **Electronic Engine & Specialized Vessel Experience:** *Pre-vetted Chief Engineers and 2nd Engineers experienced on MAN B&W ME-C, WinGD RT-flex, 14,000+ TEU container lashing/reefers, PCTC Ro-Ro ramps, and Wood Chip crane hydraulics.*
  3. **150-Day DMW Provisional Onboarding:** *Leverage the 2026 DMW 150-day discretionary provisional principal accreditation to mobilize trial vessel crews in weeks while full accreditation completes in parallel.*

### Wave 2: Offshore Drilling & Oil Rigs (`/fleet/offshore/`)
* **SEO Title:** `Philippines Offshore Rig & Drilling Crew Manning Agency | OPITO & BOSIET Certified | SSSI`
* **Meta Description:** `ISO 9001 Manila crewing partner for Offshore Drilling & Oil Rigs. Pre-vetted Filipino technical officers, ETOs, and rig ratings with valid OPITO, BOSIET, FOET & HUET.`
* **Pre-Filtered Matrix Default:** `Offshore Rigs`
* **WhatsApp Pre-Fill:** `"Hi SSSI Operations, I am inquiring about OPITO/BOSIET-certified Filipino crews for our Offshore Drilling / Rig operations."`
* **Eyebrow:** `WAVE 2 ENERGY VERTICAL • OPITO / BOSIET / FOET VERIFIED`
* **H1:** `Safety-Critical Filipino Crews for Offshore Drilling & Oil Rigs.`
* **Subheadline:** `Offshore downtime costs hundreds of thousands per day. SSSI supplies incident-free, strictly audited Filipino Chief Engineers, ETOs, crane operators, and rig ratings—pre-verified for OPITO, BOSIET, FOET, HUET, and OGUK medical standards.`
* **3 Pillars:**
  1. **100% Authentic OPITO & Safety Certification Audits:** *Direct verification of OPITO, BOSIET, FOET, HUET, H2S, and Stage 3 Rigging/Slinging certificates before presenting any anonymized CV.*
  2. **High-Voltage, DP3 & Jack-Up Technical Bench:** *Pre-screened Filipino ETOs, Chief Engineers, and mechanical technicians with documented sea service on Jack-Up rigs, Semi-Submersibles, and DP3 units.*
  3. **Strict PEME, OGUK Medical & P&I Protection:** *ISO 9001 medical vetting and RA 12021-compliant documentation trails that reduce offshore medical evacuations and operator liability.*

### Wave 3: Cruise Ships & Private Yachts (`/fleet/cruise-yacht/`)
* **SEO Title:** `Philippines Cruise Ship & Private Yacht Crewing Agency | US C1/D & Schengen Ready | SSSI`
* **Meta Description:** `ISO 9001 Manila manning agency for European Cruise Lines & Private Superyachts. Strict-vetted Filipino deck, technical, and 5-star hotel/catering crew with STCW Crowd & Crisis certs.`
* **Pre-Filtered Matrix Default:** `Cruise & Yacht`
* **WhatsApp Pre-Fill:** `"Hi SSSI Operations, I am inquiring about vetted Filipino crew for our Cruise Ship / Private Yacht fleet."`
* **Eyebrow:** `WAVE 3 HOSPITALITY & YACHTING • US C1/D & SCHENGEN READY`
* **H1:** `5-Star Vetted Filipino Crew for Cruise Ships & Private Yachts.`
* **Subheadline:** `Guest experience and vessel safety are inseparable. SSSI recruits, screens, and deploys polished Filipino hotel directors, chief stewards, deck/engine officers, and catering teams—backed by STCW Crowd & Crisis Management and 21+ years of retention-focused welfare.`
* **3 Pillars:**
  1. **STCW Crowd & Crisis Management Verified:** *Pre-verified STCW V/2 Crowd Management, Crisis Management & Human Behavior, Passenger Safety, and MLC 2006 food hygiene/HACCP standards.*
  2. **Visa-Ready Mobilization (US C1/D & Schengen):** *Standby pool prioritizes candidates holding valid US C1/D and Schengen visas to eliminate embarkation delays across European and Caribbean turnarounds.*
  3. **Low-Turnover Hospitality Culture:** *Pioneer Manila staff, structured family welfare, and zero-placement-fee commitment (RA 12021 Sec. 31) deliver loyal, high-morale crew who return season after season.*

---

## 6. Step-by-Step Antigravity Execution Prompts

**Pre-Step:** Create workspace `sssi-website` in Google Antigravity, copy your locked prototype to `reference/prototype.html`, and place this file at `playbook.md`. Run **Prompts 0 through 6** in order.

### Prompt 0: Initialize Workspace, Rules & Anti-Hallucination Constitution
```markdown
You are setting up the production repository for Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph). Read `playbook.md` and `reference/prototype.html` completely before writing code.

Execute:
1. Initialize an Astro project (`output: 'static'`) with Tailwind CSS. Install ZERO SSR/Node adapters (must deploy to standard cPanel Apache/LiteSpeed + PHP 8.1+).
2. Create `AGENTS.md` at the repo root encoding:
   - The core objective (maximize online visibility, SEO authority, and B2B/B2C conversion).
   - The Anti-Hallucination & Scope-Creep Guardrails from `playbook.md` Section 1 (strictly 12 routes, zero invented facts/testimonials/IDs, log missing external IDs in `MISSING_ASSETS.md`).
3. Create four flat rule files in `.agents/rules/` (with valid YAML frontmatter `trigger: always_on`):
   - `01-brand-and-ui-lock.md`: Lock Editorial Off-White + Restrained `#A80000` Crimson tokens, fonts, and exact inline SVGs from `reference/prototype.html`.
   - `02-cpanel-php-security.md`: Enforce static Astro + PHP 8.1+, outside-webroot config/uploads, CSRF, `finfo_file()` MIME checks, rate limiting, honeypot, and `.htaccess` security headers.
   - `03-maritime-and-privacy-compliance.md`: Enforce 100% Tanker Purge, verified Fact Registry values only, unchecked-by-default RA 10173 consent, GDPR consent-gated pixels, RA 12021 Sec. 31 Zero Placement Fee, zero LinkedIn scripts, zero third-party vlogger embeds.
   - `04-visibility-and-anti-hallucination.md`: Enforce semantic HTML5, Schema.org JSON-LD, <1.5s LCP, strict 12-route scope lock, and zero fabricated data.

Confirm `npm run build` succeeds and show the file tree.
```

### Prompt 1: Create the 5 Specialist Agent Skills
```markdown
Create five workspace Agent Skills inside `.agents/skills/` using Antigravity's SKILL.md format (`name` and third-person `description` in YAML frontmatter, plus Goal, Instructions, Verification Checklist):

1. `.agents/skills/maritime-ui-builder/SKILL.md` — Builds Astro pages/components matching `reference/prototype.html` tokens and SVGs, enforcing <1.5s LCP, YouTube click-to-load facades, and mobile thumb-zone CTAs.
2. `.agents/skills/cpanel-php-backend/SKILL.md` — Builds hardened cPanel PHP 8.1+ APIs, CSRF, IP rate limiting, honeypot, `finfo_file()` outside-webroot uploads, PII-stripping Cron sync, and `.htaccess` security fortress.
3. `.agents/skills/privacy-and-compliance-auditor/SKILL.md` — Audits `src/` and `cpanel-backend/` for RA 10173, GDPR consent-gating, RA 12021 Sec. 31, 2026 DMW rules, exact ISO/UKAS/POEA numbers, zero PII leakage, and 100% Tanker Purge via automated grep checks.
4. `.agents/skills/seo-visibility-engineer/SKILL.md` — Wires Schema.org JSON-LD (`Organization`, `EmploymentAgency`, `FAQPage`, `BreadcrumbList`), OpenGraph/Twitter cards, XML sitemap, `robots.txt`, and consent-gated GTM/GA4/Google Ads/Meta/TikTok events (NO LinkedIn).
5. `.agents/skills/cpanel-release-packager/SKILL.md` — Runs `npm run build`, merges `cpanel-backend/` into `dist/`, lints PHP (`php -l`), verifies 12 routes + zero broken links, generates `.cpanel.yml`, and builds `cpanel-release.zip`.

Confirm all 5 skills are created and valid.
```

### Prompt 2: Build Brand SVGs, Shared Layout, Privacy Banner & Data Seeds
```markdown
Activate `maritime-ui-builder` and `seo-visibility-engineer`. Build the shared foundation in `src/`:

1. Configure `tailwind.config.mjs` and `src/styles/global.css` with the exact tokens and fonts from `playbook.md` Section 3.
2. Create `src/components/BrandLogos.astro` extracting the exact inline SVGs from `reference/prototype.html` (SSSI Header, Stacked Footer, Modal Mark, Favicon, and GlobalGROUP ISO 9001 + UKAS 5965 / Reg. 53Q19771 mark).
3. Create `src/components/ConsentBanner.astro`: Lightweight off-white/charcoal Cookie & Privacy Consent Bar (Accept All / Essential Only) storing preference in `localStorage` and gating Meta, TikTok, and Google Ads scripts until opt-in.
4. Create `src/layouts/BaseLayout.astro` with:
   - Full SEO meta head (canonical URL, OpenGraph, Twitter Card, Schema.org `Organization` + `EmploymentAgency` JSON-LD).
   - Sticky Top Navigation (Principals dropdown, Seafarers dropdown, MARINA Hub, About, `Crewing Desk`, `Apply Now`).
   - Exact Three-Tier Compliance & Certification Showcase Footer from `reference/prototype.html`.
   - `src/components/AuditDossierModal.astro` (1-click copy + toast) and `src/components/CrewingDeskWidget.astro` (EU/UK/GR WhatsApp, China/SG WeChat QR + Copy ID, isolated Seafarer Desk).
5. Create `src/data/crew-matrix-seed.json` (24 anonymized zero-tanker entries), `src/data/credentials.json`, and `src/data/insights-posts.json` (6 MARINA/DMW briefs).
```

### Prompt 3: Build Homepage & B2B Principal Funnel (7 Pages)
```markdown
Activate `maritime-ui-builder` and `seo-visibility-engineer`. Build the Homepage and B2B Principal Funnel using `BaseLayout.astro` and the exact copywriting deck in `playbook.md` Section 5:

1. `src/components/CrewMatrix.astro`: Fetches `/api/crew-matrix.php` (fallback to `crew-matrix-seed.json`), supports `defaultVesselFilter`, 4 live KPI cards, Vessel/Dept/Availability/Keyword filters, and B2B RFQ modal (with unchecked RA 10173/GDPR consent checkbox + CSRF token) posting to `/api/rfq.php`.
2. Build these 7 routes:
   - `src/pages/index.astro` (`/`)
   - `src/pages/principals/index.astro` (`/principals/`)
   - `src/pages/principals/crew-matrix.astro` (`/principals/crew-matrix/`)
   - `src/pages/fleet/dry-cargo.astro` (`/fleet/dry-cargo/`) — exact Wave 1 copy
   - `src/pages/fleet/offshore.astro` (`/fleet/offshore/`) — exact Wave 2 copy
   - `src/pages/fleet/cruise-yacht.astro` (`/fleet/cruise-yacht/`) — exact Wave 3 copy
   - `src/pages/vetting-and-iso.astro` (`/vetting-and-iso/`) — ISO 9001 workflow + 3 YouTube click-to-load facades (`youtube-nocookie.com`).
```

### Prompt 4: Build B2C Seafarer Portal, Insights Hub, About & Legal (5 Pages)
```markdown
Activate `maritime-ui-builder` and `seo-visibility-engineer`. Build the remaining 5 routes:

1. `src/components/SeafarerWizard.astro`: 4-Step 2-Minute Mobile Wizard (zero tankers, zero PDF downloads) with Rank/Vessel chips, Document toggles, 1-tap CV file upload (<=5MB PDF/JPG/PNG), Review summary, mandatory unchecked-by-default RA 10173 consent, CSRF token, and honeypot. Posts `FormData` to `/api/apply.php`, displays `SSSI-2026-XXXX`, and renders a pre-filled WhatsApp Recruitment Desk handoff button.
2. Build these 5 routes:
   - `src/pages/seafarers/index.astro` (`/seafarers/`) — Career Portal, Cadetship, Family Welfare, RA 12021 Sec. 31 Zero Placement Fee.
   - `src/pages/seafarers/apply.astro` (`/seafarers/apply/`) — Distraction-free mobile wizard page.
   - `src/pages/insights/index.astro` (`/insights/`) — MARINA & DMW Compliance Hub (`All` / `For Principals` / `For Seafarers` tabs) + Newsletter signup (with unchecked consent checkbox) posting to `/api/newsletter.php`.
   - `src/pages/about.astro` (`/about/`) — 21+ Year Heritage, Pioneer Staff, Core Values (Sacrifice, Nurture, Enthusiasm), Manila HQ.
   - `src/pages/legal.astro` (`/legal/`) — Complete statutory hub with anchor sections: `#dmw-rules`, `#zero-placement-fee` (RA 12021 Sec. 31), `#privacy-policy` (RA 10173 + GDPR + 24-month retention + DPO `dpo@seasunshineshipping.com.ph` data deletion request instructions), and `#iso-quality-policy`.
```

### Prompt 5: Build Hardened cPanel PHP 8.1+ Backend & `.htaccess`
```markdown
Activate `cpanel-php-backend`. Build the complete hardened PHP 8.1+ backend inside `cpanel-backend/` strictly obeying `playbook.md` Section 4:

1. `cpanel-backend/config.sample.php`: Outside-webroot config template (`SMTP_*`, `MANNING_EMAIL`, `APPLY_EMAIL`, `CRM_WEBHOOK_B2B`, `CRM_WEBHOOK_B2C`, `CRM_SYNC_API_URL`, `CRM_API_KEY`, `UPLOAD_DIR`, `ALLOWED_ORIGINS`).
2. `cpanel-backend/api/_bootstrap.php`: Strict JSON headers, `Origin` check, session CSRF verification (`SameSite=Strict; Secure; HttpOnly`), IP file rate limiter (10 req / 10 min -> 429), honeypot check, header-injection sanitizer, and cURL CRM webhook helper with private outside-webroot error logging.
3. `cpanel-backend/api/csrf.php`: Issues fresh CSRF token JSON.
4. `cpanel-backend/api/crew-matrix.php`: Serves `live-crew-matrix.json` through a strict non-PII field allowlist with 5-minute cache headers.
5. `cpanel-backend/api/rfq.php`: Validates B2B RFQ + mandatory consent, forwards to `CRM_WEBHOOK_B2B`, emails `manning@seasunshineshipping.com.ph`, returns WhatsApp/WeChat handoff payload.
6. `cpanel-backend/api/apply.php`: Validates `multipart/form-data` + mandatory `dpa_consent === 'true'`, validates CV via `finfo_file()` (PDF/JPG/PNG <= 5MB), renames with `bin2hex(random_bytes(16))`, saves to outside-webroot `UPLOAD_DIR`, generates `SSSI-2026-XXXX`, forwards to `CRM_WEBHOOK_B2C`, emails `apply@seasunshineshipping.com.ph`.
7. `cpanel-backend/api/newsletter.php`: Validates email + consent, logs outside webroot, forwards to CRM/newsletter webhook.
8. `cpanel-backend/scripts/sync_crew_matrix.php`: CLI-only nightly Cron script that fetches CRM standby counts, strips all PII via allowlist, and atomically writes `live-crew-matrix.json`.
9. `cpanel-backend/.htaccess`: Force HTTPS, clean trailing slashes, Gzip/Brotli, 1-year static caching, HSTS, CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, Permissions-Policy, and deny-all rules for dotfiles, `config*.php`, `*.log`, and `scripts/`.
```

### Prompt 6: Full Privacy/Compliance Audit, SEO Wireup & cPanel Release Package
```markdown
Activate `seo-visibility-engineer`, `privacy-and-compliance-auditor`, and `cpanel-release-packager` in sequence:

1. Wire `src/components/AnalyticsHead.astro` inside `BaseLayout.astro` gated by `ConsentBanner.astro` (`PUBLIC_GTM_ID`, `PUBLIC_GA4_ID`, `PUBLIC_META_PIXEL_ID`, `PUBLIC_TIKTOK_PIXEL_ID`) + all 6 custom GA4 events. Confirm ZERO LinkedIn scripts exist. Add `@astrojs/sitemap` and `public/robots.txt`.
2. Run a full `privacy-and-compliance-auditor` sweep across `src/` and `cpanel-backend/`:
   - Grep check: 0 occurrences of `tanker`, `pumpman`, `oil/chem`, `vlcc`, or `linkedin`.
   - Verify exact Fact Registry values (`53Q19771`, `5965`, `POEA-043-SB-060221-R-MLC`, `MARINA MC DS-2020-02`, RA 12021 Sec. 31, RA 10173 DPO).
   - Verify every form consent checkbox defaults to unchecked and backend PHP rejects `dpa_consent !== 'true'`.
   - Verify `crew-matrix.php` enforces the non-PII allowlist and `apply.php` uses `finfo_file()` + random filenames outside `public_html`.
   - Verify exactly 12 routes exist in `src/pages/` (zero scope creep).
3. Create `scripts/build-cpanel-zip.sh` and `.cpanel.yml` to build Astro, merge `cpanel-backend/` (excluding secrets), lint PHP, and output `cpanel-release.zip` + `MISSING_ASSETS.md`.
4. Run the build and report pass/fail on every gate.
```

---

## 7. cPanel Server Go-Live Checklist

1. **PHP Version:** cPanel → **MultiPHP Manager** → Set `seasunshineshipping.com.ph` to **PHP 8.1, 8.2, or 8.3**.
2. **Outside-Webroot Directories:** Create `/home/<cpanel_user>/sssi_uploads/` (`0750`), `/home/<cpanel_user>/sssi_logs/` (`0750`), and `/home/<cpanel_user>/sssi_config/config.php` (`0640`, copied from `config.sample.php` with live SMTP & CRM webhooks).
3. **Deploy:** Upload & extract `cpanel-release.zip` into `/home/<cpanel_user>/public_html/` (or connect Git via `.cpanel.yml`). Verify `0755` folders, `0644` files.
4. **SSL:** Confirm AutoSSL / Let's Encrypt is active in cPanel → **SSL/TLS Status**.
5. **Nightly CRM Sync Cron:** cPanel → **Cron Jobs** → `0 2 * * * /usr/local/bin/php /home/<cpanel_user>/public_html/scripts/sync_crew_matrix.php`.
6. **Live Verification:** Test (a) HTTPS redirect & security headers, (b) Consent Banner gating pixels, (c) B2B RFQ on `/principals/crew-matrix/`, and (d) Seafarer Application + PDF upload on `/seafarers/apply/` (confirm randomized PDF lands in `/home/<cpanel_user>/sssi_uploads/` and returns `SSSI-2026-XXXX`).

---

## Phase 2 Extension: Mission Control & Standby Pool Engine
The 12-route public website is managed and fed by the cPanel-native Mission Control backend.
- **Master Sprint Playbook:** `sssi_mission_control_playbook.md`
- **UI Reference Prototype:** `reference/mission-control.html`
- **Specialist Agent Skill:** `.agents/skills/standby-pool-mission-control/SKILL.md`
- **Authorized Phase 2 Routes:** `/mission-control/` (authenticated staff portal, `noindex`) and `/shortlist/` (72-hour tokenized zero-PII principal room, `noindex`)
