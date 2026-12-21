<# Removes only this service and its COM registration. Retains all accounts, profiles, documents, journals and binaries. #>
[CmdletBinding()]
param([Parameter(Mandatory)][switch]$ConfirmIsolatedVm, [switch]$EmergencyRecovery)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'TestVmGuard.ps1')
if (-not $ConfirmIsolatedVm) { throw 'Explicit isolated-VM acknowledgement is required.' }
$null = Assert-PlatformTestVm -RequireElevation -AllowExpiredPermit:$EmergencyRecovery
$install = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'Platform\Agent'
$state = Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'Platform\Agent'
Assert-PlatformNoReparsePath -Path $install
Assert-PlatformNoReparsePath -Path $state
$registration = Get-PlatformAgentRegistration -Install $install
$legacy = $registration.Legacy
$existing = $registration.Current
$previous = $registration.Previous
if ($previous -and -not $EmergencyRecovery -and -not (Test-Path -LiteralPath (Join-Path $state 'legacy-migration.json'))) {
    Assert-PlatformAgentIdle -StateRoot $legacy.StateRoot
}
if ($existing) {
    Stop-PlatformAgentForChange -Service $existing -StateRoot $state -EmergencyRecovery:$EmergencyRecovery
    Invoke-PlatformSc -Arguments @('delete', 'PlatformAgent')
}
elseif (-not $EmergencyRecovery) { Assert-PlatformAgentIdle -StateRoot $state }
# An upgrade normally retires these already. Remove only registrations that still
# point into the earlier managed installation; its data and binaries are retained.
if ($previous) {
    if ($previous.State -ne 'Stopped') { Stop-Service -Name $legacy.ServiceName -ErrorAction Stop }
    Invoke-PlatformSc -Arguments @('delete', $legacy.ServiceName)
}
Remove-PlatformAgentProvider -Registration $registration
foreach ($permit in 'HKLM:\SOFTWARE\Platform\Agent\TestVm', $legacy.TestVmPermit) {
    if (Test-Path -LiteralPath $permit) { Remove-Item -LiteralPath $permit -Recurse }
}
Write-Host "Removed managed service/COM registration and test VM permits. All recovery state, Windows users, profiles, binaries and Documents remain at their original paths. State: $state"
