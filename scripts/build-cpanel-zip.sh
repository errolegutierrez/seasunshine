#!/usr/bin/env bash
set -euo pipefail

# Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
# cPanel Static + Native PHP 8.1+ Release Packager (Phase 1 + Phase 2 Mission Control)
# Builds dist/, lints all PHP files, enforces compliance & noindex gates, merges cpanel-backend/
# (strictly excluding live secrets), and packages cpanel-release.zip for public_html/.

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

STAGE_DIR="$ROOT_DIR/.release-stage"
ZIP_FILE="$ROOT_DIR/cpanel-release.zip"

echo "==> [1/7] Linting all PHP 8.1+ files in cpanel-backend/"
while IFS= read -r -d '' php_file; do
  php -l "$php_file" >/dev/null
done < <(find cpanel-backend -type f -name "*.php" -print0)
echo "    PASS: All PHP files passed php -l"

echo "==> [2/7] Running prohibited terms compliance sweep"
if grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/ >/dev/null 2>&1; then
  echo "    FAIL: Prohibited term detected in source files!" >&2
  grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/ >&2
  exit 1
fi
echo "    PASS: 0 prohibited terms found"

echo "==> [3/7] Verifying robots.txt & Mission Control .htaccess gates"
grep -q "Disallow: /mission-control/" public/robots.txt
grep -q "Disallow: /shortlist/" public/robots.txt
grep -q "Disallow: /principal-portal/" public/robots.txt
grep -q "noindex, nofollow" cpanel-backend/mission-control/.htaccess
grep -q "noindex, nofollow" cpanel-backend/shortlist/.htaccess
grep -q "noindex, nofollow" cpanel-backend/principal-portal/.htaccess
echo "    PASS: robots.txt and noindex .htaccess rules verified"

echo "==> [4/7] Building static Astro bundle (output: static)"
rm -rf dist "$STAGE_DIR" "$ZIP_FILE"
npm run build

echo "==> [5/7] Verifying strict 12-route scope freeze in dist/"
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

echo "==> [6/7] Staging static bundle + Phase 1 & 2 PHP backend (excluding secrets)"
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

# Normalize cPanel file/directory permissions
find "$STAGE_DIR" -type d -exec chmod 755 {} +
find "$STAGE_DIR" -type f -exec chmod 644 {} +

echo "==> [7/7] Packaging cpanel-release.zip"
(
  cd "$STAGE_DIR"
  zip -rq "$ZIP_FILE" . -x "*.DS_Store"
)
rm -rf "$STAGE_DIR"

ZIP_SIZE="$(du -h "$ZIP_FILE" | cut -f1)"
echo "    DONE: Created $ZIP_FILE ($ZIP_SIZE)"
