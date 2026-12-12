#!/usr/bin/env bash
set -euo pipefail

if [[ "${CI:-}" != true || "${CONTROL_TEST_DB:-}" != platform_commercial_test ]]; then
  echo 'Owner-grant regression requires the isolated Commercial CI database.' >&2
  exit 2
fi
export COMPOSE_FILE="${COMPOSE_FILE:-compose.yaml:compose.ci.yaml}"
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

db() {
  docker compose --profile control-test exec -T -e PGPASSWORD="${CONTROL_TEST_PASSWORD:?}" control-postgres-test \
    psql -X -qtA -v ON_ERROR_STOP=1 -h 127.0.0.1 -U "${CONTROL_TEST_USER:?}" -d "${CONTROL_TEST_DB}" "$@"
}

core_id="$(db -c 'SELECT uuidv7()')"
ids="$(db -F ' ' <<'SQL'
WITH personas(kind, status) AS (
  VALUES ('owner', 'active'), ('ordinary', 'active'), ('disabled', 'disabled'), ('revoked', 'active')
), fixtures AS (
  INSERT INTO commercial.control_users (email, email_normalized, status, email_verified_at, password_hash)
  SELECT email, email, status, now(), 'local-owner-grant-fixture' FROM (
    SELECT kind || '-' || uuidv7() || '@operator-grant.test' AS email, status FROM personas
  ) u
  RETURNING id, split_part(email, '-', 1) AS kind
)
SELECT max(id::text) FILTER (WHERE kind='owner'),
       max(id::text) FILTER (WHERE kind='ordinary'),
       max(id::text) FILTER (WHERE kind='disabled'),
       max(id::text) FILTER (WHERE kind='revoked') FROM fixtures;
SQL
)"
read -r owner ordinary disabled revoked <<< "${ids}"
if [[ -z "${owner}" || -z "${ordinary}" || -z "${disabled}" || -z "${revoked}" ]]; then
  echo 'Could not create the four controlled Commercial grant fixtures.' >&2
  exit 1
fi

db -c "INSERT INTO commercial.privacy_operators (control_user_id, authorization_reference) VALUES ('${owner}', 'urn:test:independent-privacy');"
db -c "INSERT INTO commercial.catalog_operators (control_user_id, authorization_reference, revoked_at) VALUES ('${revoked}', 'urn:test:revoked', now());"

grant_owner() {
  db -v control_user_id="$1" -v core_account_id="${core_id}" < scripts/operations/grant-commercial-owner.sql
}

expect_denied() {
  local result
  if result="$(grant_owner "$1" 2>&1)" || ! grep -Fq -- "$2" <<< "${result}"; then
    printf 'Expected Commercial owner grant to fail with %s\n%s\n' "$2" "${result}" >&2
    exit 1
  fi
}

grant_owner "${owner}"
grant_owner "${owner}"
expect_denied "${disabled}" 'An active, verified Commercial user with credentials is required.'
expect_denied "${revoked}" 'A Commercial operator grant was revoked.'

if [[ "$(db <<SQL
SELECT
    (SELECT count(*) FROM commercial.catalog_operators
     WHERE control_user_id = '${owner}' AND revoked_at IS NULL AND authorization_reference = 'urn:platform:core-owner:${core_id}') = 1
AND (SELECT count(*) FROM commercial.privacy_operators
     WHERE control_user_id = '${owner}' AND authorization_reference = 'urn:test:independent-privacy') = 1
AND (SELECT count(*) FROM commercial.financial_operators
     WHERE control_user_id = '${owner}' AND revoked_at IS NULL AND authorization_reference = 'urn:platform:core-owner:${core_id}') = 1
AND (SELECT count(*) FROM commercial.audit_events
     WHERE action='operator.platform_owner_authorized' AND resource_id = '${owner}'
       AND metadata = '{}'::jsonb) = 1
AND NOT EXISTS (SELECT 1 FROM commercial.catalog_operators WHERE control_user_id IN ('${ordinary}', '${disabled}', '${revoked}') AND revoked_at IS NULL)
AND NOT EXISTS (SELECT 1 FROM commercial.privacy_operators WHERE control_user_id IN ('${ordinary}', '${disabled}', '${revoked}'))
AND NOT EXISTS (SELECT 1 FROM commercial.financial_operators WHERE control_user_id IN ('${ordinary}', '${disabled}', '${revoked}'))
AND NOT EXISTS (SELECT 1 FROM commercial.audit_events WHERE action='operator.platform_owner_authorized' AND resource_id IN ('${ordinary}', '${disabled}', '${revoked}'));
SQL
)" != t ]]; then
  echo 'Commercial owner grant did not preserve the expected authorization and audit state.' >&2
  exit 1
fi

db <<SQL
DELETE FROM commercial.financial_operators WHERE control_user_id = '${owner}';
DELETE FROM commercial.privacy_operators WHERE control_user_id = '${owner}';
DELETE FROM commercial.catalog_operators WHERE control_user_id IN ('${owner}', '${revoked}');
DELETE FROM commercial.control_users WHERE id IN ('${owner}', '${ordinary}', '${disabled}', '${revoked}');
SQL
echo 'Commercial owner grant, repeat, existing authority and denied states passed.'
