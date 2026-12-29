# VM-only Credential Provider

[Русский](README.md) · English

This x64 COM DLL supplies one manually selected `CPUS_LOGON` tile. The title is visible when the tile is unselected. It never disables or filters built-in providers. `GetSerialization` requests a session-bound, expiring DPAPI envelope from the SYSTEM-only broker and returns Windows Negotiate serialization; the service separately verifies WTS SID before `ACTIVE`.

```powershell
msbuild .\Platform.CredentialProvider.vcxproj /p:Configuration=Release /p:Platform=x64
```

The project targets MSVC v143 x64 and requires Windows SDK and C++/WinRT headers. Windows Agent CI builds this project separately from the .NET solution. Verify actual Windows sign-in in a dedicated VM. The earlier classroom provider used the same CLSID. The guarded installer replaces or removes its own registration so only one instance is active. `regsvr32` is unsupported.

Use [the guarded installer](../../../Install-Service.ps1) with the built x64 DLL. Read [Windows deployment guide](../../../VM_DEPLOYMENT.en.md) before deployment. Installer/uninstaller touch only this component's exact COM/tile CLSID. Separate administrator sign-in and a snapshot remain the recovery path.
