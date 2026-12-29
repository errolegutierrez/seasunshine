# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Stack

Existing codebase: Astro (`output: 'static'`) + Tailwind CSS + vanilla JS compiled to static HTML in `dist/`; native PHP 8.1+ endpoints in `cpanel-backend/api/`; cPanel/Apache/LiteSpeed hosting. No Node SSR, SPA frameworks, CMS, paid form SaaS, logins or payment gateways (see AGENTS.md).

## Users

- **Primary: ship principals and crewing managers** (Greece, Singapore, UK, Europe, China) evaluating a Philippine manning agency for dry cargo and car carriers (Wave 1), offshore drilling and oil rigs (Wave 2), and cruise ships and private yachts (Wave 3). They are doing vetting diligence: they need audit evidence, anonymized crew availability, and a fast way to open a conversation. They prefer WhatsApp/WeChat.
- **Secondary: Filipino seafarers** applying to the standby pool, mostly on mobile and often on budget phones, who need a 2-minute application with zero placement fee (RA 12021 Sec. 31).

Confirmed by the user: principals come first on the homepage; seafarers are a clear, compact second path.

## Product Purpose

The production web platform for Sea Sunshine Shipping, Inc. (SSSI), `seasunshineshipping.com.ph`. It is a dual-engine visibility and conversion system: it earns principal trust and inbound RFQ/WhatsApp/WeChat inquiries, and it feeds a zero-friction seafarer standby-pool application into a CRM. Business north star: grow annual net manning fees from US$500,000 to US$3,000,000 by December 2027 through organic search authority, Core Web Vitals and verified regulatory trust.

## Positioning

A 21+ year Manila manning agency whose claims are anchored in verifiable regulatory facts (ISO 9001 certification, UKAS accreditation, DMW/POEA license, 2026 DMW 150-day provisional accreditation fast-track), with a live anonymized standby crew matrix. A neighbouring agency could not truthfully copy the registry numbers or the matrix.

## Operating Context

- 12 public routes are frozen: `/`, `/principals/`, `/principals/crew-matrix/`, `/fleet/dry-cargo/`, `/fleet/offshore/`, `/fleet/cruise-yacht/`, `/vetting-and-iso/`, `/seafarers/`, `/seafarers/apply/`, `/insights/`, `/about/`, `/legal/`. Phase 2 adds `/mission-control/` (authenticated staff portal) and `/shortlist/` (72-hour tokenized zero-PII principal room), both `noindex`.
- Sole sources of truth: `playbook.md` (including its Verified Fact Registry), `reference/prototype.html`, and user-supplied JSON in `src/data/`.
- Secrets, CV uploads and logs live outside `public_html/`.
- Principal conversion is chat-first: WhatsApp and WeChat are the primary actions, with the anonymized dossier as supporting proof. Confirmed by the user.

## Capabilities and Constraints

- Verified registry values: ISO 9001:2015 registration `53Q19771` (GlobalGROUP), UKAS Management Systems `5965`, POEA license `POEA-043-SB-060221-R-MLC`. Never invent registration numbers, officer or staff names, clients, testimonials or metrics.
- Compliance: 100% tanker purge (no tanker content anywhere); unchecked-by-default RA 10173 consent; GDPR consent-gated analytics; RA 12021 Sec. 31 zero placement fee; no LinkedIn scripts; no third-party vlogger embeds (in-house media only); zero-PII public matrix.
- Missing assets get an `<!-- TODO: ... -->` or `PLACEHOLDER_CONFIG_*` key and an entry in `MISSING_ASSETS.md`, flagged to the user.
- Undecided: whether unverified service-level claims on the homepage (e.g. reply times, join-within-N-days) are backed by the registry. They need checking against `playbook.md`.

## Brand Commitments

Locked by AGENTS.md: Editorial Off-White plus Restrained Crimson, the inline SVG marks and component behaviors in `reference/prototype.html`, and the typefaces named in the playbook registry (Plus Jakarta Sans, Inter, JetBrains Mono).

## Evidence on Hand

- Registry values above; `src/data/credentials.json`, `src/data/crew-matrix-seed.json` (24 anonymized entries), `src/data/insights-posts.json` (6 briefs).
- The user reports that own photography exists and can be supplied, and that a GlobalGROUP ISO certificate scan exists. Neither file is in the repo yet (`public/images/` holds only a six-over-eight logo). Until supplied, use TODO placeholders and log them in `MISSING_ASSETS.md`; do not fabricate.
- Not on hand: client names, testimonials, case studies, PSC detention statistics, in-house videos (not confirmed).

## Product Principles

1. Verifiable beats persuasive: every trust claim traces to the Verified Fact Registry.
2. Principals first, seafarers one clear tap away.
3. Show real inventory (the anonymized matrix) and real audit evidence before any adjective.
4. Mobile-first, lightweight and consent-respecting, for budget phones and low bandwidth.
5. Scope is frozen: serve the 12 routes well instead of adding more.

## Accessibility & Inclusion

No formal standard was specified. Working baseline: WCAG AA contrast, 44px touch targets, keyboard and screen-reader support (the site already ships a skip link and aria-live regions). Seafarer flows should stay usable on low-end Android phones.
