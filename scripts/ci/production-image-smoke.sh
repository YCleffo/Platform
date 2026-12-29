#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${CI:-}" != "true" ]]; then
  echo 'This entry point is CI-only and requires isolated test databases.' >&2
  exit 2
fi
export COMPOSE_FILE="${COMPOSE_FILE:-compose.yaml:compose.ci.yaml}"
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
case "${1:-}" in
  core) smoke_profile="test"; smoke_service="backend-production-smoke"; smoke_image="${CORE_SMOKE_IMAGE:-platform-core:ci}" ;;
  commercial) smoke_profile="control-test"; smoke_service="control-production-smoke"; smoke_image="${CONTROL_SMOKE_IMAGE:-platform-control-plane:ci}" ;;
  *) echo 'Usage: production-image-smoke.sh core|commercial' >&2; exit 2 ;;
esac

docker image inspect "$smoke_image" >/dev/null
docker compose --profile "$smoke_profile" run --rm --pull never --no-deps -T -e "SMOKE_PRODUCT=$1" --entrypoint sh "$smoke_service" -se <<'SH'
test "$(id -u)" -ne 0
test ! -e /app/tests
test ! -e /app/.env
test ! -e /app/vendor/bin/phpunit
test -s /usr/local/share/licenses/frankenphp.txt
test -s /usr/src/php.tar.xz
if [ "$SMOKE_PRODUCT" = core ]; then
  test -s /app/YII-LICENSE.txt
  test -s /usr/share/doc/ffmpeg/copyright
  test -s /usr/share/common-licenses/GPL-2
  for tool in ffmpeg ffprobe; do
    "$tool" -hide_banner -L >"/tmp/$tool-license" 2>&1
    grep -Fq 'GNU General Public License' "/tmp/$tool-license"
    grep -Fq 'either version 2' "/tmp/$tool-license"
    grep -Fq 'any later version' "/tmp/$tool-license"
  done
fi
php <<'PHP'
<?php
$vendor = '/app/vendor';
$installed = json_decode(file_get_contents("$vendor/composer/installed.json"), true, 512, JSON_THROW_ON_ERROR);
if (empty($installed['packages']) || !is_array($installed['packages'])) {
    throw new RuntimeException('Missing production Composer inventory.');
}
foreach ($installed['packages'] as $package) {
    $directory = realpath("$vendor/composer/" . $package['install-path']);
    if (!$directory || !str_starts_with($directory, "$vendor/") || empty($package['license']) || empty($package['version'])) {
        throw new RuntimeException('Incomplete Composer metadata for ' . $package['name']);
    }
    foreach (new DirectoryIterator($directory) as $file) {
        if (preg_match('/^(?:licen[cs]e|copying)(?:\.[\w-]+)?$/iD', $file->getFilename())
            && $file->isFile() && $file->isReadable() && $file->getSize() > 0) {
            continue 2;
        }
    }
    throw new RuntimeException('Missing license text for ' . $package['name'] . '@' . $package['version']);
}
echo 'Production Composer licenses PASS: ', count($installed['packages']), PHP_EOL;
PHP
frankenphp run --config /etc/frankenphp/Caddyfile >/tmp/production-http.log 2>&1 &
http_pid=$!
cleanup() {
  kill "$http_pid" 2>/dev/null || true
  wait "$http_pid" 2>/dev/null || true
}
trap cleanup EXIT
for _attempt in $(seq 1 30); do
  if ! kill -0 "$http_pid" 2>/dev/null; then break; fi
  if curl -fsS --max-time 3 "$SMOKE_URL/health/live" >/tmp/live.json \
    && curl -fsS --max-time 3 "$SMOKE_URL/health/ready" >/tmp/ready.json; then
    test "$(cat /tmp/live.json)" = '{"status":"ok"}'
    test "$(cat /tmp/ready.json)" = '{"status":"ok"}'
    echo 'Production HTTP and database schema PASS; workers are verified in the dedicated readiness job.'
    exit 0
  fi
  sleep 1
done
cat /tmp/production-http.log
echo 'Production image failed HTTP boot or database readiness without checkout mounts.' >&2
exit 1
SH
