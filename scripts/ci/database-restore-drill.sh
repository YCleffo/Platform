#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${CI:-}" != true ]]; then
  echo 'The restore drill requires an isolated CI database.' >&2
  exit 2
fi

case "${1:-}" in
  core)
    profile=test
    service=postgres-test
    network_suffix=test_net
    database="${POSTGRES_TEST_DB:-platform_test}"
    test "$database" = platform_test
    export POSTGRES_DB="$database"
    env_args=(--env CORE_DB_HOST="$service" --env POSTGRES_DB --env POSTGRES_USER --env POSTGRES_PASSWORD)
    ;;
  control)
    profile=control-test
    service=control-postgres-test
    network_suffix=control_test_net
    database="${CONTROL_TEST_DB:-platform_commercial_test}"
    test "$database" = platform_commercial_test
    export CONTROL_POSTGRES_DB="$database"
    export CONTROL_POSTGRES_USER="${CONTROL_TEST_USER:?}"
    export CONTROL_POSTGRES_PASSWORD="${CONTROL_TEST_PASSWORD:?}"
    env_args=(--env CONTROL_DB_HOST="$service" --env CONTROL_POSTGRES_DB --env CONTROL_POSTGRES_USER --env CONTROL_POSTGRES_PASSWORD)
    ;;
  *) echo 'Usage: database-restore-drill.sh core|control' >&2; exit 2 ;;
esac

container="$(docker compose --profile "$profile" ps -q "$service")"
test -n "$container"
project="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$container")"
test "$project" = "${COMPOSE_PROJECT_NAME:?}"
test "$(docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}}' "$container")" = "$service"
server_database="$(docker exec "$container" sh -ec 'printf %s "$POSTGRES_DB"')"
test "$server_database" = "$database"

postgres_image="$(docker inspect --format '{{.Config.Image}}' "$container")"
backup_image="platform-backup-drill:${project}"
docker build --build-arg "POSTGRES_IMAGE=$postgres_image" -t "$backup_image" infra/backup
docker run --rm --network "${project}_${network_suffix}" --tmpfs /backups:mode=0700 \
  "${env_args[@]}" --env "APPLICATION_VERSION=${GITHUB_SHA:-ci}" --entrypoint bash "$backup_image" \
  -ec '/opt/backup/backup.sh once --target "$1"; /opt/backup/backup.sh verify; /opt/backup/backup.sh drill' -- "$1"
