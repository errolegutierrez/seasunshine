---
name: maritime-ui-builder
description: >-
  Builds Astro static pages, shared layouts, and interactive vanilla-JS components
  for Sea Sunshine Shipping, Inc. matching the locked Editorial Off-White and
  Restrained Crimson design system in reference/prototype.html. Use this skill when
  authoring brand SVGs, layouts, Crew Matrix views, vertical landing pages, the
  2-minute mobile seafarer wizard, or any UI component in src/.
---

# Maritime UI Builder

## Goal
Build high-visibility, audit-grade Astro static pages and components that reproduce the exact visual design language, SVG geometry, and responsive UX of `reference/prototype.html` while maintaining `<1.5s–1.8s` LCP, `<0.05` CLS, and zero client-side framework bloat.

## Prerequisites & Guardrails
- Read `playbook.md` Sections 3 & 5 and `reference/prototype.html` before authoring UI code.
- Obey `.agents/rules/01-brand-and-ui-lock.md`, `.agents/rules/03-maritime-compliance.md`, and `.agents/rules/04-anti-hallucination-scope-lock.md`.
- **Zero Tankers:** Never include tanker vessel options, ranks, or copy in chips, filters, cards, or tables.
- **Zero Fabrication:** Use only verified facts from `playbook.md` Section 3 and exact Wave 1–3 copy from Section 5. For missing video IDs or imagery, insert `<!-- TODO: [EXACT ITEM] -->` and log in `MISSING_ASSETS.md`.

## Step-by-Step SOP

### 1. Configure Design Tokens & Typography
- Configure `tailwind.config.mjs` and `src/styles/global.css` with the exact tokens:
  - `offwhite: '#FAF9F6'`, `stone: '#F2F0EC'`, `hairline: '#E5E2DC'`, `ink: '#0F1C26'`, `muted: '#4A5568'`, `subtle: '#64748B'`, `sssiRed: '#A80000'`, `sssiRedHover: '#850000'`, `sssiRedTint: '#FDF2F2'`, `sssiRedBorder: '#F0D4D4'`, `emeraldLive: '#0F766E'`, verified emerald `#10B981`.
  - Fonts: `Plus Jakarta Sans` (display), `Inter` (body), `JetBrains Mono` (monospace data/licenses).
- Never use `#A80000` as a full-section or full-page background.

### 2. Extract Official Inline SVGs Verbatim (`src/components/BrandLogos.astro`)
- Copy the exact inline SVG markup from `reference/prototype.html` without modifying coordinates or path data:
  - Horizontal Header SSSI Logo (`viewBox="0 0 116 56"`)
  - Vertical Stacked Footer SSSI Logo (`viewBox="0 0 240 112"`)
  - Compact Modal SSSI Mark (`viewBox="0 0 116 56"`)
  - Inline SVG Favicon (`viewBox="0 0 64 64"`)
  - GlobalGROUP ISO 9001 + UKAS `5965` (`REGISTRATION NO. 53Q19771`) Mark (`viewBox="0 0 360 250"`)

### 3. Build Shared Layout & Global Modals (`src/layouts/BaseLayout.astro`)
- Include semantic `<header>`, `<nav>`, `<main>`, and Three-Tier Compliance & Certification Showcase `<footer>`.
- Wire `AuditDossierModal.astro` (1-click copy for individual credentials and `Copy All Reg. Numbers` with toast notification).
- Wire `CrewingDeskWidget.astro` with isolated queues:
  - `EU / UK / GR`: WhatsApp Business (`+63960-840-7698`)
  - `China / SG`: Operations WeChat QR + 1-click Copy ID
  - `Seafarer Desk`: Isolated B2C Recruitment WhatsApp (`+63906-358-1761`)
- Mount `CookieConsent.astro` / `ConsentBanner.astro` cleanly without causing layout shift (`CLS < 0.05`).

### 4. Build Core Interactive Components (Vanilla JS Only)
- **`CrewMatrix.astro`:** Fetch `/api/crew-matrix.php` with clean static fallback to `src/data/crew-matrix-seed.json`. Support `defaultVesselFilter` prop, 4 live KPI cards (`Standby Crew Shown`, `Senior Officers`, `Ready < 14 Days`, `Avg. Vetting Score`), filters (Vessel, Dept, Availability, Keyword), and B2B RFQ modal posting to `/api/rfq.php` with fresh CSRF token from `/api/csrf.php`, honeypot `website_url`, and unchecked-by-default RA 10173/GDPR consent checkbox.
- **`SeafarerWizard.astro`:** Mobile thumb-zone 4-step application wizard (minimum 44px touch targets, zero downloadable PDFs):
  1. Rank & non-tanker Vessel chips
  2. Earliest Availability & valid document toggles
  3. Contact inputs + 1-tap CV file input (`accept=".pdf,.jpg,.jpeg,.png"`, client check `<= 5MB`)
  4. Review summary + mandatory **unchecked-by-default** RA 10173 consent + RA 12021 Sec. 31 zero placement fee notice + CSRF + honeypot -> `FormData` POST to `/api/apply.php` -> display `SSSI-2026-XXXX` and pre-filled Recruitment WhatsApp handoff.
- **In-House Video Facades (`/vetting-and-iso/`):** Render click-to-load poster cards that inject `https://www.youtube-nocookie.com/embed/<ID>?autoplay=1&rel=0` ONLY on user click (zero third-party vlogger embeds; zero eager YouTube iframes on load).

### 5. Build Strictly Locked 12 Routes
- Author ONLY the 12 routes listed in `AGENTS.md` and `.agents/rules/04-anti-hallucination-scope-lock.md`.
- On `/fleet/dry-cargo/`, `/fleet/offshore/`, and `/fleet/cruise-yacht/`, implement verbatim copy, KPI pillars, pre-filtered matrix defaults, and WhatsApp pre-fills from `playbook.md` Section 5.

## Verification Checklist
- [ ] `npm run build` completes with zero TypeScript, Astro, or Tailwind errors.
- [ ] All official SSSI and GlobalGROUP/UKAS inline SVGs match `reference/prototype.html` verbatim.
- [ ] No full-crimson section backgrounds or dark-navy page themes exist.
- [ ] Every form renders an unchecked-by-default RA 10173/GDPR consent checkbox and hidden `website_url` honeypot.
- [ ] Video players use click-to-load `youtube-nocookie.com` facades with zero eager iframe loads.
- [ ] Mobile viewport (`375px`) exhibits zero horizontal scroll and thumb-friendly 44px+ CTA targets.
