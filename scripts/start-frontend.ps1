[CmdletBinding()]
param([switch]$InstallDependencies)

$ErrorActionPreference = 'Stop'
$frontend = Join-Path (Split-Path $PSScriptRoot -Parent) 'apps/frontend'
$vite = Join-Path $frontend 'node_modules/vite/bin/vite.js'
$url = 'http://127.0.0.1:5173'

function Test-PlatformFrontend {
    try {
        $response = Invoke-WebRequest -UseBasicParsing -Uri "$url/__dev/components" -TimeoutSec 2
        return $response.StatusCode -eq 200 -and
            $response.Content.Contains('/@vite/client') -and
            $response.Content.Contains('/theme-init.js')
    } catch {
        return $false
    }
}

if (Test-PlatformFrontend) {
    Write-Host "Platform is already running at $url."
    return
}
if (Get-NetTCPConnection -LocalPort 5173 -State Listen -ErrorAction SilentlyContinue) {
    throw 'Port 5173 is occupied by a different service.'
}
if ($InstallDependencies -and -not (Test-Path -LiteralPath $vite -PathType Leaf)) {
    & npm.cmd --prefix $frontend ci
    if ($LASTEXITCODE -ne 0) { throw 'Frontend dependency installation failed.' }
}
if (-not (Test-Path -LiteralPath $vite -PathType Leaf)) {
    throw 'Run scripts/start-frontend.ps1 -InstallDependencies to install the frontend dependencies.'
}

$node = (Get-Command node.exe -ErrorAction Stop).Source
$logDirectory = [System.IO.Path]::GetTempPath()
$outputLog = Join-Path $logDirectory 'platform-vite-5173.out.log'
$errorLog = Join-Path $logDirectory 'platform-vite-5173.err.log'
$process = Start-Process -FilePath $node -WorkingDirectory $frontend -WindowStyle Hidden -PassThru `
    -ArgumentList @('node_modules/vite/bin/vite.js', '--host', '127.0.0.1', '--port', '5173', '--strictPort') `
    -RedirectStandardOutput $outputLog -RedirectStandardError $errorLog

$deadline = (Get-Date).AddSeconds(15)
do {
    if (Test-PlatformFrontend) {
        Write-Host "Platform is running at $url."
        return
    }
    if ($process.HasExited) { break }
    Start-Sleep -Milliseconds 250
} while ((Get-Date) -lt $deadline)
throw "Vite did not become ready at $url. See $errorLog and $outputLog."
