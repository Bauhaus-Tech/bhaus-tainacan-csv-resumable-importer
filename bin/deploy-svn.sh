#!/usr/bin/env bash
# Local SVN deploy to WordPress.org — mirrors what the GitHub Actions workflow does.
#
# Credentials: stored in ~/.subversion/auth/ after the first successful run.
# To skip the prompt on subsequent runs, svn caches them automatically there.
# You can also pre-populate them by running once with --username / --password.
#
# Usage:
#   bin/deploy-svn.sh                     # prompts for credentials first time
#   SVN_USERNAME=foo SVN_PASSWORD=bar bin/deploy-svn.sh   # skip prompt

set -euo pipefail

PLUGIN_SLUG="csv-resumable-importer-for-tainacan"
SVN_URL="https://plugins.svn.wordpress.org/${PLUGIN_SLUG}"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
BUILD_DIR="${REPO_ROOT}/build/${PLUGIN_SLUG}"
SVN_DIR="/tmp/svn-${PLUGIN_SLUG}"

# ── credentials ──────────────────────────────────────────────────────────────
# Load from .env.svn if present (never commit that file).
if [[ -f "${REPO_ROOT}/.env.svn" ]]; then
  # shellcheck source=/dev/null
  source "${REPO_ROOT}/.env.svn"
fi

if [[ -z "${SVN_USERNAME:-}" ]]; then
  read -rp "WordPress.org username: " SVN_USERNAME
fi
if [[ -z "${SVN_PASSWORD:-}" ]]; then
  read -rsp "WordPress.org password: " SVN_PASSWORD
  echo
fi

SVN_AUTH=(--username "${SVN_USERNAME}" --password "${SVN_PASSWORD}" --non-interactive --no-auth-cache)
# --no-auth-cache keeps plaintext credentials OUT of ~/.subversion/auth/.
# Remove that flag if you prefer svn to cache them (trades security for convenience).

# ── build distributable ───────────────────────────────────────────────────────
echo ">>> Building distributable plugin..."
bash "${SCRIPT_DIR}/build-zip.sh"

# ── checkout SVN trunk ────────────────────────────────────────────────────────
echo ">>> Checking out SVN trunk (sparse)..."
rm -rf "${SVN_DIR}"
svn checkout --depth immediates "${SVN_AUTH[@]}" "${SVN_URL}" "${SVN_DIR}"
svn update --set-depth infinity "${SVN_AUTH[@]}" "${SVN_DIR}/trunk"
svn update --set-depth infinity "${SVN_AUTH[@]}" "${SVN_DIR}/assets"

# ── sync trunk ───────────────────────────────────────────────────────────────
echo ">>> Syncing trunk..."
rsync -rc --delete --checksum \
  --exclude='.svn' \
  "${BUILD_DIR}/" "${SVN_DIR}/trunk/"

# ── sync assets (.wordpress-org → SVN /assets) ───────────────────────────────
if [[ -d "${REPO_ROOT}/.wordpress-org" ]]; then
  echo ">>> Syncing assets..."
  rsync -rc --delete --checksum \
    --exclude='.svn' \
    "${REPO_ROOT}/.wordpress-org/" "${SVN_DIR}/assets/"
fi

# ── detect version ────────────────────────────────────────────────────────────
PLUGIN_VERSION=$(grep -m1 "^Version:" "${BUILD_DIR}/"*.php | awk '{print $2}' | tr -d '\r')
echo ">>> Plugin version: ${PLUGIN_VERSION}"

# ── svn add/remove ───────────────────────────────────────────────────────────
cd "${SVN_DIR}"
svn status | grep '^?' | awk '{print $2}' | xargs -r svn add
svn status | grep '^!' | awk '{print $2}' | xargs -r svn delete

# ── commit trunk ─────────────────────────────────────────────────────────────
echo ">>> Committing trunk..."
svn commit "${SVN_AUTH[@]}" -m "Update trunk to v${PLUGIN_VERSION}"

# ── create tag if it does not exist ──────────────────────────────────────────
TAG_EXISTS=$(svn ls "${SVN_AUTH[@]}" "${SVN_URL}/tags/${PLUGIN_VERSION}" 2>/dev/null || true)
if [[ -z "${TAG_EXISTS}" ]]; then
  echo ">>> Creating tag ${PLUGIN_VERSION}..."
  svn copy "${SVN_AUTH[@]}" \
    "${SVN_URL}/trunk" \
    "${SVN_URL}/tags/${PLUGIN_VERSION}" \
    -m "Tagging v${PLUGIN_VERSION}"
else
  echo ">>> Tag ${PLUGIN_VERSION} already exists — skipping."
fi

echo ">>> Done. Plugin v${PLUGIN_VERSION} deployed to WordPress.org."
