# Обслуживание Docker

Русский · [English](DOCKER_MAINTENANCE.en.md)

## Диагностика образов

Проверяйте Compose командой `docker compose config --quiet` и используйте `docker buildx build --check` для отдельных Dockerfile. Если образ зависит от другой цели сборки через именованный контекст, собирайте оба сервиса через Compose. Проверяйте состав конечного образа по его digest. [Безопасность образов](IMAGE_SECURITY.md).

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

## Сжатие `docker_data.vhdx` (WSL 2)

Динамический виртуальный диск `docker_data.vhdx` не сжимается автоматически после `docker builder prune` / `docker image prune`. Системный диск `main\ext4.vhdx` (~96 MB, корень дистрибутива `docker-desktop`) трогать не нужно.

1. Пока Docker Desktop **запущен**, сбросьте освобождённые блоки ext4 через `fstrim`:

```powershell
wsl -d docker-desktop fstrim -v /mnt/docker-desktop-disk
```

2. Полностью закройте Docker Desktop (`Quit Docker Desktop` в трее).
3. Остановите WSL:

```powershell
wsl --shutdown
```

4. В PowerShell **от имени администратора** выполните через `diskpart`:

```powershell
diskpart
```

Внутри `diskpart`:

```text
select vdisk file="D:\Docker\disk\docker_data.vhdx"
attach vdisk readonly
compact vdisk
detach vdisk
exit
```

5. Запустите Docker Desktop.
