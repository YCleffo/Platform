# VM-only Credential Provider

[Русский](README.md) · English

This x64 COM DLL supplies one manually selected `CPUS_LOGON` tile. The title is visible when the tile is unselected. It never disables or filters built-in providers. `GetSerialization` requests a session-bound, expiring DPAPI envelope from the SYSTEM-only broker and returns Windows Negotiate serialization; the service separately verifies WTS SID before ACTIVE.

```powershell
msbuild .\Platform.CredentialProvider.vcxproj /p:Configuration=Release /p:Platform=x64
```

Requires MSVC v143 x64 and Windows SDK/C++ WinRT headers. The .NET solution does not build this native project. Native compilation and prelogin remain NOT_VERIFIED until the Windows agent CI build and the dedicated VM acceptance run. The earlier classroom provider used the same CLSID; the guarded installer replaces or removes that registration so two providers cannot be active. `regsvr32` is not supported.

Use [the guarded installer](../../../Install-Service.ps1) with the built x64 DLL. Read [Windows deployment guide](../../../VM_DEPLOYMENT.en.md) before deployment. Installer/uninstaller touch only this component's exact COM/tile CLSID. Separate administrator sign-in and a snapshot remain the recovery path.
