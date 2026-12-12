<# Removes only this service and its COM registration. Retains all accounts, profiles, documents, journals and binaries. #>
[CmdletBinding()]
param([Parameter(Mandatory)][switch]$ConfirmIsolatedVm, [switch]$EmergencyRecovery)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'TestVmGuard.ps1')
if (-not $ConfirmIsolatedVm) { throw 'Explicit isolated-VM acknowledgement is required.' }
$null = Assert-PlatformTestVm -RequireElevation -AllowExpiredPermit:$EmergencyRecovery
$install = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'Platform\Agent'
$managedExecutables = @((Join-Path $install 'Platform.Service.exe'), (Join-Path $install 'platform-agent.exe'))
$state = Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'Platform\Agent'
Assert-PlatformNoReparsePath -Path $install
Assert-PlatformNoReparsePath -Path $state
$journalPath = Join-Path $state 'agent-state.json'
if ((Test-Path -LiteralPath $journalPath) -and -not $EmergencyRecovery) {
    $journal = Get-Content -LiteralPath $journalPath -Raw | ConvertFrom-Json
    if ($journal.SessionStatus -ne 'CLOSED' -or @($journal.RetryOperations).Count -gt 0) { throw 'Unfinished session: recover it first, or use -EmergencyRecovery to remove registration while retaining all local data.' }
}
$existing = Get-CimInstance Win32_Service -Filter "Name='PlatformAgent'"
if ($existing) {
    if ($existing.PathName.Trim('"') -notin $managedExecutables) { throw 'Service points outside the managed install path.' }
    Stop-Service -Name PlatformAgent -ErrorAction Stop
    Invoke-PlatformSc -Arguments @('delete', 'PlatformAgent')
}
$clsid = '{A14BF3C8-E945-47C4-83AB-38CF95BB7F02}'
$com = "HKLM:\SOFTWARE\Classes\CLSID\$clsid"
$server = "$com\InprocServer32"
$tile = "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\$clsid"
$legacy = Get-PlatformLegacyInstallation
if (Test-Path -LiteralPath $server) {
    $provider = (Get-Item -LiteralPath $server).GetValue('')
    if ($provider -eq (Join-Path $install 'Platform.CredentialProvider.dll')) {
        if (Test-Path -LiteralPath $tile) { Remove-Item -LiteralPath $tile -Recurse }
        Remove-Item -LiteralPath $com -Recurse
    }
    elseif (-not $provider -or -not (Test-PlatformPathInside -Path $provider -Root $legacy.InstallRoot)) {
        throw 'COM registration points outside the managed paths; refusing to remove it.'
    }
}
# An upgrade normally retires these already. Remove only registrations that still
# point into the earlier managed installation; its data and binaries are retained.
$previous = Get-CimInstance Win32_Service -Filter ("Name='" + $legacy.ServiceName + "'")
if ($previous) {
    if ($previous.PathName.Trim('"') -ne (Join-Path $legacy.InstallRoot $legacy.Executable)) {
        throw 'The earlier-named service points outside its managed installation path; refusing to remove it.'
    }
    if ($previous.State -ne 'Stopped') { Stop-Service -Name $legacy.ServiceName -ErrorAction Stop }
    Invoke-PlatformSc -Arguments @('delete', $legacy.ServiceName)
}
if (Test-Path -LiteralPath $legacy.CredentialProviderServer) {
    $legacyProvider = (Get-Item -LiteralPath $legacy.CredentialProviderServer).GetValue('')
    if (-not $legacyProvider -or -not (Test-PlatformPathInside -Path $legacyProvider -Root $legacy.InstallRoot)) {
        throw "The classroom CLSID points outside the managed legacy path: $legacyProvider"
    }
    Remove-PlatformLegacyCredentialProviderRegistration
}
foreach ($permit in 'HKLM:\SOFTWARE\Platform\Agent\TestVm', $legacy.TestVmPermit) {
    if (Test-Path -LiteralPath $permit) { Remove-Item -LiteralPath $permit -Recurse }
}
Write-Host "Removed managed service/COM registration and test VM permits. All recovery state, Windows users, profiles, binaries and Documents remain at their original paths. State: $state"
