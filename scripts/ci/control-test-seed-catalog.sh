#!/usr/bin/env bash
set -Eeuo pipefail

[[ "${CI:-}" == "true" ]] || { echo 'This entry point is CI-only.' >&2; exit 2; }
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
COMPOSE_PROFILES=control-test E2E_ALLOW_MUTATIONS=1 exec node scripts/dev/run-demo-fixture.mjs catalog
