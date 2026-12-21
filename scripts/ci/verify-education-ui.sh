#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${CI:-}" != "true" ]]; then
  echo "This entry point is CI-only; run the fixture matrix against a local test preview instead." >&2
  exit 2
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FRONTEND_DIR="$(cd "${SCRIPT_DIR}/../../apps/frontend" && pwd)"
cd "${FRONTEND_DIR}"

export VITE_EDUCATION_ENABLED=1
export VITE_CORE_PROXY_TARGET=http://127.0.0.1:1
export VITE_COMMERCIAL_PROXY_TARGET=http://127.0.0.1:1
export BASE_URL=http://127.0.0.1:4176
export PLATFORM_VERIFY_OUTPUT=screenshots/education-ui
mkdir -p "${PLATFORM_VERIFY_OUTPUT}"
suite_dist="$(mktemp -d)"
preview_pid=''

finish() {
  status=$?
  if [[ -n "${preview_pid}" ]]; then
    kill "${preview_pid}" 2>/dev/null || true
    wait "${preview_pid}" 2>/dev/null || true
  fi
  rm -rf -- "${suite_dist}"
  exit "${status}"
}
trap finish EXIT
node node_modules/vite/bin/vite.js build --mode test --outDir "${suite_dist}"
node node_modules/vite/bin/vite.js preview --mode test --outDir "${suite_dist}" --host 127.0.0.1 --port 4176 --strictPort >"${PLATFORM_VERIFY_OUTPUT}/vite.log" 2>&1 &
preview_pid=$!
for _attempt in $(seq 1 60); do
  if curl -fsS "${BASE_URL}/education/login" >/dev/null; then break; fi
  sleep 1
done
curl -fsS "${BASE_URL}/education/login" >/dev/null
node scripts/verify-typography.mjs --education-only
