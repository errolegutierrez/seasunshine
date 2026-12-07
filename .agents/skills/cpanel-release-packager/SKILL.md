---
name: cpanel-release-packager
description: >-
  Builds the static Astro bundle, merges native PHP 8.1+ backend files from
  cpanel-backend/ (excluding live secrets), lints all PHP files with php -l,
  verifies the 12 locked routes and internal links, generates .cpanel.yml, and
  packages cpanel-release.zip for deployment to cPanel public_html/. Use this
  skill when preparing staging or production release packages.
---

# cPanel Static + PHP Release Packager

## Goal
Produce a verified, drop-in `cpanel-release.zip` archive and `.cpanel.yml` Git deployment descriptor that deploys cleanly into `/home/<cpanel_user>/public_html/` on standard cPanel (Apache/LiteSpeed + PHP 8.1+) with zero broken links, zero PHP syntax errors, and zero leaked secrets.

## Prerequisites & Guardrails
- Confirm `dmw-compliance-auditor` has passed all regulatory, privacy, tanker-purge, and 12-route scope gates BEFORE packaging.
- Never bundle `config.php`, `.env`, `*.log`, `node_modules/`, or `reference/` inside `cpanel-release.zip`.
- Verify `astro.config.mjs` maintains `output: 'static'` with zero SSR adapters.

## Step-by-Step SOP

### 1. Pre-Build Cleanliness & PHP Linting
- Run PHP syntax check across every PHP file in `cpanel-backend/`:
  ```bash
  find cpanel-backend -name "*.php" -print0 | xargs -0 -n1 php -l
  ```
- Confirm zero syntax errors and confirm every `.php` file contains `declare(strict_types=1);`.

### 2. Static Astro Build & Route Verification
- Clean previous `dist/` output and run `npm run build`.
- Verify all 12 canonical directory HTML files exist inside `dist/`:
  1. `dist/index.html`
  2. `dist/principals/index.html`
  3. `dist/principals/crew-matrix/index.html`
  4. `dist/fleet/dry-cargo/index.html`
  5. `dist/fleet/offshore/index.html`
  6. `dist/fleet/cruise-yacht/index.html`
  7. `dist/vetting-and-iso/index.html`
  8. `dist/seafarers/index.html`
  9. `dist/seafarers/apply/index.html`
  10. `dist/insights/index.html`
  11. `dist/about/index.html`
  12. `dist/legal/index.html`
- Verify no extra unintended HTML routes exist in `dist/` and verify internal relative links resolve cleanly.

### 3. Merge Hardened `cpanel-backend/` Into Staging Release Directory
- Create `scripts/build-cpanel-zip.sh` (`chmod +x`) that:
  1. Runs `php -l` on all PHP files under `cpanel-backend/`.
  2. Runs `npm run build`.
  3. Copies `dist/` into a clean staging folder (e.g., `.release-stage/`).
  4. Merges `cpanel-backend/.htaccess`, `cpanel-backend/api/*.php`, and `cpanel-backend/scripts/*.php` into `.release-stage/`.
  5. Explicitly excludes `config.php`, `config.sample.php` (kept outside `public_html` as reference only), `.env*`, `*.log`, `.DS_Store`, and `.gitkeep`.
  6. Creates `cpanel-release.zip` from `.release-stage/` (including dotfiles like `.htaccess`) and removes `.release-stage/`.

### 4. Author `.cpanel.yml` for cPanel Git Version Control Deployment
- Create `.cpanel.yml` at repo root copying built static assets and `cpanel-backend/` API/scripts/`.htaccess` into `DEPLOYPATH=/home/<cpanel_user>/public_html/` (with placeholder comment for `<cpanel_user>`), preserving `0755` directory and `0644` file permissions and excluding secrets.

### 5. Final Release Manifest & Go-Live Checklist
- Inspect `unzip -l cpanel-release.zip` to verify:
  - `.htaccess` is at archive root.
  - All 12 `index.html` files, `sitemap-index.xml`, `robots.txt`, and `api/*.php` files are present.
  - Zero secret files (`config.php`, `.env`) or prohibited assets are included.
- Update `MISSING_ASSETS.md` with any remaining `PLACEHOLDER_CONFIG_*` items requiring server-side input prior to DNS cutover.

## Verification Checklist
- [ ] `php -l` passes on 100% of files under `cpanel-backend/`.
- [ ] `npm run build` succeeds cleanly with `output: 'static'`.
- [ ] Exactly 12 production routes exist in `dist/` and `cpanel-release.zip`.
- [ ] `.htaccess` is included in `cpanel-release.zip`; `config.php` and `.env` are strictly excluded.
- [ ] `.cpanel.yml` and `scripts/build-cpanel-zip.sh` are validated and ready for cPanel deployment.
- [ ] `MISSING_ASSETS.md` accurately lists every remaining production placeholder.
