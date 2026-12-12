# Read-only names used to discover and safely retire an earlier installation.
function Get-PlatformLegacyInstallation {
    $installRoot = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'KiberOne\Agent'
    $clsid = '{A14BF3C8-E945-47C4-83AB-38CF95BB7F02}'
    return @{
        ServiceName              = 'KiberOneAgent'
        InstallRoot              = $installRoot
        StateRoot                = Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'KiberOne\Agent'
        Executable               = 'kiberone-agent.exe'
        AccountPrefix            = 'k1_std_'
        TestVmPermit             = 'HKLM:\SOFTWARE\KiberOne\Agent\TestVm'
        CredentialProviderDll    = Join-Path $installRoot 'KiberOne.CredentialProvider.dll'
        CredentialProviderClsid  = $clsid
        CredentialProviderServer = "HKLM:\SOFTWARE\Classes\CLSID\$clsid\InprocServer32"
        CredentialProviderTile   = "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\$clsid"
    }
}

function Test-PlatformManagedAccountName {
    param([Parameter(Mandatory)][string]$Name)
    $legacy = Get-PlatformLegacyInstallation
    return $Name.StartsWith('platform_', [StringComparison]::OrdinalIgnoreCase) -or $Name.StartsWith($legacy.AccountPrefix, [StringComparison]::OrdinalIgnoreCase)
}

function Get-PlatformLegacyVmPermit {
    $legacy = Get-PlatformLegacyInstallation
    return Get-ItemProperty -LiteralPath $legacy.TestVmPermit -ErrorAction SilentlyContinue
}

function Move-PlatformLegacyVmPermit {
    $legacy = Get-PlatformLegacyInstallation
    $permit = Get-ItemProperty -LiteralPath $legacy.TestVmPermit -ErrorAction SilentlyContinue
    if (-not $permit) { return }
    $machine = (Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\Cryptography').MachineGuid
    $currentKey = 'HKLM:\SOFTWARE\Platform\Agent\TestVm'
    if ($permit.MachineGuid -eq $machine -and -not (Test-Path -LiteralPath $currentKey)) {
        New-Item -Path $currentKey -Force | Out-Null
        New-ItemProperty -LiteralPath $currentKey -Name MachineGuid -PropertyType String -Value $permit.MachineGuid -Force | Out-Null
        New-ItemProperty -LiteralPath $currentKey -Name ExpiresAt -PropertyType String -Value $permit.ExpiresAt -Force | Out-Null
    }
    # The canonical key is now authoritative; the earlier registration must not grant access.
    Remove-Item -LiteralPath $legacy.TestVmPermit -Recurse
}

function Test-PlatformPathInside {
    param([Parameter(Mandatory)][string]$Path, [Parameter(Mandatory)][string]$Root)
    $fullPath = [IO.Path]::GetFullPath($Path)
    $fullRoot = [IO.Path]::GetFullPath($Root).TrimEnd([IO.Path]::DirectorySeparatorChar) + [IO.Path]::DirectorySeparatorChar
    return $fullPath.StartsWith($fullRoot, [StringComparison]::OrdinalIgnoreCase)
}

function Remove-PlatformLegacyCredentialProviderRegistration {
    $legacy = Get-PlatformLegacyInstallation
    if (-not (Test-Path -LiteralPath $legacy.CredentialProviderServer)) { return }
    $dll = (Get-Item -LiteralPath $legacy.CredentialProviderServer).GetValue('')
    if (-not $dll) { throw 'The classroom CLSID has no InprocServer32 path; refusing an automatic change.' }
    if (-not (Test-PlatformPathInside -Path $dll -Root $legacy.InstallRoot)) {
        throw "The classroom CLSID points outside the managed legacy path: $dll"
    }
    if (Test-Path -LiteralPath $legacy.CredentialProviderTile) {
        Remove-Item -LiteralPath $legacy.CredentialProviderTile -Recurse
    }
    Remove-Item -LiteralPath ("HKLM:\SOFTWARE\Classes\CLSID\" + $legacy.CredentialProviderClsid) -Recurse
}
