# Объектное хранилище S3

Русский · [English](STORAGE_02.en.md)

## Локальный запуск

Для локального SeaweedFS подключите `compose.yaml`, `compose.s3.yaml` и `compose.storage.yaml`. Сохраните том `platform_seaweedfs_data` между запусками. При первой установке запустите `./scripts/first-start.ps1`. Скрипт дождётся SeaweedFS, создаст недостающие бакеты, настроит CORS, применит миграции и запустит постоянные сервисы. При ошибке подготовки скрипт прервёт запуск.

Для нового тома или после изменения `S3_CORS_ORIGINS` запустите настройку отдельно. Compose дождётся SeaweedFS и удалит одноразовый контейнер после выхода. Обычный запуск использует уже настроенные бакеты.

```powershell
docker compose run --rm -T s3-init
```

```powershell
docker compose --profile control up -d --no-build --pull never
docker compose ps
```

Для первого развёртывания нужно собрать образы из текущего исходного кода.
`postgres` имеет `pull_policy: build`; `--no-build --pull never` при обычном
перезапуске сохраняет уже собранный образ и не запускает лишнюю сборку PostgreSQL.

Проверьте готовность API по `/health/storage` на настроенном порту Core. Веб-интерфейс использует адрес API из конфигурации Vite.

Бинарные загрузки `/api/storage/files`, `/api/device-agent/storage/file` и `/api/media/upload/*` не буферизуются общим лимитом JSON: API читает их потоково и проверяет `S3_UPLOAD_MAX_BYTES` или лимит Media во время передачи. Обратный прокси должен иметь `MAX_UPLOAD_SIZE` не меньше фактического лимита, иначе большая загрузка будет отклонена на edge.

SeaweedFS 4.53 закреплён digest. Каталог `runtime/s3` содержит закрытые credentials;
генератор `scripts/dev/storage02/s3-config.py` не перезаписывает существующую пару
конфигураций. У приложения права только на два bucket; initializer использует
отдельную учётную запись. CORS разрешает только перечисленные frontend origin.
Для Vite на `http://127.0.0.1:5173` добавьте этот адрес в `S3_CORS_ORIGINS`, если в существующей установке указан только `http://localhost:5173`.
Административные порты SeaweedFS наружу не публикуются. Опубликованный S3-порт
привязан к loopback; дополнительная сеть `s3_endpoint` нужна для host port binding,
`s3_net` — для внутреннего обращения backend. Сервис слушает обе сети.

Локальный профиль использует статические ключи для SigV4 и подписанных URL. Сообщение SeaweedFS об отсутствующем ключе STS относится к выпуску временных сессий и само по себе не мешает этим операциям. Готовность загрузок проверяется инициализацией бакетов и реальной передачей через S3. [Инициализация STS в SeaweedFS 4.53](https://github.com/seaweedfs/seaweedfs/blob/4.53/weed/s3api/s3api_server.go#L2858-L2947).

## Список документов и корзина

`GET /api/storage/files?folder=&offset=0` читает корень пространства ученика.
`folder` принимает относительный путь без завершающего слеша. `items` содержит
до 50 файлов непосредственно в папке, `nextOffset` указывает следующую страницу,
а `folders` содержит отсортированные полные пути непосредственных подпапок.
Без `folder` API по-прежнему возвращает плоский список со старой структурой.

`DELETE /api/storage/files` переносит документ в существующую корзину Workspace,
не удаляя его версии и бинарные объекты. Запрос с `path` сохраняет ответ
`{path, deleted: true}`. Новый клиент передаёт также `fileId` из листинга,
чтобы повтор не удалил занявший то же имя файл, и получает `trashItemId` для
`POST /api/workspace/trash/{id}/restore`. Изменение файла, запись корзины,
аудит Workspace и события фиксируются атомарно. Срок хранения применяется
по текущей политике Workspace.

Восстановление возвращает исходную цепочку версий и добавляет файл обратно в
использованную квоту. При занятом имени оно возвращает конфликт, а при явном
`renameOnConflict: true` выбирает свободное имя. Недостаток места или лимита
на число файлов оставляет документ в корзине.

## VPS и внешний S3

Для внешнего провайдера используется базовый Compose и все `S3_*` переменные из
`.env.example`; локальные `compose.s3.yaml` и `compose.storage.yaml` не подключаются.
Для локального SeaweedFS на VPS используются все три файла. Пример native Caddy:
`infra/s3/Caddyfile.example`; домен/DNS/TLS и `S3_PUBLIC_ENDPOINT=https://...`
настраиваются до выдачи подписанных URL. URL подписывается сразу для публичного
host, подмена host после подписи запрещена. Публичный HTTP в production отвергается.

До выпуска нужно проверить реальные DNS/TLS, CORS, выдачу URL с внешнего Windows
компьютера, доступность bucket, место на диске и вынос резервных копий с VPS.


## Резервная копия и восстановление

Исполняемый runner: `scripts/storage/backup.py`. Нужны Docker, Python и PHP с sodium.
Закрытый ключ — отдельный файл ровно 32 байта вне каталога копии. Не класть ключ
рядом с архивом и не отправлять его в Git. Ограничьте доступ к файлу ключа учётной записью оператора резервного копирования.

```powershell
python scripts/storage/backup.py backup --backend platform-backend --postgres platform-postgres --database platform --user platform_app --directory C:\secure-backups\snapshot-NEW --key-file C:\private\storage.key
```

Копия содержит зашифрованный `pg_dump -Fc`, зашифрованные объекты и перечень этих объектов.
Из снимка БД берутся версии файлов Storage, файлы и вложения домашних заданий Education,
актуальный favicon, готовые оригиналы и варианты Media, в том числе восстанавливаемые из
корзины. Snapshot PostgreSQL удерживается до завершения. Штатная фоновая очистка
учитывает общую advisory-блокировку. Размер и SHA-256 проверяются по метаданным БД.
Для исторических вариантов Media без SHA-256 в БД проверяется размер, а измеренный
SHA-256 записывается в аутентифицированный архив и сверяется при восстановлении.
`READY` появляется только после успеха. Шифрование — authenticated secretstream с
обязательным FINAL tag. Обрыв и подмена отвергаются.

Это не полный снимок бакетов. Перед переносом или очисткой отдельно инвентаризируйте
и сохраните объекты, не перечисленные в снимке БД, их S3-версии и маркеры удаления.
Снимайте межсистемную копию в согласованное окно без записей или с доказанным
согласованным снимком провайдера. Подписанные URL, незавершённые загрузки и локальные
Documents не восстанавливаются этим runner.

Для восстановления подготовить **новый** backend-контейнер, направленный на новое
имя БД и новые пустые S3 buckets. Backend должен видеть целевой PostgreSQL. Запустить:

```powershell
python scripts/storage/backup.py restore --backend restore-backend --postgres restore-postgres --database platform_restored --user restore_owner --directory C:\secure-backups\snapshot-NEW --key-file C:\private\storage.key
```

Runner отказывается от существующей БД, проверяет целевое имя в backend, ciphertext,
а затем размер и SHA-256 каждого восстановленного объекта. Другой существующий
объект не перезаписывается. Архивы, снятые до включения Media в резервирование,
не содержат его бинарных данных. Для них нужен отдельный снимок бакета.
После восстановления проверить права runtime/maintenance
ролей, обновить endpoint/credentials и аннулировать старые незавершённые передачи,
если исходные multipart sessions не были восстановлены. Неподтверждённые Documents
на Agent сохраняются для повторной передачи.

Политика `retainUntil` записывается в manifest (по умолчанию 30 дней). Автоматическое
удаление архивов и offsite-репликация не включены: их расписание, retention и отдельное
хранение ключа настраиваются оператором. Проверять восстановление регулярно.

## Миграция и уборка объектов

```powershell
docker exec platform-backend php yii storage:migrate-objects --module=storage --source=/explicit/old/files --report=/private/report-NEW.json
docker exec platform-backend php yii storage:migrate-objects --module=storage --source=/explicit/old/files --apply --report=/private/apply-NEW.json
docker exec platform-backend php yii storage:cleanup
docker exec platform-backend php yii education:cleanup-objects
docker exec platform-backend php yii media:cleanup
```

Для Education указать `--module=education` и её прежний каталог. Миграция по умолчанию
только проверяет; пропущенный, повреждённый или неучтённый источник означает ошибку.
Применение повторяемо и подтверждается ledger и полным SHA-256; исходники никогда
автоматически не удаляются. Storage и Education используют S3, filesystem fallback
удалён. Временный ограниченный spool при проверке/выгрузке не является постоянным
backend-хранилищем.

Cleanup повторно проверяет ссылки metadata и блокировку backup перед физическим
удалением. Media originals и variants считаются действующими ссылками и не удаляются
как orphan-объекты; заменённые derivatives попадают в `storage.object_cleanup` и
удаляются только после проверки ссылок. `media:cleanup` закрывает исчерпавшие попытки
jobs и истёкшие upload sessions. Эти команды нужно поставить в расписание оператора;
периодичность зависит от политики установки. Размещение копий, privacy retention,
legal holds и аварийное восстановление требуют политики конкретной установки.
