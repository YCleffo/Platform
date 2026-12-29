# Deploy the Windows agent in VMware

[Русский](VM_DEPLOYMENT.md) · English

## Prepare the guest

1. Use a dedicated Windows x64 VMware VM with a snapshot. Prove sign-in using an enabled local administrator outside the `platform_*` namespace. Keep its credentials outside the agent and verify the built-in password provider remains available before installing the classroom tile.
2. Install .NET 10 Windows Desktop Runtime, or publish self-contained packages. Build the separate provider with MSVC v143 x64/Windows SDK. A .NET solution build is insufficient for the provider.
3. Copy the published service directory including its runtime files to `C:\VmTest\service`, the published desktop application to its own directory, and the built provider DLL to `C:\VmTest`. Preserve the layout of `apps/agent/*.ps1` and `scripts/vmware/Test-GuestNetwork.ps1` relative to the guest workspace root. The latter script loads `apps/agent/TestVmGuard.ps1`. Transfer only the public root certificate. Keep the PFX and private key on the host. Use elevated 64-bit PowerShell in the guest.
4. Grant a short-lived MachineGuid permit after proving the fallback administrator login. The script independently checks virtual firmware and administrator membership; it never authorizes a physical development host.

```powershell
# Build/publish on development machine, without installing anything:
dotnet publish .\apps\agent\Service\Platform.Service.csproj -c Release -r win-x64 --self-contained false -o .\runtime\vm-service
dotnet publish .\apps\agent\Agent\Platform.Agent.csproj -c Release -r win-x64 --self-contained false -o .\runtime\vm-agent
msbuild .\apps\agent\Service\Native\CredentialProvider\Platform.CredentialProvider.vcxproj /p:Configuration=Release /p:Platform=x64

# Guest only, from the copied agent scripts directory:
.\Authorize-TestVm.ps1 -ConfirmIsolatedVm -RecoveryAdministrator 'VmRecoveryAdmin' -Hours 8
```

Permit expiration blocks new native operations. Renew it only in the same dedicated guest. An interrupted/expired session retains its profile and Documents for recovery; expiration must never trigger cleanup.

## Reach the host through VMware HTTPS

VMware NAT does not expose host `127.0.0.1` as guest localhost. The existing backend remains on host loopback. `scripts/vmware/HostHttpsProxy` forwards HTTPS on the explicitly selected VMware adapter IPv4 address to that loopback HTTP origin. It rejects wildcard/physical/loopback listeners. It streams bytes, preserves API authorization and `no-store` responses, follows no redirects and logs no request URLs or credentials.

On the host, identify the VMware adapter and guest IP. The script creates a seven-day server certificate with the adapter IP in its SAN and a local CA valid for 14 days. It uses the CurrentUser My store and does not add trust to any host Root store.

```powershell
Get-NetAdapter | Where-Object InterfaceDescription -Match VMware
$pfxPassword = Read-Host 'Local test PFX password' -AsSecureString
.\scripts\vmware\New-HostHttpsCertificate.ps1 -AdapterName 'VMware Network Adapter VMnet8' -PfxPassword $pfxPassword
# Supply the actual guest IPv4. The optional firewall rule is limited to this
# adapter, local IP, TCP port and one guest IP; it requires host elevation.
.\scripts\vmware\Start-HostHttpsProxy.ps1 -AdapterName 'VMware Network Adapter VMnet8' -PfxPath .\scripts\vmware\runtime\vmware-server.pfx -PfxPassword $pfxPassword -ConfigureFirewall -GuestAddress $actualGuestIp
```

Set `$actualGuestIp` to the guest IPv4 address. The optional firewall rule is limited to this adapter, local address, port and guest. Copy only `vmware-root.cer` and verify its thumbprint against the host console over a separate trusted channel. In the authorized guest, set `$verifiedHostThumbprint` and `$actualHostVmwareIp` from the verified host output and run the network check from the workspace root.

```powershell
# Use the actual host VMware adapter IP printed by certificate preparation:
$baseUri = 'https://' + $actualHostVmwareIp + ':8443/'
.\scripts\vmware\Test-GuestNetwork.ps1 -ConfirmIsolatedVm -BaseUri $baseUri -RootCertificate C:\VmTest\vmware-root.cer -ExpectedRootThumbprint $verifiedHostThumbprint -InstallTrust
```

The guest script imports only the matching public root into LocalMachine Root for LocalSystem. It then checks TCP and HTTPS `/health/ready` with standard Windows chain, SAN/name and expiry validation. Remote HTTP and `SkipCertificateCheck` are not supported. After testing, stop the proxy with `Ctrl+C`, remove only the firewall rule named by the script and the matching test root from the guest. Keep all other rules and certificates.

## Install in the guest

Return to the copied `apps/agent` directory in the same PowerShell session to reuse `$baseUri`.

```powershell
.\Install-Service.ps1 -ConfirmIsolatedVm -ServiceBinPath C:\VmTest\service\Platform.Service.exe -BaseUri $baseUri -EnableNative -CredentialProviderPath C:\VmTest\Platform.CredentialProvider.dll
.\Test-Service.ps1 -ConfirmIsolatedVm -ExpectNative -OutputPath C:\VmTest\service-evidence.json
```

`PlatformAgent` runs as LocalSystem. It stores state in ProgramData `Platform\Agent` and binaries in Program Files `Platform\Agent`. The installer checks service paths, provider registration and release files before stopping services. With `-ExpectedSignerThumbprint`, the same signer must have a valid Authenticode signature on `Platform.Service.exe`, `Platform.Service.dll` and the supplied `Platform.CredentialProvider.dll`. Built-in Windows providers remain unchanged. `Test-Service.ps1` checks configuration and IPC. It always reports `NOT_VERIFIED` for `VM_NATIVE_VERIFIED` and `PRELOGIN_VERIFIED`. Test actual sign-in separately.

Before replacing an installed service or removing its registration normally, the scripts inspect `agent-state.json`. If it is absent they inspect `agent-state.json.bak`. An unfinished session, upload, pending manifest or outstanding recovery operation blocks the change. The scripts recheck the journal after stopping the service. If a new assignment arrived in the meantime, they start the previously running service again and abort the change.

For an earlier installation, append `-MigrateLegacyState` to the install command. The installer stops and disables the earlier service, performs the verified state migration, moves a matching machine-bound test VM permit to the canonical `Platform\Agent\TestVm` key, and removes or replaces the earlier classroom Credential Provider registration. Verify that its source journal, recovery records and Documents remain present, the retained backup matches the copied files, and the new service resumes the same unfinished session. A missing migration receipt must block default startup. `Test-Service.ps1` also fails when the earlier service is not stopped/disabled or an earlier classroom provider registration still points into its managed installation. Confirm that account SID ownership survives recovery. These native upgrade observations still require the dedicated VM run.

Open the published UI as a local administrator in the guest. Enroll the device with a one-time code from the organization's Devices page. Check its online status in the teacher UI. Use two synthetic students with different IDs in the isolated environment. Screenshots may include test device, session and manifest IDs. Keep credentials, password envelopes and enrollment codes out of screenshots and logs.

## Verify sign-in and recovery

Sign in with two different authorized classroom accounts and end each session through the agent. Verify that each account sees its own profile, that the fallback administrator can still sign in, and that recovery works after a reboot or loss of network connectivity.

## Remove registration without losing recovery data

```powershell
# Guest only, after normal session completion:
.\Uninstall-Service.ps1 -ConfirmIsolatedVm
# If the provider/service is faulty, sign in with the separate administrator.
# Emergency registration removal keeps unfinished profiles and journals, even
# with an expired matching guest permit. It does not delete users or data:
.\Uninstall-Service.ps1 -ConfirmIsolatedVm -EmergencyRecovery
```

If ordinary logon cannot be reached, use the guest snapshot or Windows Recovery offline registry tools to remove only CLSID `{A14BF3C8-E945-47C4-83AB-38CF95BB7F02}` under `SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers` and its own `SOFTWARE\Classes\CLSID` registration. Do not disable/delete any built-in provider, delete profile directories, reset the Storage manifest, or discard the journal. Resume recovery from the retained state after restoring administrator access.
