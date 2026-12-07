---
name: dmw-compliance-auditor
description: >-
  Audits src/, public/, and cpanel-backend/ for Philippine maritime regulatory
  compliance (2026 DMW Seabased Rules, RA 12021 Sec. 31 Zero Placement Fee,
  MARINA MC DS-2020-02, ISO 9001 Reg. 53Q19771 / UKAS 5965), RA 10173 and GDPR
  data privacy controls, 100% tanker purge, LinkedIn exclusion, and strict
  12-route scope compliance. Use this skill before releases or after editing
  copy, forms, seed data, analytics, or PHP endpoints.
---

# DMW, Maritime & Data Privacy Compliance Auditor

## Goal
Run deterministic, evidence-backed compliance sweeps across the entire application (`src/`, `public/`, and `cpanel-backend/`) to guarantee zero regulatory violations, zero PII exposure, zero prohibited tanker or LinkedIn references, and zero hallucinated facts prior to deployment.

## Prerequisites & Guardrails
- Cross-check all findings strictly against `playbook.md` Sections 1, 3, and 4, plus `.agents/rules/02-cpanel-security-and-privacy.md`, `.agents/rules/03-maritime-compliance.md`, and `.agents/rules/04-anti-hallucination-scope-lock.md`.
- Never waive a compliance failure; halt release packaging until every failed gate is remediated.

## Step-by-Step SOP

### 1. Automated Tanker Purge & LinkedIn Exclusion Sweep
Run case-insensitive recursive grep across `src/`, `public/`, and `cpanel-backend/`:
```bash
grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/
```
- **Pass Condition:** Zero matches (`exit code 1`). Any match is an immediate FAIL.

### 2. Verified Fact Registry Audit
Verify exact verbatim presence (no typos, altered digits, or invented expiry dates) of all statutory identifiers across rendered layouts, `src/data/credentials.json`, and `/legal/`:
- `POEA-043-SB-060221-R-MLC`
- `53Q19771` and `UKAS` `5965` (GlobalGROUP ISO 9001:2015)
- `MARINA MC DS-2020-02`
- `3rd Floor Delgado Building, 637 Bonifacio Drive, Port Area, Manila` (`1018`)
- Landlines: `+632-8-400-1013`, `+632-8-400-6074`, `+632-8-523-0599`
- Mobiles: `+63960-840-7698`, `+63906-358-1761`
- Emails: `manning@seasunshineshipping.com.ph`, `apply@seasunshineshipping.com.ph`, `dpo@seasunshineshipping.com.ph`

### 3. RA 12021 Sec. 31 & 2026 DMW Seabased Rules Verification
- Confirm the **RA 12021 Sec. 31 Zero Placement Fee** notice appears prominently in the global footer, `/seafarers/`, `/seafarers/apply/`, and `/legal/#zero-placement-fee`.
- Confirm zero payment gateways, processing fees, or external recruitment vlogger embeds exist anywhere in `src/`.
- Confirm all video embeds use `youtube-nocookie.com` click-to-load facades for official SSSI in-house media only.

### 4. RA 10173 (Philippine DPA) & EU/UK GDPR Audit
- Inspect every `<form>` in `src/` (`/seafarers/apply/`, B2B RFQ modal, Newsletter signup, `/legal/` DPO Privacy Request):
  - Consent checkbox MUST exist and MUST NOT have the `checked` attribute by default.
  - Checkbox copy MUST link to `/legal/#privacy-policy` and display `dpo@seasunshineshipping.com.ph`.
  - Hidden `website_url` honeypot input MUST be present.
- Inspect every PHP POST endpoint (`rfq.php`, `apply.php`, `newsletter.php`, `privacy-request.php`):
  - Must verify CSRF token (`hash_equals`), enforce IP rate limit (`429`), check honeypot, and reject submissions where `dpa_consent !== 'true'` (`422`).
- Inspect `crew-matrix.php`, `sync_crew_matrix.php`, and `src/data/crew-matrix-seed.json`:
  - Confirm strict 9-field non-PII allowlist (`id`, `rank`, `dept`, `senior`, `vessel`, `exp`, `certs`, `score`, `avail`) and zero `name`, `email`, `phone`, `passport`, `sirb`, or `address` keys.
- Inspect `CookieConsent.astro` / `ConsentBanner.astro` and `AnalyticsHead.astro`:
  - Confirm Google Consent Mode v2 defaults to `denied` and Meta/TikTok/Google Ads remarketing tags do not fire before explicit user opt-in.

### 5. Hard 12-Route Scope Freeze & Anti-Hallucination Check
- List all `.astro` route files under `src/pages/` and confirm **exact count = 12** matching the frozen route map in `AGENTS.md`.
- Scan copy for unverified client names, fake testimonials, invented deployment stats, or hardcoded fake tracking IDs; confirm all pending external assets are tracked in `MISSING_ASSETS.md`.

## Verification Checklist
- [ ] Zero grep hits for tanker terms or LinkedIn across `src/`, `public/`, and `cpanel-backend/`.
- [ ] All statutory license, ISO/UKAS, MARINA, address, phone, and email values match `playbook.md` verbatim.
- [ ] RA 12021 Sec. 31 notice and 2026 DMW in-house media rules verified across all required pages.
- [ ] Every frontend form consent checkbox is unchecked by default and every PHP POST endpoint rejects `dpa_consent !== 'true'`.
- [ ] Zero PII keys appear in `crew-matrix-seed.json` or `/api/crew-matrix.php` output.
- [ ] Exactly 12 routes exist in `src/pages/` and all missing external IDs are cleanly logged in `MISSING_ASSETS.md`.
