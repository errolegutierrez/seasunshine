---
trigger: always_on
---

# Rule 01: Brand & UI Lock (Editorial Off-White + Restrained Crimson)

Every frontend component, layout, and stylesheet in `src/` MUST strictly preserve the locked visual identity established in `reference/prototype.html` and `playbook.md` Section 3.

## 1. Locked Color Palette
Use ONLY these design tokens across Tailwind configuration and CSS:

| Token | Hex Value | Approved Usage |
| :--- | :--- | :--- |
| `offwhite` (Canvas) | `#FAF9F6` | Primary page canvas, subtle input backgrounds, sticky header surface |
| `stone` (Soft Stone) | `#F2F0EC` | Alternating section bands, muted tags, subtle pill surfaces |
| `white` (Pure White) | `#FFFFFF` | Cards, tables, forms, modals, audit panels |
| `hairline` (Borders) | `#E5E2DC` | `1px solid` card borders, table dividers, section rules |
| `ink` (Primary Ink) | `#0F1C26` | Headings, primary labels, ship hull SVG stroke, secondary dark buttons |
| `muted` (Muted Ink) | `#4A5568` | Body copy, descriptions, table details |
| `subtle` (Subtle Meta) | `#64748B` | Monospace micro-labels, metadata, timestamps |
| `sssiRed` (Deep Crimson) | `#A80000` | **Strict accent only:** primary CTAs, eyebrow dots, card top rules (`border-t-2`), active tabs, critical tags |
| `sssiRedHover` | `#850000` | Hover state for primary crimson buttons and links |
| `sssiRedTint` | `#FDF2F2` | Soft alert/badge tint background |
| `sssiRedBorder` | `#F0D4D4` | Soft crimson badge/panel border |
| `emerald` / `emeraldLive` | `#10B981` / `#0F766E` | Verified online indicators, live status pulses, active compliance badges, WhatsApp CTAs |

### Hard Palette Prohibitions
- **NEVER** use `#A80000` (Deep Crimson) as a full-page or full-section background.
- **NEVER** switch the site to a dark-navy theme, glassmorphic dark mode, or generic neon maritime blue palette.
- Maintain crisp editorial contrast between `#FAF9F6` / `#F2F0EC` bands and `#FFFFFF` cards bordered by `#E5E2DC`.

## 2. Locked Typography Stack
Load and apply ONLY these three Google Fonts families:
- **Display (`font-display`):** `Plus Jakarta Sans` (weights `600`, `700`, `800`) — Headings, section titles, KPI numbers, card titles, logo wordmark.
- **Body (`font-sans`):** `Inter` (weights `400`, `500`, `600`, `700`) — Body copy, form inputs, navigation, tables.
- **Data / Regulatory (`font-mono`):** `JetBrains Mono` (weights `500`, `600`, `700`) — License codes (`POEA-043-SB-060221-R-MLC`, `53Q19771`, `5965`), anonymized Crew IDs (`SSSI-BK-104`), KPI labels, eyebrows, and timestamps.

## 3. Verbatim Official Inline SVGs
Extract and reuse the EXACT inline SVG path geometry and coordinates from `reference/prototype.html` inside `src/components/BrandLogos.astro`. NEVER redraw, simplify, recolor, or substitute external raster images for these marks:
1. **Official Sea Sunshine Shipping Inc. Logo** (solid `#A80000` crimson sun + `#0F1C26` right-facing cargo ship hull + 4 rectangular container blocks):
   - **Horizontal Header Mark:** `viewBox="0 0 116 56"` (paired with `Sea Sunshine Shipping Inc.` in `#A80000` `Plus Jakarta Sans`).
   - **Vertical Stacked Footer Mark:** `viewBox="0 0 240 112"` (includes centered crimson wordmark).
   - **Compact Modal Mark:** `viewBox="0 0 116 56"` (`h-7 w-auto`).
   - **Inline SVG Favicon:** `viewBox="0 0 64 64"` (crimson sun + 3 container blocks on `#FAF9F6` rounded square).
2. **GlobalGROUP ISO 9001 + UKAS Management Systems Mark:**
   - Exact `viewBox="0 0 360 250"` frame (`#2C2E4A` border, GlobalGROUP circle with `#F29120` orange block + `globalgroup` / `ISO 9001`, UKAS crown + checkmark + `UKAS MANAGEMENT SYSTEMS` + `5965`, and external bottom caption `REGISTRATION NO. 53Q19771`).

## 4. Layout & Interaction Discipline
- Preserve the sticky off-white header, Three-Tier Compliance & Certification Showcase Footer, Audit Dossier Modal (with 1-click copy + toast), and Geo-Smart Dark Social Crewing Desk widget (`EU / UK / GR` WhatsApp, `China / SG` WeChat QR + Copy ID, isolated `Seafarer Desk` WhatsApp).
- Design all B2C interactions for mobile thumb-zone ergonomics (minimum 44px touch targets, clear chip selectors, zero horizontal overflow).
