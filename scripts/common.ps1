Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"
$PSNativeCommandUseErrorActionPreference = $false

# -----------------------------------------------------------------------------
# Shared helpers for local Platform development scripts.
#
# IMPORTANT:
#   - .env is the single source of local configuration.
#   - Database/user names are NOT hardcoded in individual scripts.
#   - docker compose is always executed from the repository root.
# -----------------------------------------------------------------------------

function Get-PlatformRoot {
    return (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
}

function Assert-DockerAvailable {
    if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
        throw "Docker CLI was not found. Install/start Docker Desktop first."
    }

    docker info *> $null
    if ($LASTEXITCODE -ne 0) {
        throw "Docker daemon is not available. Start Docker Desktop and retry."
    }
}

function Ensure-PlatformEnv {
    param(
        [Parameter(Mandatory = $true)]
        [string]$Root
    )

    $envFile = Join-Path $Root ".env"
    $exampleFile = Join-Path $Root ".env.example"

    if (-not (Test-Path -LiteralPath $envFile)) {
        if (-not (Test-Path -LiteralPath $exampleFile)) {
            throw ".env does not exist and .env.example was not found: $exampleFile"
        }
        & (Join-Path $PSScriptRoot 'init-env.ps1')
    }

    return $envFile
}

function Import-PlatformEnv {
    param(
        [Parameter(Mandatory = $true)]
        [string]$Path
    )

    if (-not (Test-Path -LiteralPath $Path)) {
        throw ".env file not found: $Path"
    }

    $config = @{}

    foreach ($rawLine in Get-Content -LiteralPath $Path) {
        $line = $rawLine.Trim()

        # Empty lines and full-line comments are ignored.
        if ([string]::IsNullOrWhiteSpace($line) -or $line.StartsWith("#")) {
            continue
        }

        $separatorIndex = $line.IndexOf("=")
        if ($separatorIndex -lt 1) {
            continue
        }

        $name = $line.Substring(0, $separatorIndex).Trim()
        $value = $line.Substring($separatorIndex + 1).Trim()

        # Support optional single or double quotes around a value.
        if ($value.Length -ge 2) {
            $first = $value.Substring(0, 1)
            $last = $value.Substring($value.Length - 1, 1)

            if (($first -eq '"' -and $last -eq '"') -or ($first -eq "'" -and $last -eq "'")) {
                $value = $value.Substring(1, $value.Length - 2)
            }
        }

        $config[$name] = $value

        # Make the same values available to child processes started by PowerShell.
        [Environment]::SetEnvironmentVariable($name, $value, "Process")
    }

    $required = @(
        "POSTGRES_DB",
        "POSTGRES_USER",
        "POSTGRES_PASSWORD",
        "POSTGRES_PORT",
        "REDIS_PORT",
        "BACKEND_PORT"
    )

    foreach ($key in $required) {
        if (-not $config.ContainsKey($key) -or [string]::IsNullOrWhiteSpace($config[$key])) {
            throw "Required setting '$key' is missing or empty in $Path"
        }
    }

    return $config
}

function Get-PlatformConfig {
    param(
        [Parameter(Mandatory = $true)]
        [string]$Root
    )

    $envFile = Ensure-PlatformEnv -Root $Root
    return Import-PlatformEnv -Path $envFile
}

# Verify the URLs used by the browser. A healthy container alone does not prove that
# Docker published its port or that Vite points to an image with the current routes.
function Assert-PlatformWorkspaceEndpoints {
    param([ValidateRange(1, 65535)][int]$Port = 5173)

    $origin = "http://127.0.0.1:$Port"
    foreach ($path in @('/api/control/me/workspace-login', '/api/auth/workspace-login', '/api/control/me/operator-access')) {
        try {
            $response = Invoke-WebRequest -UseBasicParsing -Uri "$origin$path" -Method Post `
                -Body '{}' -ContentType 'application/json' -MaximumRedirection 0 -TimeoutSec 10 -ErrorAction Stop
            $status = [int]$response.StatusCode
        } catch {
            if (-not $_.Exception.PSObject.Properties['Response'] -or $null -eq $_.Exception.Response) {
                throw "Cannot reach $origin$path. Check Vite and the local Docker port bindings."
            }
            $status = [int]$_.Exception.Response.StatusCode
        }
        # No credentials are sent. Both APIs must reject the anonymous request.
        if ($status -ne 401) {
            throw "$path returned HTTP $status instead of 401. Check the API images, migrations and Vite proxy ports."
        }
    }
}
