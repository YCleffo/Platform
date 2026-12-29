# Установка Windows Agent в VMware

Русский · [English](VM_DEPLOYMENT.en.md)

## Подготовка гостевой системы

1. Используйте отдельную Windows x64 ВМ со снимком. Проверьте вход действующим локальным администратором, имя которого не начинается с `platform_*`. Держите его учётные данные вне агента. До установки плитки проверьте, что доступен штатный вход Windows по паролю.
2. Установите .NET 10 Windows Desktop Runtime или соберите самодостаточные пакеты. Нативный поставщик собирается отдельно с MSVC v143 x64 и Windows SDK.
3. Перенесите каталог опубликованной службы со всеми файлами среды выполнения в `C:\VmTest\service`, опубликованное приложение в отдельный каталог, а собранную DLL поставщика в `C:\VmTest`. Сохраните расположение `apps/agent/*.ps1` и `scripts/vmware/Test-GuestNetwork.ps1` относительно корня рабочей папки гостя. Последний скрипт подключает `apps/agent/TestVmGuard.ps1`. Из сертификатов перенесите только открытый корневой сертификат. Оставьте PFX и закрытый ключ на хосте. В ВМ используйте 64-битный PowerShell с повышенными правами.
4. После проверки резервного входа выдайте временное разрешение для MachineGuid. Скрипт проверяет членство администратора и признаки виртуальной прошивки. Физический компьютер не допускается.

```powershell
# Соберите на машине разработчика без установки
dotnet publish .\apps\agent\Service\Platform.Service.csproj -c Release -r win-x64 --self-contained false -o .\runtime\vm-service
dotnet publish .\apps\agent\Agent\Platform.Agent.csproj -c Release -r win-x64 --self-contained false -o .\runtime\vm-agent
msbuild .\apps\agent\Service\Native\CredentialProvider\Platform.CredentialProvider.vcxproj /p:Configuration=Release /p:Platform=x64

# Только в гостевой системе из скопированного каталога со скриптами агента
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
# Укажите IPv4 гостя. Необязательное правило брандмауэра ограничено адаптером,
# локальным адресом, портом и одним гостевым IP. Нужны повышенные права на хосте.
.\scripts\vmware\Start-HostHttpsProxy.ps1 -AdapterName 'VMware Network Adapter VMnet8' -PfxPath .\scripts\vmware\runtime\vmware-server.pfx -PfxPassword $pfxPassword -ConfigureFirewall -GuestAddress $actualGuestIp
```

Подставьте IPv4 гостя в `$actualGuestIp`. Перенесите только `vmware-root.cer` и сравните его отпечаток с отпечатком на хосте по независимому доверенному каналу. После проверки задайте `$verifiedHostThumbprint` и `$actualHostVmwareIp` по данным хоста. Запустите проверку сети из корня рабочей папки гостя.

```powershell
# Укажите IP адаптера VMware на хосте из вывода скрипта создания сертификата
$baseUri = 'https://' + $actualHostVmwareIp + ':8443/'
.\scripts\vmware\Test-GuestNetwork.ps1 -ConfirmIsolatedVm -BaseUri $baseUri -RootCertificate C:\VmTest\vmware-root.cer -ExpectedRootThumbprint $verifiedHostThumbprint -InstallTrust
```

Скрипт гостя импортирует только совпавший открытый корень в LocalMachine Root для LocalSystem. Затем проверяет TCP и `/health/ready` по HTTPS с обычной валидацией цепочки, имени/SAN и срока. Удалённый HTTP и `SkipCertificateCheck` не поддерживаются. После работы остановите прокси через `Ctrl+C`, уберите только созданное правило и этот тестовый корень. Остальные правила и сертификаты не трогайте.

## Установка в гостевой системе

Вернитесь в скопированный каталог `apps/agent` в том же сеансе PowerShell, чтобы сохранить `$baseUri`.

```powershell
.\Install-Service.ps1 -ConfirmIsolatedVm -ServiceBinPath C:\VmTest\service\Platform.Service.exe -BaseUri $baseUri -EnableNative -CredentialProviderPath C:\VmTest\Platform.CredentialProvider.dll
.\Test-Service.ps1 -ConfirmIsolatedVm -ExpectNative -OutputPath C:\VmTest\service-evidence.json
```

`PlatformAgent` работает от имени LocalSystem. Состояние хранится в ProgramData `Platform\Agent`, файлы — в Program Files `Platform\Agent`. Установщик проверяет пути служб, регистрацию поставщика и файлы выпуска до остановки служб. При указании `-ExpectedSignerThumbprint` установщик проверяет подпись одного издателя у `Platform.Service.exe`, `Platform.Service.dll` и переданного файла `Platform.CredentialProvider.dll`. Системные поставщики учётных данных Windows остаются без изменений. `Test-Service.ps1` проверяет конфигурацию и IPC. Для `VM_NATIVE_VERIFIED` и `PRELOGIN_VERIFIED` он всегда возвращает `NOT_VERIFIED`. Проверьте реальный вход отдельно.

При замене установленной службы и обычном снятии регистрации проверяется `agent-state.json`. Если этого файла нет, проверяется `agent-state.json.bak`. Незавершённый сеанс, отправка документов, ожидающий подтверждения манифест или операция восстановления блокируют изменение. После остановки службы журнал проверяется повторно. Если за это время появилось новое назначение, скрипт запускает ранее работавшую службу и прекращает изменение.

Для прежней установки дополните команду `-MigrateLegacyState`. Установщик выключает старую службу, проверяет и переносит состояние, переносит совпадающее разрешение MachineGuid в `Platform\Agent\TestVm` и снимает или заменяет собственную регистрацию плитки. Проверьте старый журнал и Documents, совпадение резервной и перенесённой копий и возобновление незавершённого сеанса. Без квитанции миграции обычный запуск запрещён. `Test-Service.ps1` также проверяет, что прежняя служба остановлена и отключена, а регистрация не указывает в старый каталог. Сопоставьте фактический SID аккаунта при восстановлении.

Откройте опубликованный интерфейс в ВМ с правами локального администратора и зарегистрируйте устройство одноразовым кодом из раздела устройств организации. Проверьте, что преподаватель видит устройство в сети. В изолированной среде используйте двух вымышленных учащихся с разными ID. Снимки проверки могут содержать тестовые ID устройства, сеансов и манифестов. Исключите пароли, пакеты входа и коды регистрации из снимков и журналов.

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
