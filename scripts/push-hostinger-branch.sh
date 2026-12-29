#!/usr/bin/env bash
set -euo pipefail

# Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
# Local Hostinger Branch Deployer
# Builds flat public_html/ tree via scripts/stage-hostinger.sh, updates the `hostinger`
# branch in a temporary git worktree (fast-forward only, never force-push), and pushes to origin.

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

STAGE_DIR="$ROOT_DIR/.release-stage"
WT_DIR="$(mktemp -d)"

cleanup() {
  git worktree remove --force "$WT_DIR" >/dev/null 2>&1 || rm -rf "$WT_DIR"
  rm -rf "$STAGE_DIR"
}
trap cleanup EXIT

bash "$ROOT_DIR/scripts/stage-hostinger.sh" "$STAGE_DIR"

SOURCE_SHA="$(git rev-parse --short HEAD)"

echo "==> Updating hostinger branch from commit ${SOURCE_SHA}"
git fetch origin >/dev/null 2>&1 || true

if git show-ref --verify --quiet refs/remotes/origin/hostinger; then
  git worktree add -B hostinger "$WT_DIR" origin/hostinger
  find "$WT_DIR" -mindepth 1 -maxdepth 1 ! -name '.git' -exec rm -rf {} +
else
  git worktree add --detach "$WT_DIR"
  (
    cd "$WT_DIR"
    git checkout --orphan hostinger
    git rm -rf . >/dev/null 2>&1 || true
    find . -mindepth 1 -maxdepth 1 ! -name '.git' -exec rm -rf {} +
  )
fi

cp -R "$STAGE_DIR"/. "$WT_DIR/"

(
  cd "$WT_DIR"
  git add -A
  if git diff --cached --quiet; then
    echo "    No changes detected for hostinger branch."
  else
    git commit -m "Deploy Hostinger build from main (${SOURCE_SHA})"
    git push origin hostinger
    echo "    DONE: Pushed fast-forward update to origin/hostinger"
  fi
)
