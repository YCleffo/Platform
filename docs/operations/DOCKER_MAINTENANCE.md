# Обслуживание Docker

Русский · [English](DOCKER_MAINTENANCE.en.md)

## Диагностика образов

Проверьте выбранную конфигурацию через `docker compose config --quiet`. Для сервисов, которые зависят от других целей сборки, используйте Compose. При прямом вызове Buildx для Core `prod` и Commercial `app` или `dev` передайте каталог лицензий через именованный контекст. Из корня репозитория можно проверить Dockerfile без выпуска образа.

```powershell
docker buildx build --check --build-context server-notices=infra/licenses --target prod --file apps/backend/docker/Dockerfile apps/backend
docker buildx build --check --build-context server-notices=infra/licenses --target app --file apps/control-plane/docker/Dockerfile apps/control-plane
```

Для готового образа сверьте содержимое по digest. См. [безопасность образов](IMAGE_SECURITY.md).

## Рабочие и служебные тома

PostgreSQL объявляет том на `/var/lib/postgresql`. Монтирование только подкаталога не заменяет родительский том. Служебным контейнерам миграций и резервного копирования постоянный кластер PostgreSQL не нужен.

Перед очисткой сохраните тома базы Core, базы Commercial, Redis и объектного хранилища. Сверьте имена томов с активной конфигурацией Compose и убедитесь, что резервные копии доступны.

## Как очищать окружение

Сначала сопоставьте объекты с контейнерами, включая остановленные:

```powershell
docker ps -a
docker volume ls
docker system df
docker ps -a --filter volume=ИМЯ_ТОМА
docker volume inspect ИМЯ_ТОМА
```

Отсутствие подключений ещё не доказывает, что данные не нужны. Для удаления используйте точные проверенные имена. `docker volume rm ИМЯ_ТОМА` откажется удалять подключённый том. Общая команда `docker system prune --volumes` для этой установки не используется.

Образы отключённых возможностей резервирования и provisioner после проверки сборки можно удалить локально: Compose пересоберёт их при явном включении соответствующего профиля. Образ PostgreSQL основного проекта нужен постоянной установке. Образы, на которые ссылаются работающие контейнеры, сохраняются независимо от наличия тега: `<none>` само по себе не означает мусор.

Если сеть остановленного проекта была удалена, пересоздайте его контейнеры с `docker compose up -d --force-recreate --wait` после проверки конфигурации и подключений к рабочим томам.

## Сжатие `docker_data.vhdx` в WSL 2

Удаление образов или кеша может не уменьшить размер динамического диска на хосте. Это отдельная операция обслуживания. Выполняйте её только в согласованное время простоя. Путь `D:\Docker\disk\docker_data.vhdx` ниже служит примером. Проверьте выбранный механизм виртуализации и [фактическое расположение диска данных Docker Desktop](https://docs.docker.com/desktop/settings-and-maintenance/backup-and-restore/). Для WSL 2 путь по умолчанию — `%LOCALAPPDATA%\Docker\wsl\disk\docker_data.vhdx`. Не выбирайте системный диск дистрибутива.

1. Сохраните работу во всех дистрибутивах WSL, проверьте резервные копии данных, штатно остановите нагрузки и полностью закройте Docker Desktop.
2. [Остановка WSL](https://learn.microsoft.com/en-us/windows/wsl/basic-commands#shutdown) завершает **все** запущенные дистрибутивы. Убедитесь, что это допустимо, и выполните команду.

```powershell
wsl --shutdown
```

3. Скопируйте остановленный диск в безопасное место. Запустите `diskpart` из PowerShell от имени администратора. Подставьте проверенный полный путь и сверьте сведения о диске.

```text
select vdisk file="D:\Docker\disk\docker_data.vhdx"
detail vdisk
```

4. Продолжайте только для проверенного динамического диска, который отключён либо подключён только для чтения. Условия описаны в [документации Microsoft](https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/compact-vdisk).

```text
compact vdisk
exit
```

5. Запустите Docker Desktop. Сверьте подключения томов и готовность сервисов.
