Set-StrictMode -Version Latest
. (Join-Path $PSScriptRoot 'LegacyInstallation.ps1')

function Assert-PlatformTestVm {
    param([switch]$RequireElevation, [switch]$AllowExpiredPermit)
    if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT -or -not [Environment]::Is64BitProcess) {
        throw 'Run x64 PowerShell inside the dedicated Windows test VM.'
    }
    if ($RequireElevation) {
        $principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
        if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Administrator elevation is required in the test VM.' }
    }
    $bios = Get-ItemProperty -LiteralPath 'HKLM:\HARDWARE\DESCRIPTION\System\BIOS'
    $description = "$($bios.SystemManufacturer) $($bios.SystemProductName)"
    if ($description -notmatch '(?i)virtual machine|vmware|virtualbox|kvm|qemu|xen|parallels') {
        throw 'Independent virtual firmware evidence is missing. Native operations are forbidden on this machine.'
    }
    $machine = (Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\Cryptography').MachineGuid
    $permit = Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Platform\Agent\TestVm' -ErrorAction SilentlyContinue
    if (-not $permit) { $permit = Get-PlatformLegacyVmPermit }
    if (-not $permit) { throw 'An administrator-provisioned test VM permit is required.' }
    $expires = [DateTimeOffset]::Parse($permit.ExpiresAt, [Globalization.CultureInfo]::InvariantCulture)
    if (-not $machine -or $machine -ne $permit.MachineGuid -or (-not $AllowExpiredPermit -and $expires -le [DateTimeOffset]::UtcNow)) {
        throw 'A valid administrator-provisioned MachineGuid/ExpiresAt test VM permit is required.'
    }
    return $expires
}

function Assert-PlatformNoReparsePath {
    param([Parameter(Mandatory)][string]$Path)
    $current = [IO.DirectoryInfo]::new([IO.Path]::GetFullPath($Path))
    while ($null -ne $current) {
        if ((Test-Path -LiteralPath $current.FullName) -and ((Get-Item -LiteralPath $current.FullName -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw "Reparse points are forbidden in deployment paths: $($current.FullName)"
        }
        $current = $current.Parent
    }
}

function Assert-PlatformAgentIdle {
    param([Parameter(Mandatory)][string]$StateRoot)
    # Match StateJournal.Load: a backup is authoritative only if the primary journal is absent.
    $path = Join-Path $StateRoot 'agent-state.json'
    if (-not (Test-Path -LiteralPath $path)) {
        $path += '.bak'
        if (-not (Test-Path -LiteralPath $path)) { return }
    }
    Assert-PlatformNoReparsePath -Path $path
    $journal = Get-Content -LiteralPath $path -Raw -Encoding UTF8 | ConvertFrom-Json
    $blocked = 'Unfinished or invalid agent state. Recover the session before changing the service registration.'
    if ($journal.SessionStatus -isnot [string] -or $journal.SessionStatus -cne 'CLOSED' -or
        $journal.RetryOperations -isnot [array] -or $journal.RetryOperations.Count -gt 0) {
        throw $blocked
    }
    # Some earlier schemas have no transfer or rebase fields.
    foreach ($field in 'SessionId', 'StudentId', 'RebasePlan') {
        if ($journal.PSObject.Properties[$field] -and $null -ne $journal.$field) { throw $blocked }
    }
    foreach ($field in 'PendingManifestVersion', 'NextManifestVersion') {
        if ($journal.PSObject.Properties[$field] -and
            (($journal.$field -isnot [int] -and $journal.$field -isnot [long]) -or $journal.$field -ne 0)) { throw $blocked }
    }
    if ($journal.PSObject.Properties['PendingManifest'] -and
        ($journal.PendingManifest -isnot [array] -or $journal.PendingManifest.Count -gt 0)) { throw $blocked }
    if ($journal.PSObject.Properties['Transfers']) {
        if ($journal.Transfers -isnot [array]) { throw $blocked }
        foreach ($transfer in $journal.Transfers) {
            if ($transfer.Direction -eq 'upload' -and $transfer.Status -cnotin 'confirmed', 'aborted') { throw $blocked }
        }
    }
}

function Assert-PlatformServicePath {
    param([Parameter(Mandatory)][string]$Path, [Parameter(Mandatory)][string[]]$ManagedExecutables)
    if ($Path.Trim('"') -notin $ManagedExecutables) {
        throw 'Service registration points outside its managed installation path.'
    }
}

function Get-PlatformAgentRegistration {
    param([Parameter(Mandatory)][string]$Install)
    $legacy = Get-PlatformLegacyInstallation
    $current = Get-CimInstance Win32_Service -Filter "Name='PlatformAgent'"
    $previous = Get-CimInstance Win32_Service -Filter ("Name='" + $legacy.ServiceName + "'")
    if ($current) {
        Assert-PlatformServicePath -Path $current.PathName -ManagedExecutables @(
            (Join-Path $Install 'Platform.Service.exe'), (Join-Path $Install 'platform-agent.exe'))
    }
    if ($previous) {
        Assert-PlatformServicePath -Path $previous.PathName -ManagedExecutables @((Join-Path $legacy.InstallRoot $legacy.Executable))
    }
    $owner = 'none'
    $dll = Join-Path $Install 'Platform.CredentialProvider.dll'
    if (Test-Path -LiteralPath $legacy.CredentialProviderServer) {
        $registered = (Get-Item -LiteralPath $legacy.CredentialProviderServer).GetValue('')
        if ($registered -eq $dll) { $owner = 'current' }
        elseif ($registered -and (Test-PlatformPathInside -Path $registered -Root $legacy.InstallRoot)) { $owner = 'previous' }
        else { throw 'Credential Provider registration points outside the managed installation paths.' }
    }
    elseif (Test-Path -LiteralPath $legacy.CredentialProviderTile) {
        throw 'The classroom Credential Provider tile has no COM server. Verify its registration before continuing.'
    }
    return [pscustomobject]@{
        Current = $current
        Previous = $previous
        Legacy = $legacy
        ProviderOwner = $owner
        ProviderDll = $dll
    }
}

function Remove-PlatformAgentProvider {
    param([Parameter(Mandatory)]$Registration)
    if ($Registration.ProviderOwner -eq 'previous') {
        Remove-PlatformLegacyCredentialProviderRegistration
    }
    elseif ($Registration.ProviderOwner -eq 'current') {
        $legacy = $Registration.Legacy
        if ((Get-Item -LiteralPath $legacy.CredentialProviderServer).GetValue('') -ne $Registration.ProviderDll) {
            throw 'Credential Provider registration changed during deployment.'
        }
        if (Test-Path -LiteralPath $legacy.CredentialProviderTile) {
            Remove-Item -LiteralPath $legacy.CredentialProviderTile -Recurse
        }
        Remove-Item -LiteralPath ("HKLM:\SOFTWARE\Classes\CLSID\" + $legacy.CredentialProviderClsid) -Recurse
    }
}

function Stop-PlatformAgentForChange {
    param([Parameter(Mandatory)]$Service, [Parameter(Mandatory)][string]$StateRoot, [switch]$EmergencyRecovery)
    if (-not $EmergencyRecovery) { Assert-PlatformAgentIdle -StateRoot $StateRoot }
    if ($Service.State -eq 'Stopped') { return }
    Stop-Service -Name PlatformAgent -ErrorAction Stop
    if (-not $EmergencyRecovery) {
        try {
            # The worker may have persisted a new assignment while SCM was stopping it.
            Assert-PlatformAgentIdle -StateRoot $StateRoot
        }
        catch {
            if ($Service.State -eq 'Running') { Start-Service -Name PlatformAgent -ErrorAction Stop }
            throw
        }
    }
}

function Assert-PlatformAgentStatusReply {
    param([Parameter(Mandatory)]$Reply, [Parameter(Mandatory)][string]$RequestId, [switch]$ExpectNative)
    if (($Reply.version -isnot [int] -and $Reply.version -isnot [long]) -or $Reply.version -ne 1 -or
        $Reply.requestId -cne $RequestId -or $Reply.ok -isnot [bool] -or -not $Reply.ok -or $null -eq $Reply.state) {
        throw 'The service rejected or mismatched the status request.'
    }
    if ($Reply.state.testAdapter -isnot [bool] -or $Reply.state.serverConnected -isnot [bool] -or
        $Reply.state.recoveryPending -isnot [bool] -or $Reply.state.sessionStatus -isnot [string] -or
        [string]::IsNullOrWhiteSpace($Reply.state.sessionStatus)) {
        throw 'The service returned invalid status fields.'
    }
    if ($ExpectNative -and $Reply.state.testAdapter) { throw 'The service is using the test adapter; native logon is not enabled.' }
    if (-not $ExpectNative -and -not $Reply.state.testAdapter) { throw 'Unexpected native mode.' }
}

function Set-PlatformPrivateDirectory {
    param([Parameter(Mandatory)][string]$Path, [switch]$AllowRead)
    Assert-PlatformNoReparsePath -Path $Path
    New-Item -ItemType Directory -Path $Path -Force | Out-Null
    $security = [Security.AccessControl.DirectorySecurity]::new()
    $security.SetAccessRuleProtection($true, $false)
    foreach ($sid in 'S-1-5-18', 'S-1-5-32-544') {
        $security.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid), 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
    }
    if ($AllowRead) {
        $security.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-5-32-545'), 'ReadAndExecute', 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
    }
    Set-Acl -LiteralPath $Path -AclObject $security
}

function Invoke-PlatformSc {
    param([Parameter(Mandatory)][string[]]$Arguments)
    & "$env:SystemRoot\System32\sc.exe" @Arguments | Out-Host
    if ($LASTEXITCODE -ne 0) { throw "SCM command failed with exit code $LASTEXITCODE." }
}
