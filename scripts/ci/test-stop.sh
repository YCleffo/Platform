#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${CI:-}" != "true" ]]; then
  echo "This entry point is CI-only; local disposable Docker stacks are disabled." >&2
  exit 2
fi
: "${COMPOSE_PROJECT_NAME:?An isolated Compose project name is required.}"
test "$COMPOSE_PROJECT_NAME" != platform
export COMPOSE_FILE="${COMPOSE_FILE:-compose.yaml:compose.ci.yaml}"


SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/../.." && pwd)"
cd "${ROOT_DIR}"

test_project="$COMPOSE_PROJECT_NAME"

echo "=== Stopping Isolated Test Infrastructure ==="
docker compose --profile test rm --stop --force backend-production-smoke backend-test db-migrate-test postgres-test redis-test mailpit-core-test

test_services=$(docker compose --profile test config --services)
if grep -Fxq seaweedfs-test <<< "$test_services"; then
  docker compose --profile test rm --stop --force seaweedfs-test s3-init-test
  s3_volume="${test_project}_ci_s3_data"
  if docker volume inspect "$s3_volume" >/dev/null 2>&1; then
    test "$(docker volume inspect --format '{{index .Labels "com.docker.compose.project"}}' "$s3_volume")" = "$test_project"
    test "$(docker volume inspect --format '{{index .Labels "com.docker.compose.volume"}}' "$s3_volume")" = ci_s3_data
    docker volume rm "$s3_volume"
  fi
fi

# Remove only explicit test resources; never the runtime volumes.
if docker volume inspect "${test_project}_postgres_test_data" >/dev/null 2>&1; then docker volume rm "${test_project}_postgres_test_data"; fi
if docker volume inspect "${test_project}_redis_test_data" >/dev/null 2>&1; then docker volume rm "${test_project}_redis_test_data"; fi
# The Commercial runtime also joins test_net during shared-session checks.
if docker network inspect "${test_project}_test_net" >/dev/null 2>&1 &&
   [[ "$(docker network inspect --format '{{len .Containers}}' "${test_project}_test_net")" == 0 ]]; then
  docker network rm "${test_project}_test_net"
fi
