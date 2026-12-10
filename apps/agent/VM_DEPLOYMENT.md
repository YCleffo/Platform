# Установка Windows Agent в VMware

Русский · [English](VM_DEPLOYMENT.en.md)

## Подготовка гостевой системы

1. Используйте отдельную Windows x64 ВМ со снимком. Проверьте вход действующим локальным администратором, имя которого не начинается с `platform_*`. Держите его учётные данные вне агента. До установки плитки проверьте, что доступен штатный вход Windows по паролю.
2. Установите .NET 10 Windows Desktop Runtime или соберите самодостаточные пакеты. Нативный поставщик собирается отдельно с MSVC v143 x64 и Windows SDK.
3. Скопируйте в ВМ только опубликованные файлы и открытый корневой сертификат. Не копируйте PFX и закрытый ключ хоста. В гостевой системе используйте 64-битный PowerShell с повышенными правами.
4. После проверки резервного входа выдайте временное разрешение для MachineGuid. Скрипт проверяет членство администратора и признаки виртуальной прошивки. Физический компьютер не допускается.

```powershell
# Build/publish on development machine, without installing anything:
dotnet publish .\apps\agent\Platform.Agent.Service\Platform.Agent.Service.csproj -c Release -r win-x64 --self-contained false -o .\runtime\vm-service
dotnet publish .\apps\agent\Platform.Agent.Ui\Platform.Agent.Ui.csproj -c Release -r win-x64 --self-contained false -o .\runtime\vm-ui
msbuild .\apps\agent\Platform.CredentialProvider\Platform.CredentialProvider.vcxproj /p:Configuration=Release /p:Platform=x64

# Guest only, from the copied agent scripts directory:
.\Authorize-TestVm.ps1 -ConfirmIsolatedVm -RecoveryAdministrator 'VmRecoveryAdmin' -Hours 8
```

Истечение разрешения блокирует новые нативные действия. Продлевайте его только в той же ВМ. Профиль и Documents незавершённого сеанса сохраняются. Истечение срока не запускает очистку.

## HTTPS от ВМ до хоста

В VMware NAT гостевой loopback не совпадает с `127.0.0.1` хоста. Core остаётся на loopback хоста. `scripts/vmware/HostHttpsProxy` принимает HTTPS на выбранном IPv4 адаптера VMware и направляет его в локальный HTTP. Прослушивание физических интерфейсов, loopback и всех адресов запрещено. Прокси передаёт поток, заголовки авторизации и `no-store`, не следует перенаправлениям и не журналирует URL или учётные данные.

На хосте определите адаптер и IP гостя. Скрипт создаёт серверный сертификат на семь дней с IP адаптера в SAN и локальный корневой сертификат на 14 дней. Он использует CurrentUser My и не добавляет корень в доверенные хранилища хоста.

```powershell
Get-NetAdapter | Where-Object InterfaceDescription -Match VMware
$pfxPassword = Read-Host 'Local test PFX password' -AsSecureString
.\scripts\vmware\New-HostHttpsCertificate.ps1 -AdapterName 'VMware Network Adapter VMnet8' -PfxPassword $pfxPassword
# Supply the actual guest IPv4. The optional firewall rule is limited to this
# adapter, local IP, TCP port and one guest IP; it requires host elevation.
.\scripts\vmware\Start-HostHttpsProxy.ps1 -AdapterName 'VMware Network Adapter VMnet8' -PfxPath .\scripts\vmware\runtime\vmware-server.pfx -PfxPassword $pfxPassword -ConfigureFirewall -GuestAddress $actualGuestIp
```

Подставьте реальный IPv4 гостя в `$actualGuestIp`. Правило брандмауэра ограничено адаптером, адресом, портом и этим гостем. Оно требует повышенных прав на хосте. Скопируйте только `vmware-root.cer` и сравните его отпечаток с отпечатком на хосте по независимому доверенному каналу.

```powershell
# Use the actual host VMware adapter IP printed by certificate preparation:
$baseUri = 'https://' + $actualHostVmwareIp + ':8443/'
.\scripts\vmware\Test-GuestNetwork.ps1 -ConfirmIsolatedVm -BaseUri $baseUri -RootCertificate C:\VmTest\vmware-root.cer -ExpectedRootThumbprint $verifiedHostThumbprint -InstallTrust
```

Скрипт гостя импортирует только совпавший открытый корень в LocalMachine Root для LocalSystem. Затем проверяет TCP и `/health/ready` по HTTPS с обычной валидацией цепочки, имени/SAN и срока. Проверка не отключается и не допускает удалённый HTTP. После работы остановите прокси через `Ctrl+C`, уберите только созданное правило и этот тестовый корень. Остальные правила и сертификаты не трогайте.

## Установка в гостевой системе

```powershell
.\Install-Service.ps1 -ConfirmIsolatedVm -ServiceBinPath C:\VmTest\service\platform-agent.exe -BaseUri $baseUri -EnableNative -CredentialProviderPath C:\VmTest\Platform.CredentialProvider.dll
.\Test-Service.ps1 -ConfirmIsolatedVm -ExpectNative -OutputPath C:\VmTest\service-evidence.json
```

`PlatformAgent` регистрируется как LocalSystem. Состояние хранится в ProgramData `Platform\Agent`, файлы — в Program Files `Platform\Agent`. Собственная регистрация обновляется на месте, но незавершённый сеанс блокирует замену файлов. Системные поставщики учётных данных не меняются. Проверка SCM и COM не подтверждает реальный нативный вход. Если выпуск подписан, укажите `-ExpectedSignerThumbprint`, чтобы установщик принимал только действительную подпись этого издателя.

Для прежней установки дополните команду `-MigrateLegacyState`. Установщик выключает старую службу, проверяет и переносит состояние, переносит совпадающее разрешение MachineGuid в `Platform\Agent\TestVm` и снимает или заменяет собственную регистрацию плитки. Проверьте старый журнал и Documents, совпадение резервной и перенесённой копий и возобновление незавершённого сеанса. Без квитанции миграции обычный запуск запрещён. `Test-Service.ps1` также проверяет, что прежняя служба остановлена и отключена, а регистрация не указывает в старый каталог. Сопоставьте фактический SID аккаунта при восстановлении.

Откройте интерфейс в ВМ и зарегистрируйте устройство одноразовым кодом из раздела устройств организации. Нужен локальный администратор. Проверьте, что устройство видно преподавателю. Подготовьте двух учащихся с разными ID. Снимки проверки могут содержать ID устройства, сеансов и манифестов, но не пароли, пакеты входа или коды регистрации.

## Вход и восстановление

Войдите под двумя разрешёнными учебными аккаунтами по очереди и завершите оба сеанса через агент. Проверьте раздельные профили, резервный вход администратором и восстановление после перезагрузки и разрыва сети.

Для удаления регистрации используйте следующий порядок в гостевой системе. Аварийный вариант сохраняет профили и журналы незавершённых сеансов даже с просроченным, но совпадающим разрешением ВМ.

```powershell
# Guest only, after normal session completion:
.\Uninstall-Service.ps1 -ConfirmIsolatedVm
# If the provider/service is faulty, sign in with the separate administrator.
# Emergency registration removal keeps unfinished profiles and journals, even
# with an expired matching guest permit. It does not delete users or data:
.\Uninstall-Service.ps1 -ConfirmIsolatedVm -EmergencyRecovery
```

Если обычный вход недоступен, используйте снимок ВМ или автономный реестр Windows Recovery. Снимайте только регистрацию CLSID `{A14BF3C8-E945-47C4-83AB-38CF95BB7F02}` в `SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers` и `SOFTWARE\Classes\CLSID`. Не отключайте системных поставщиков, не удаляйте профили и не сбрасывайте манифест или журнал. Восстановив административный вход, продолжите из сохранённого состояния.
