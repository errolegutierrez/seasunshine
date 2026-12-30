#!/usr/bin/env bash
set -euo pipefail

# Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
# Standalone Mission Control Subdomain Packager (mc.seasunshineshipping.com.ph)
# Lints all PHP files, runs compliance & noindex checks, bundles mission-control/ +
# shared _core/ (_bootstrap.php, _crypto.php) + database/ into mc-release.zip (zero secrets).

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

STAGE_DIR="$ROOT_DIR/.mc-stage"
ZIP_FILE="$ROOT_DIR/mc-release.zip"

echo "==> [1/5] Linting all PHP 8.1+ files in cpanel-backend/"
while IFS= read -r -d '' php_file; do
  php -l "$php_file" >/dev/null
done < <(find cpanel-backend -type f -name "*.php" -print0)
echo "    PASS: All PHP files passed php -l"

echo "==> [2/5] Running prohibited terms compliance sweep"
if grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/ >/dev/null 2>&1; then
  echo "    FAIL: Prohibited term detected in source files!" >&2
  grep -rnEi "tanker|pumpman|oil/chem|vlcc|linkedin|licdn" src/ public/ cpanel-backend/ >&2
  exit 1
fi
echo "    PASS: 0 prohibited terms found"

echo "==> [3/5] Verifying Mission Control .htaccess security gates"
grep -q "noindex, nofollow" cpanel-backend/mission-control/.htaccess
grep -q "_core" cpanel-backend/mission-control/.htaccess
grep -q "database" cpanel-backend/mission-control/.htaccess
echo "    PASS: noindex, _core, and database denial rules verified"

echo "==> [4/5] Staging standalone Mission Control bundle into $STAGE_DIR"
rm -rf "$STAGE_DIR" "$ZIP_FILE"
mkdir -p "$STAGE_DIR/_core" "$STAGE_DIR/database"

cp -R cpanel-backend/mission-control/. "$STAGE_DIR/"
cp cpanel-backend/api/_bootstrap.php "$STAGE_DIR/_core/_bootstrap.php"
cp cpanel-backend/api/_crypto.php "$STAGE_DIR/_core/_crypto.php"
cat <<'EOF' > "$STAGE_DIR/_core/.htaccess"
Options -Indexes
<IfModule mod_authz_core.c>
  Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
  Order allow,deny
  Deny from all
</IfModule>
EOF

cp cpanel-backend/database/schema.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/migration_principal_onboarding.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/migration_cms_audience_all.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/migration_cms_blog_engine.sql "$STAGE_DIR/database/"
cp cpanel-backend/database/seed_admin.php "$STAGE_DIR/database/"
cp cpanel-backend/database/.htaccess "$STAGE_DIR/database/.htaccess"

# Strip accidental junk or secrets
find "$STAGE_DIR" -name ".DS_Store" -delete
find "$STAGE_DIR" -name ".gitkeep" -delete
rm -f "$STAGE_DIR/config.php" "$STAGE_DIR/config.sample.php" "$STAGE_DIR/.env" "$STAGE_DIR/.env.example"

# Normalize webroot permissions
find "$STAGE_DIR" -type d -exec chmod 755 {} +
find "$STAGE_DIR" -type f -exec chmod 644 {} +

echo "==> [5/5] Packaging mc-release.zip"
(
  cd "$STAGE_DIR"
  zip -rq "$ZIP_FILE" . -x "*.DS_Store"
)
rm -rf "$STAGE_DIR"

ZIP_SIZE="$(du -h "$ZIP_FILE" | cut -f1)"
echo "    DONE: Created $ZIP_FILE ($ZIP_SIZE)"
