---
name: seo-analytics-wireup
description: >-
  Configures technical SEO, Schema.org JSON-LD structured data, OpenGraph and
  Twitter metadata, XML sitemaps, robots.txt, and GDPR/RA 10173 consent-gated
  analytics (Google Consent Mode v2, GTM, GA4, Google Ads, Meta Pixel, TikTok
  Pixel) without LinkedIn scripts. Use this skill when wiring BaseLayout SEO,
  vertical landing page metadata, analytics components, or crawl files.
---

# SEO & Consent-Gated Analytics Engineer

## Goal
Maximize organic search visibility, rich-result eligibility, social share fidelity, and compliant multi-channel conversion tracking for `seasunshineshipping.com.ph` while strictly respecting EU/UK GDPR, RA 10173, Google Consent Mode v2, and Core Web Vitals (`<1.5s–1.8s` LCP, `95+` Lighthouse SEO).

## Prerequisites & Guardrails
- Obey `playbook.md` Sections 1C, 4A, 5, and Prompt 6, plus `.agents/rules/02-cpanel-security-and-privacy.md`, `.agents/rules/03-maritime-compliance.md`, and `.agents/rules/04-anti-hallucination-scope-lock.md`.
- **ZERO LinkedIn:** Never install LinkedIn Insight Tag (`snap.licdn.com`), LinkedIn pixels, or LinkedIn conversion triggers.
- **No Fake IDs:** Read analytics IDs strictly from `import.meta.env.PUBLIC_*` (`PUBLIC_GTM_ID`, `PUBLIC_GA4_ID`, `PUBLIC_GOOGLE_ADS_ID`, `PUBLIC_META_PIXEL_ID`, `PUBLIC_TIKTOK_PIXEL_ID`). When a value starts with `PLACEHOLDER_CONFIG_` or is empty, skip script injection safely without console errors.

## Step-by-Step SOP

### 1. Per-Route Technical SEO (`src/layouts/BaseLayout.astro`)
- Render unique `<title>` and `<meta name="description">` on every one of the 12 routes (exact verbatim titles/descriptions for Waves 1–3 from `playbook.md` Section 5).
- Emit strict trailing-slash canonical link: `<link rel="canonical" href="https://seasunshineshipping.com.ph{pathname}" />`.
- Emit complete OpenGraph (`og:type`, `og:site_name`, `og:title`, `og:description`, `og:url`, `og:image`) and Twitter Card (`twitter:card`, `twitter:title`, `twitter:description`, `twitter:image`) meta tags.
- Enforce semantic HTML5 landmarks and a single `<h1>` per route.

### 2. Schema.org JSON-LD Structured Data
Inject valid `<script type="application/ld+json">` payloads built strictly from `playbook.md` Section 3 (zero fabricated ratings, reviews, or metrics):
- **Global (`BaseLayout.astro`):** `@graph` containing `Organization` + `EmploymentAgency` for `Sea Sunshine Shipping, Inc.` with Manila HQ `PostalAddress`, official `telephone` numbers, `contactPoint` entries (`manning@seasunshineshipping.com.ph` for B2B, `apply@seasunshineshipping.com.ph` for B2C, `dpo@seasunshineshipping.com.ph` for Privacy), and `hasCredential` / `identifier` references (`POEA-043-SB-060221-R-MLC`, `ISO 9001:2015 Reg. No. 53Q19771 / UKAS 5965`, `MARINA MC DS-2020-02`).
- **Inner Routes:** `BreadcrumbList` reflecting exact route hierarchy.
- **Vertical & FAQ Pages (`/fleet/*`, `/principals/`, `/seafarers/`, `/legal/`):** `FAQPage` JSON-LD where explicit FAQ Q&A sections exist on-page.

### 3. Crawlability (`@astrojs/sitemap` & `public/robots.txt`)
- Install and configure `@astrojs/sitemap` in `astro.config.mjs` using `site: 'https://seasunshineshipping.com.ph'`.
- Create `public/robots.txt` allowing public crawling of all 12 static routes, disallowing `/api/` and `/scripts/`, and declaring `Sitemap: https://seasunshineshipping.com.ph/sitemap-index.xml`.

### 4. Google Consent Mode v2 & Consent-Gated Pixels (`CookieConsent.astro` + `AnalyticsHead.astro`)
- Before any GTM/GA4 snippet executes, initialize `window.dataLayer` and `gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied', functionality_storage: 'granted', security_storage: 'granted', wait_for_update: 500 })`.
- Persist user choice (`all` vs. `essential`) in `localStorage` under a dedicated key (e.g., `sssi_consent_v2`) and expose a footer/legal trigger to reopen preferences.
- Only when consent equals `all`:
  - Call `gtag('consent', 'update', { ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted', analytics_storage: 'granted' })`.
  - Dynamically load Meta Pixel (`PUBLIC_META_PIXEL_ID`), TikTok Pixel (`PUBLIC_TIKTOK_PIXEL_ID`), and Google Ads (`PUBLIC_GOOGLE_ADS_ID`) if real non-placeholder IDs are configured.

### 5. Wire the 6 Custom Conversion Events
Expose a clean helper `window.sssiTrack(eventName, params)` pushing to `dataLayer` / `gtag` (and consent-gated `fbq`/`ttq` where applicable) for:
1. `b2b_rfq_submit` — B2B Principal RFQ submission (vessel class, delivery channel, crew ID/package)
2. `b2c_seafarer_apply_submit` — Seafarer 2-minute wizard completion (rank, vessel class, ref ID — NEVER send applicant PII to analytics!)
3. `dark_social_click` — WhatsApp Business / WeChat QR / Copy WeChat ID clicks (tab: `eu`, `asia`, `seafarer`)
4. `crew_matrix_filter` — Vessel/Department/Availability filter engagement on Crew Matrix
5. `audit_dossier_copy` — Clicks on `Copy All Reg. Numbers` or individual credential copy buttons
6. `newsletter_subscribe` — MARINA & DMW Compliance Brief signup (audience segment — zero raw email PII)

## Verification Checklist
- [ ] All 12 built HTML routes have unique `<title>`, `<meta name="description">`, canonical URL, OG/Twitter tags, and valid JSON-LD.
- [ ] `dist/sitemap-index.xml` lists all 12 canonical routes and `dist/robots.txt` points to the sitemap while disallowing `/api/`.
- [ ] Consent Mode v2 defaults to `denied`; Meta, TikTok, and Google Ads scripts do not load when `Essential Only` is selected.
- [ ] Zero PII (names, emails, phone numbers) is ever passed into `dataLayer` or pixel event payloads.
- [ ] Zero LinkedIn scripts or domains appear anywhere in code or CSP.
