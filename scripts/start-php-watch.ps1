[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'common.ps1')
$root = Get-PlatformRoot
Assert-DockerAvailable

$watchArguments = "compose --project-directory `"$root`" --profile control watch --no-up"
$existing = Get-CimInstance Win32_Process -Filter "Name = 'docker.exe'" | Where-Object {
    $_.CommandLine -and
        $_.CommandLine.IndexOf($watchArguments, [StringComparison]::OrdinalIgnoreCase) -ge 0
}
if ($existing) {
    Write-Host 'PHP source synchronization is already running.'
    return
}

$docker = (Get-Command docker.exe -ErrorAction Stop).Source
$outputLog = Join-Path ([IO.Path]::GetTempPath()) 'platform-php-watch.out.log'
$errorLog = Join-Path ([IO.Path]::GetTempPath()) 'platform-php-watch.err.log'
$process = Start-Process -FilePath $docker -WorkingDirectory $root -WindowStyle Hidden -PassThru `
    -ArgumentList $watchArguments -RedirectStandardOutput $outputLog -RedirectStandardError $errorLog

$deadline = (Get-Date).AddSeconds(15)
do {
    if ($process.HasExited) { break }
    if (Select-String -LiteralPath @($outputLog, $errorLog) -Pattern 'Watch enabled' -Quiet -ErrorAction SilentlyContinue) {
        Write-Host 'PHP source synchronization is running.'
        return
    }
    Start-Sleep -Milliseconds 250
} while ((Get-Date) -lt $deadline)
throw "PHP source synchronization did not become ready. See $outputLog and $errorLog."
