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
# Only unconditional barriers belong here. Conditional financial guards must
# still roll back on this empty database and reject data in FinancialMigrationGuardTest.
declare -A irreversible=(
  [Version20261213000100.php]='Downgrade would discard registered credentials and session provenance.'
  [Version20261213000200.php]='The previous check does not accept valid WebAuthn credentials.'
  [Version20261220000100.php]='Removing session bindings would discard authentication history.'
  [Version20261226000100.php]='Removing fiscal data would discard confirmed receipt history.'
  [Version20261226000200.php]='Removing the checkout choice would discard the original payment request.'
  [Version20261226000300.php]='Removing payment consent and integration credentials would invalidate the financial history.'
  [Version20261226000400.php]='Removing analytics consent records would discard consent history.'
)
# Start at the last reversible release before Commercial passkeys.
cycles=0
refusals=0
for ((i=1; i<${#files[@]}; i++)); do
  [[ "${files[i]}" < Version20261209000100.php ]] && continue
  previous="ControlPlane\\Migrations\\${files[i-1]%.php}"
  current="ControlPlane\\Migrations\\${files[i]%.php}"
  if (( cycles == 0 )); then migrate_to "$previous"; fi
  verify_version "$previous"
  reason=${irreversible[${files[i]}]:-}
  if [[ -z "$reason" ]]; then previous_schema=$(schema_hash); fi
  migrate_to "$current"
  if [[ -n "$reason" ]]; then
    expect_refusal "$reason"
    ((++refusals))
  else
    migrate_to "$previous"
    if [[ "$(schema_hash)" != "$previous_schema" ]]; then
      echo "Downgrade of $current did not restore the schema of $previous" >&2
      exit 1
    fi
  fi
  migrate_to "$current"
  ((++cycles))
done

test "$refusals" -eq "${#irreversible[@]}"
test "$cycles" -gt "$refusals"
ready=$(query "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'commercial' AND table_name = 'outbox_events' AND column_name = 'lock_token')")
test "$ready" = t
versions=$(query 'SELECT count(*) FROM public.doctrine_migration_versions')
test "$versions" -eq "${#files[@]}"
