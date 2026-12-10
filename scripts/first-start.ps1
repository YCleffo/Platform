[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'common.ps1')
Set-Location (Get-PlatformRoot)
Assert-DockerAvailable
& (Join-Path $PSScriptRoot 'init-env.ps1')
$runtimeServices = @(docker compose --profile control config --services)
if ($LASTEXITCODE -ne 0) { throw 'Invalid runtime configuration.' }
docker compose --profile control build backend backend-fast control-plane
if ($LASTEXITCODE -ne 0) { throw 'Runtime image build failed.' }

$infrastructure = @('postgres', 'control-postgres', 'redis', 'mailpit')
$localStorage = $runtimeServices -contains 'seaweedfs'
if ($localStorage) { $infrastructure += 'seaweedfs' }
docker compose --profile control up -d --wait --wait-timeout 120 @infrastructure
if ($LASTEXITCODE -ne 0) { throw 'Infrastructure start failed.' }

docker compose --profile control run --rm --no-deps -T --entrypoint sh backend -ec 'composer install --no-interaction --prefer-dist && composer yii-config-rebuild'
if ($LASTEXITCODE -ne 0) { throw 'Core dependency installation or configuration rebuild failed.' }
if ($localStorage) {
    docker compose run --rm --no-deps -T s3-init
    if ($LASTEXITCODE -ne 0) { throw 'Local S3 initialization failed.' }
}

python scripts/database/migrate.py core
if ($LASTEXITCODE -ne 0) { throw 'Core migration failed.' }
python scripts/database/migrate.py commercial
if ($LASTEXITCODE -ne 0) { throw 'Commercial migration failed.' }
python scripts/database/provision-runtime-roles.py
if ($LASTEXITCODE -ne 0) { throw 'Runtime database role provisioning failed.' }
docker compose --profile control up -d --wait --wait-timeout 120
if ($LASTEXITCODE -ne 0) { throw 'Runtime readiness failed; inspect compose logs.' }
docker compose exec -T backend php yii db:check
if ($LASTEXITCODE -ne 0) { throw 'Core database connection failed.' }
if ($localStorage) {
    docker compose exec -T backend php -r "exit(@file_get_contents('http://127.0.0.1/health/storage') === false ? 1 : 0);"
    if ($LASTEXITCODE -ne 0) { throw 'Core cannot reach the local S3 buckets with its runtime credentials.' }
    docker compose --profile setup rm -f s3-init
    if ($LASTEXITCODE -ne 0) { throw 'Could not remove the stopped S3 initializer.' }
}
Write-Host 'Runtime is ready. Inspect docker compose --profile control ps for service status.'
& (Join-Path $PSScriptRoot 'start-frontend.ps1') -InstallDependencies
