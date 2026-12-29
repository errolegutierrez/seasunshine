---
trigger: always_on
---

# Rule 04: Anti-Hallucination, Scope Freeze & Visibility-First Guardrails

All agents MUST enforce strict scope control, factual discipline, and SEO/Core Web Vitals excellence across every commit.

## 1. Hard 12-Route Scope Freeze
ONLY these exact 12 routes may exist under `src/pages/`:
1. `/` (`src/pages/index.astro`)
2. `/principals/` (`src/pages/principals/index.astro`)
3. `/principals/crew-matrix/` (`src/pages/principals/crew-matrix.astro`)
4. `/fleet/dry-cargo/` (`src/pages/fleet/dry-cargo.astro`)
5. `/fleet/offshore/` (`src/pages/fleet/offshore.astro`)
6. `/fleet/cruise-yacht/` (`src/pages/fleet/cruise-yacht.astro`)
7. `/vetting-and-iso/` (`src/pages/vetting-and-iso.astro`)
8. `/seafarers/` (`src/pages/seafarers/index.astro`)
9. `/seafarers/apply/` (`src/pages/seafarers/apply.astro`)
10. `/insights/` (`src/pages/insights/index.astro`)
11. `/about/` (`src/pages/about.astro`)
12. `/legal/` (`src/pages/legal.astro`)

### Authorized Phase 2 Private & Tokenized Routes (cPanel PHP 8.1+ / MySQL 8/MariaDB PDO)
While the 12 public Astro routes under `src/pages/` remain strictly frozen, the following two `noindex` routes are explicitly authorized strictly per `sssi_mission_control_playbook.md` and `reference/mission-control.html`:
- `/mission-control/` — Authenticated SSSI staff portal (`noindex, nofollow`, Argon2id + RFC 6238 TOTP 2FA, dynamic database-driven RBAC, Ops Intake Quarantine Gate, Seafarer Standby Pool Power Tool, B2B RFQ Matcher, 150-Day DMW Tracker, Light local Quill.js CMS, Site Controls, and RA 10173 DPO/Audit Vault) powered by native cPanel PHP 8.1+ and MySQL 8/MariaDB via PDO prepared statements.
- `/shortlist/` — 72-hour cryptographically tokenized, zero-login, zero-PII Principal Shortlist Room (`noindex, nofollow`) powered by native cPanel PHP 8.1+ and PDO.
- `/principal-portal/` — Cryptographically tokenized, zero-login Principal Self-Registration, RFQ Application, and 2026 DMW 150-Day Provisional Onboarding Engine (`noindex, nofollow`, encrypted document vault) powered by native cPanel PHP 8.1+ and PDO.

### Strictly Out of Scope (Never Build Unless Explicitly Instructed)
- No public seafarer logins, seafarer self-service dashboards, or principal login portals.
- No WordPress/Drupal/Strapi/headless CMS platforms or Node.js SSR servers.
- No extra unrequested public landing pages beyond the 12 frozen routes, no dynamic article slug generators beyond `/insights/`, and no payment flows.

## 2. Zero-Hallucination & STOP-AND-ASK Protocol
- **Approved Fact Sources ONLY:** `playbook.md`, `sssi_mission_control_playbook.md`, `reference/prototype.html`, `reference/mission-control.html`, and user-supplied JSON files in `src/data/`.
- **Forbidden Inventions:**
  - NEVER fabricate ship principal names, client logos, vessel names, or customer testimonials.
  - NEVER invent deployment counts, fleet totals, retention percentages, or unverified KPIs outside the anonymized `src/data/crew-matrix-seed.json` dataset.
  - NEVER invent staff names, officer names, executive bios, license numbers, or certificate expiry dates.
  - NEVER fabricate external tracking IDs (`GTM-*`, `G-*`, Pixel IDs), YouTube video IDs, or CRM webhook URLs.
- **Missing Asset Procedure (STOP-AND-ASK):**
  - If a required asset, ID, or copy block is missing from `playbook.md`, insert an explicit `<!-- TODO: [EXACT ITEM] -->` comment in HTML/Astro templates or a `PLACEHOLDER_CONFIG_*` constant in `.env.example` / `config.sample.php`.
  - Log the missing item in `MISSING_ASSETS.md` and explicitly flag it in your response summary.

## 3. Visibility-First SEO & Core Web Vitals Guardrail
Every production route MUST meet these visibility standards:
1. **Core Web Vitals Lock:** Engineer for **<1.5s–1.8s LCP**, **<0.05 CLS**, and **95+ Lighthouse SEO & Performance** on 3G/4G mobile and low-bandwidth shipboard VSAT:
   - Use modern WebP/AVIF raster assets (only where needed) with explicit `width` and `height` attributes.
   - Use inline SVGs for brand/compliance marks and lightweight icons; zero heavy frontend runtime frameworks.
   - Use click-to-load `youtube-nocookie.com` video facades (never load raw YouTube iframes on initial page load).
2. **Semantic HTML5:** Use proper landmarks (`<header>`, `<nav>`, `<main>`, `<section>`, `<article>`, `<footer>`), one `<h1>` per page, logical heading hierarchy (`h1` -> `h2` -> `h3`), and accessible `aria-label` / `alt` attributes.
3. **Unique Metadata & Canonicalization:** Every route MUST define a unique `<title>`, `<meta name="description">`, canonical `<link rel="canonical" href="https://seasunshineshipping.com.ph/..." />`, and OpenGraph/Twitter tags.
4. **Structured Data (Schema.org JSON-LD):** Embed valid JSON-LD (`Organization`, `EmploymentAgency`, `BreadcrumbList`, plus `FAQPage` / `Article` where appropriate) aligned strictly with the Verified Fact Registry.
5. **Exact Vertical Copy Lock:** On `/fleet/dry-cargo/`, `/fleet/offshore/`, and `/fleet/cruise-yacht/`, use the exact SEO titles, meta descriptions, eyebrows, H1s, subheadlines, 3 pillars, pre-filtered matrix defaults, and WhatsApp pre-fills defined in `playbook.md` Section 5.
