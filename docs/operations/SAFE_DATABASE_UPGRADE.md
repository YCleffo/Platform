# Обновление баз данных

Core и Commercial обновляются независимо. План Core использует SQL-файлы `apps/backend/migrations` и общую блокировку PostgreSQL. Commercial использует миграции Doctrine из `apps/control-plane/migrations`. После обновления сверьте каталог PostgreSQL с источниками схемы.

## Порядок

Остановите HTTP и фоновые процессы перед изменением схемы:

```powershell
docker compose --profile control stop backend backend-email-worker backend-scheduler control-plane control-scheduler control-outbox-worker
```

Проверьте доступность актуальной резервной копии и способ восстановления перед необратимыми изменениями. Автоматического создания локальных копий нет. Образы приложения должны соответствовать исходникам миграций; Консоль Commercial выполняется из собственного образа.

```powershell
docker compose --profile control up -d --wait postgres control-postgres redis mailpit
python scripts/database/migrate.py core
docker compose --profile control up -d --no-deps control-plane
python scripts/database/migrate.py commercial
python scripts/database/provision-runtime-roles.py
docker compose --profile control up -d --wait --wait-timeout 120
```

План Core выполняется транзакционно. Неизвестная запись истории или изменение SHA-256 применённой миграции модуля прерывает запуск. Для установки Education задайте `EDUCATION_ENABLED=1` до миграций и выдачи ролей. Скрипт сверяет принадлежность PostgreSQL-контейнера проекту и имя базы. Core запускает миграции в одноразовом контейнере с учётными данными владельца поверх существующей базы.

## Проверка

```powershell
docker compose exec -T backend php yii db:check
python scripts/database/migrate.py all
python scripts/database/export_schema.py --plane core --check
python scripts/database/export_schema.py --plane commercial --check
```

Повтор миграций должен быть пустым. Сверьте готовность HTTP, сигналы активности фоновых процессов, ограничения и триггеры. Восстановление доступности HTTP само по себе не подтверждает сохранность финансовых данных.

Если изменение схемы намеренное, обновите JSON-каталоги и DBML без `--check`, затем выполните генераторы справочника и проверку ссылок. DBML строится по реальному каталогу; связи между отдельными базами не становятся внешними ключами SQL.

## Доступ к БД

Локальный Compose использует роли начальной настройки PostgreSQL. Для промышленной установки прикладные роли должны быть отделены от владельца схемы и мигратора, без `SUPERUSER`, `CREATEDB`, `CREATEROLE`, `BYPASSRLS`. Прохождение миграций под ролью начальной настройки не подтверждает минимальные привилегии приложения.

Очистка рабочих данных выполняется отдельно от миграций: только по подтверждённым идентификаторам и после проверки зависимостей. Финансовая история и ограничения неизменяемых записей сохраняются.

## Откат (Rollback)

Откат Docker-образа (`platform-backend:prod` / `platform-control-plane:latest`) допустим **только** при обратной совместимости схемы БД. Если применённые SQL-миграции Core или Doctrine-миграции Commercial изменили/удалили таблицы или столбцы несовместимым образом, перед откатом кода необходимо остановить HTTP/workers и выполнить восстановление БД (и при изменении объектных ссылок — согласованное восстановление S3 через `scripts/storage/backup.py`) из резервной копии, снятой до обновления.
