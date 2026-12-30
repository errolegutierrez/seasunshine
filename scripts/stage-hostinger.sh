#!/usr/bin/env bash
set -euo pipefail

# Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
# Reusable Flat-Webroot Staging Builder for Hostinger / cPanel Git Deployment
# Lints all PHP files, runs compliance & noindex sweeps, builds Astro static dist/,
# verifies the 12 locked routes, and assembles the exact public_html/ tree into STAGE_DIR.

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

ARG_STAGE="${1:-.release-stage}"
if [[ "$ARG_STAGE" = /* ]]; then
  STAGE_DIR="$ARG_STAGE"
else
  STAGE_DIR="$ROOT_DIR/$ARG_STAGE"
fi

echo "==> [1/6] Linting all PHP 8.1+ files in cpanel-backend/"
while IFS= read -r -d '' php_file; do
  php -l "$php_file" >/dev/null
done < <(find cpanel-backend -type f -name "*.php" -print0)
echo "    PASS: All PHP files passed php -l"

echo "==> [2/6] Running prohibited terms compliance sweep"
if grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/ >/dev/null 2>&1; then
  echo "    FAIL: Prohibited term detected in source files!" >&2
  grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/ >&2
  exit 1
fi
echo "    PASS: 0 prohibited terms found"

echo "==> [3/6] Verifying robots.txt & Mission Control .htaccess gates"
grep -q "Disallow: /mission-control/" public/robots.txt
grep -q "Disallow: /shortlist/" public/robots.txt
grep -q "Disallow: /principal-portal/" public/robots.txt
grep -q "noindex, nofollow" cpanel-backend/mission-control/.htaccess
grep -q "noindex, nofollow" cpanel-backend/shortlist/.htaccess
grep -q "noindex, nofollow" cpanel-backend/principal-portal/.htaccess
echo "    PASS: robots.txt and noindex .htaccess rules verified"

echo "==> [4/6] Building static Astro bundle (output: static)"
rm -rf dist "$STAGE_DIR"
npm run build

echo "==> [5/6] Verifying strict 12-route scope freeze in dist/"
EXPECTED_ROUTES=(
  "dist/index.html"
  "dist/principals/index.html"
  "dist/principals/crew-matrix/index.html"
  "dist/fleet/dry-cargo/index.html"
  "dist/fleet/offshore/index.html"
  "dist/fleet/cruise-yacht/index.html"
  "dist/vetting-and-iso/index.html"
  "dist/seafarers/index.html"
  "dist/seafarers/apply/index.html"
  "dist/insights/index.html"
  "dist/about/index.html"
  "dist/legal/index.html"
)
HTML_COUNT="$(find dist -type f -name "*.html" | wc -l | tr -d ' ')"
if [ "$HTML_COUNT" -ne 12 ]; then
  echo "    FAIL: Expected exactly 12 built HTML routes, found $HTML_COUNT" >&2
  exit 1
fi
for route in "${EXPECTED_ROUTES[@]}"; do
  if [ ! -f "$route" ]; then
    echo "    FAIL: Missing required route $route" >&2
    exit 1
  fi
done
echo "    PASS: All 12 canonical public routes verified"

echo "==> [6/6] Assembling flat webroot into $STAGE_DIR (excluding secrets & source)"
mkdir -p "$STAGE_DIR/api" "$STAGE_DIR/scripts" "$STAGE_DIR/database" "$STAGE_DIR/mission-control" "$STAGE_DIR/shortlist" "$STAGE_DIR/principal-portal"
cp -R dist/. "$STAGE_DIR/"
cp cpanel-backend/.htaccess "$STAGE_DIR/.htaccess"
cp cpanel-backend/api/*.php "$STAGE_DIR/api/"
cp cpanel-backend/scripts/*.php "$STAGE_DIR/scripts/"
cp cpanel-backend/database/schema.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/migration_principal_onboarding.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/migration_cms_audience_all.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/migration_cms_blog_engine.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/seed_admin.php "$STAGE_DIR/database/"
cp cpanel-backend/database/.htaccess "$STAGE_DIR/database/.htaccess"
cp -R cpanel-backend/mission-control/. "$STAGE_DIR/mission-control/"
cp -R cpanel-backend/shortlist/. "$STAGE_DIR/shortlist/"
cp -R cpanel-backend/principal-portal/. "$STAGE_DIR/principal-portal/"

# Remove any accidental artifacts, hidden junk, or secret files
find "$STAGE_DIR" -name ".DS_Store" -delete
find "$STAGE_DIR" -name ".gitkeep" -delete
rm -f "$STAGE_DIR/config.php" "$STAGE_DIR/config.sample.php" "$STAGE_DIR/.env" "$STAGE_DIR/.env.example"

# Normalize webroot permissions
find "$STAGE_DIR" -type d -exec chmod 755 {} +
find "$STAGE_DIR" -type f -exec chmod 644 {} +

# Post-stage safety verification
if [ ! -f "$STAGE_DIR/.htaccess" ]; then
  echo "    FAIL: Missing root .htaccess in $STAGE_DIR" >&2
  exit 1
fi
for forbidden in config.php config.sample.php .env .env.example reference; do
  if [ -e "$STAGE_DIR/$forbidden" ]; then
    echo "    FAIL: Forbidden item leaked into webroot stage: $forbidden" >&2
    exit 1
  fi
done

echo "    DONE: Flat webroot staged cleanly at $STAGE_DIR"
