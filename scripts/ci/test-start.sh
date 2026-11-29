#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${CI:-}" != "true" ]]; then
  echo "This entry point is CI-only; local disposable Docker stacks are disabled." >&2
  exit 2
fi
: "${COMPOSE_PROJECT_NAME:?An isolated Compose project name is required.}"
test "$COMPOSE_PROJECT_NAME" != platform
export COMPOSE_FILE="${COMPOSE_FILE:-compose.yaml:compose.ci.yaml}"
if [[ -n "${COMPOSE_ENV_FILES:-}" && -f "${COMPOSE_ENV_FILES}" ]]; then
  set -a
  source "${COMPOSE_ENV_FILES}"
  set +a
fi


SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/../.." && pwd)"
cd "${ROOT_DIR}"

# The checkout is bind-mounted: match its owner instead of making it world-writable.
export CI_USER_ID="$(id -u)"
export CI_GROUP_ID="$(id -g)"
mkdir -p apps/backend/runtime apps/backend/tests/Support/_generated apps/backend/tests/_output/phpunit-cache

echo "=== Starting Isolated Test Infrastructure ==="
docker compose --profile test up -d --wait postgres-test redis-test

echo "Applying migrations to platform_test..."
docker compose --profile test run --rm db-migrate-test 2>&1 | tee apps/backend/tests/_output/migrations.log

echo "Starting backend-test..."
# The S3 initializer also uses this exact image and cannot pull it from a registry.
docker compose --profile test build backend-test
docker compose --profile test up -d --wait backend-test

echo "Generating Codeception actors from the checked-out suite configuration..."
docker compose --profile test exec -T backend-test sh -ec '
  test -w tests/Support/_generated
  test -w tests/_output/phpunit-cache
  for actor in tests/Support/_generated/*Actions.php; do
    if [ -e "$actor" ]; then test -w "$actor"; fi
  done
'
docker compose --profile test exec -T backend-test vendor/bin/codecept build

echo "Test infrastructure is ready."
