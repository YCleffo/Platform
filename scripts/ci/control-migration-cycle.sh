#!/usr/bin/env bash
set -euo pipefail

if [[ "${CI:-}" != true || "${CONTROL_TEST_DB:-}" != platform_commercial_test ||
      -z "${CONTROL_TEST_PASSWORD:-}" || -z "${CONTROL_TEST_USER:-}" ]]; then
  echo 'Commercial migration cycles require the isolated CI database.' >&2
  exit 2
fi
export COMPOSE_FILE="${COMPOSE_FILE:-compose.yaml:compose.ci.yaml}"
console=(docker compose --profile control-test run --rm control-plane-test php bin/console)
postgres=(docker compose --profile control-test exec -T control-postgres-test)

query() {
  "${postgres[@]}" psql -X -v ON_ERROR_STOP=1 -U "$CONTROL_TEST_USER" -d "$CONTROL_TEST_DB" -tA -c "$1"
}

schema_hash() {
  # PostgreSQL 18 generates new \restrict and \unrestrict keys for each dump.
  "${postgres[@]}" pg_dump -U "$CONTROL_TEST_USER" -d "$CONTROL_TEST_DB" --schema-only |
    sed -E '/^\\(un)?restrict /d' | sha256sum
}

verify_version() {
  local current
  current=$(query 'SELECT version FROM public.doctrine_migration_versions ORDER BY version DESC LIMIT 1')
  test "$current" = "$1"
}

migrate_to() {
  "${console[@]}" doctrine:migrations:migrate "$1" --no-interaction
  verify_version "$1"
}

expect_refusal() {
  local before after output
  before=$(schema_hash)
  if output=$("${console[@]}" doctrine:migrations:migrate "$previous" --no-interaction 2>&1); then
    echo "Unexpected downgrade of $current" >&2
    exit 1
  fi
  if ! grep -Fq -- "$1" <<< "$output"; then
    echo "Unexpected rollback failure for $current" >&2
    exit 1
  fi
  verify_version "$current"
  after=$(schema_hash)
  test "$after" = "$before"
  echo "Confirmed refusal and unchanged schema for $current"
}

"${console[@]}" control:test:reset
mapfile -t files < <(find apps/control-plane/migrations -maxdepth 1 -name 'Version*.php' -printf '%f\n' | sort)
# Start at the last reversible release before Commercial passkeys.
cycles=0
refusals=0
for ((i=1; i<${#files[@]}; i++)); do
  [[ "${files[i]}" < Version20261209000100.php ]] && continue
  previous="ControlPlane\\Migrations\\${files[i-1]%.php}"
  current="ControlPlane\\Migrations\\${files[i]%.php}"
  if (( cycles == 0 )); then migrate_to "$previous"; fi
  verify_version "$previous"
  migrate_to "$current"
  case "${files[i]}" in
    Version20261213000100.php)
      expect_refusal 'Downgrade would discard registered credentials and session provenance.'
      ((++refusals))
      ;;
    Version20261213000200.php)
      expect_refusal 'The previous check does not accept valid WebAuthn credentials.'
      ((++refusals))
      ;;
    Version20261220000100.php)
      expect_refusal 'Removing session bindings would discard authentication history.'
      ((++refusals))
      ;;
    *)
      migrate_to "$previous"
      ;;
  esac
  migrate_to "$current"
  ((++cycles))
done

test "$refusals" -eq 3
test "$cycles" -gt "$refusals"
ready=$(query "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'commercial' AND table_name = 'outbox_events' AND column_name = 'lock_token')")
test "$ready" = t
versions=$(query 'SELECT count(*) FROM public.doctrine_migration_versions')
test "$versions" -eq "${#files[@]}"
