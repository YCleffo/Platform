# Релиз, обновление и откат Platform

Русский · [English](RELEASE.en.md)

Документ описывает фактический порядок выпуска. Он не заменяет решение владельца о production-релизе.

## Версии

- Product version установки задаётся записью Commercial release и передаётся в Core как `APPLICATION_VERSION`; `PLATFORM_RELEASE_ID` и `PLATFORM_RELEASE_CHANNEL` фиксируют конкретный выпуск. Эти значения попадают в backup manifest и health/deployment metadata.
- Product version не совпадает с версией схемы БД, версией OpenAPI, wire-версией Agent IPC и версией формата backup. Каждый из этих контрактов версионируется отдельно.
- Agent package version (`Platform.Service`, `Platform.Agent`) является версией компонента и не подменяет product version. Wire-версия IPC остаётся `1`.
- Production tag и финальную версию назначает владелец после приёмки. До этого release artifacts собираются из commit SHA и не получают production tag.

## Порядок выпуска

1. Preflight: чистый рабочий каталог, совпадение локального HEAD и `origin/main`, зелёный обязательный GitHub Actions.
2. Backup: PostgreSQL Core/Commercial и SeaweedFS по [BACKUP_RESTORE.md](BACKUP_RESTORE.md).
3. Artifact verification: неизменяемые image digests, checksums, подписи там, где есть сертификат.
4. Deployment: новый backend, workers, scheduler, frontend и Control Plane.
5. Migration: только вперёд, существующие файлы миграций не редактируются.
6. Healthcheck и smoke: `/api/health`, `/health`, вход, организация, Messenger, Storage, Billing.
7. Acceptance: обязательные browser и API сценарии.
8. Rollback или recovery при провале.

## Rollback

Откат Docker image не откатывает схему БД. Для необратимых миграций используется forward-fix или восстановление из проверенного backup в одноразовое окружение. Решение об откате принимается до записи новых данных в несовместимую схему. Старые frontend assets не удаляются до завершения окна отката; Service Worker обновляется через новую версию сборки и не должен отдавать устаревший shell после релиза.

## Ограничения

- Core и Control Plane обновляются согласованно: Core забирает финансовые уведомления через `GET /api/m2m/billing/events`; при откате только Core endpoint остаётся совместимым, а необработанный курсор не теряет события.
- Production signing certificate в репозитории отсутствует; неподписанные Agent artifacts должны быть явно идентифицированы. Реальная подпись считается BLOCKED до предоставления сертификата.
- Реальная LogonUI-приёмка Credential Provider выполняется только в разрешённой Windows VM; сборка DLL и Unit tests её не заменяют.
- Задание CI `billing-periodic` запускает [цикл автопродления](../../apps/frontend/scripts/e2e-periodic-billing.mjs) с реальными API Commercial, PostgreSQL и планировщиком. Общие тестовые часы изменяют время только внутри изолированных процессов PHP и PostgreSQL. [Тестовый транспорт](../../apps/control-plane/tests/Support/BrowserProviderTransport.php) имитирует ответы YooKassa, включая отказ и недоступность.
- Для проверки внешней интеграции нужен отдельный тестовый магазин YooKassa с тестовым ключом и разрешёнными повторными платежами. Без подтверждённого тестового магазина проверка внешнего провайдера остаётся заблокированной. Рабочие реквизиты для этой проверки использовать нельзя.
