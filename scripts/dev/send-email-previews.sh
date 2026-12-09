#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

exec node scripts/dev/run-demo-fixture.mjs previews
