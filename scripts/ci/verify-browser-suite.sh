#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${CI:-}" != "true" ]]; then
  echo "This entry point is CI-only; local browser verification is disabled." >&2
  exit 2
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FRONTEND_DIR="$(cd "${SCRIPT_DIR}/../../apps/frontend" && pwd)"
cd "${FRONTEND_DIR}"

BASE_URL="${BASE_URL:-http://127.0.0.1:4174}"
FRONTEND09_PROFILE=frontend
export BASE_URL FRONTEND09_PROFILE

mkdir -p screenshots
suite_dist="$(mktemp -d)"
preview_pid=''

finish() {
  status=$?
  cp /tmp/vite-verify.log screenshots/vite-verify.log 2>/dev/null || true
  if [[ -n "${preview_pid}" ]]; then
    kill "${preview_pid}" 2>/dev/null || true
    wait "${preview_pid}" 2>/dev/null || true
  fi
  rm -rf -- "${suite_dist}"
  exit "${status}"
}
trap finish EXIT
node node_modules/vite/bin/vite.js build --mode test --outDir "${suite_dist}"
node ../../scripts/ci/frontend09-artifacts.mjs bind-build frontend screenshots "${suite_dist}"
node node_modules/vite/bin/vite.js preview --mode test --outDir "${suite_dist}" --host 127.0.0.1 --port 4174 --strictPort > /tmp/vite-verify.log 2>&1 &
preview_pid=$!

for _attempt in $(seq 1 60); do
  if curl -fsS "${BASE_URL}/settings" >/dev/null; then break; fi
  sleep 1
done
curl -fsS "${BASE_URL}/settings" >/dev/null

node ../../scripts/ci/frontend09-artifacts.mjs route-audit frontend
node ../../scripts/ci/run-verify-suite.mjs
node ../../scripts/ci/frontend09-artifacts.mjs seal frontend
