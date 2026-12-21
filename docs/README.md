# Документация Platform

Русский · [English](README.en.md)

Если вы впервые открыли проект, начните с карты модулей. Для существующей установки перед миграциями откройте инструкцию по обновлению.

## Начало работы

- [Установка и команды запуска](../README.md).
- [Карта проекта и модулей](PROJECT_GUIDE.md).
- [Работа в интерфейсе](USER_GUIDE.md).
- [Запуск и проверка Vue](../apps/frontend/README.md).
- [Маршруты, компоненты и дизайн-система](frontend/README.md).
- [Сервер Core](../apps/backend/README.md).
- [Сервер Commercial](../apps/control-plane/README.md).
- [Windows Agent](../apps/agent/README.md).

## Эксплуатация

- [Окружение, порты и секреты](operations/ENVIRONMENT.md).
- [Вход и работа в админке Core](operations/ADMIN_CONSOLE.md).
- [Развёртывание выпуска и откат](operations/RELEASE.md).
- [Обновление баз без потери данных](operations/SAFE_DATABASE_UPGRADE.md).
- [Резервирование и восстановление](operations/BACKUP_RESTORE.md).
- [Роли PostgreSQL](operations/DATABASE_ROLES.md).
- [Объектное хранилище S3](operations/STORAGE_02.md).
- [Подготовка выделенных установок](operations/PROVISIONING.md).
- [Обслуживание Docker](operations/DOCKER_MAINTENANCE.md).
- [Письма и демонстрационный каталог](operations/EMAIL_PREVIEW.md).
- [Компенсации смен тарифа](operations/EXTERNAL_COMPENSATION.md).
- [Проверка образов](operations/IMAGE_SECURITY.md).
- [Критерии выпуска](operations/READINESS.md).
- [Целевые показатели и измерения](operations/SLO.md).
- [Наблюдаемость, метрики и оповещения](../infra/observability/README.md).
- [Установка Windows Agent в ВМ](../apps/agent/VM_DEPLOYMENT.md).
- [Поставщик учётных данных Windows](../apps/agent/CREDENTIAL_PROVIDER.md).
- [Сборка Credential Provider](../apps/agent/Service/Native/CredentialProvider/README.md).
- [Синтетические данные для локального Education](../scripts/dev/education/README.md).

## Архитектура

- [Модульность и владельцы](architecture/MODULARITY.md).
- [Инварианты Core](architecture/CORE_INVARIANTS.md).
- [Сервер Core](architecture/CORE_BACKEND.md).
- [Commercial Control Plane](architecture/COMMERCIAL_CONTROL_PLANE.md).
- [Безопасность Commercial](architecture/COMMERCIAL_SECURITY.md).
- [Вход и авторизация Core](architecture/AUTHENTICATION_AUTHORIZATION.md).
- [Сервисная аутентификация](architecture/M2M_SERVICE_AUTHENTICATION.md).
- [Доступ к организациям](architecture/ORGANIZATION_ACCESS.md).
- [Подключение и API Education](architecture/EDUCATION_BACKEND.md).
- [Основа Education и управление устройствами](architecture/EDUCATION_FOUNDATION.md).
- [Семейные связи и кабинет родителя](architecture/EDUCATION_PARENT.md).
- [Движок активностей](architecture/ACTIVITY_ENGINE_V3.md).
- [Контракт учебных плагинов](architecture/ACTIVITY_PLUGIN_CONTRACT.md).
- [Оценивание, версии и попытки](architecture/ASSESSMENT_ARCHITECTURE.md).
- [Тренажёр печати](architecture/TYPING_3_ARCHITECTURE.md).
- [Чаты](architecture/CHAT_ARCHITECTURE.md).
- [Медиа](architecture/MEDIA_ARCHITECTURE.md).
- [Realtime](architecture/REALTIME_ARCHITECTURE.md).
- [Рабочая область, поиск, операции и корзина](architecture/WORKSPACE_ARCHITECTURE.md).
- [Почтовая доставка](architecture/COMMUNICATION.md).
- [Уведомления](architecture/NOTIFICATIONS.md).
- [Присутствие](architecture/PRESENCE.md).
- [Настройки пользователя и приватность](architecture/USER_SETTINGS_PRIVACY.md).
- [Перевод интерфейса и API](architecture/INTERNATIONALIZATION.md).
- [События между сервисами](architecture/EVENT_CONTRACTS.md).
- [Фоновые задания](architecture/BACKGROUND_JOBS.md).
- [Архитектура БД](architecture/DATABASE.md).
- [Дорожная карта](roadmap/PLATFORM_ROADMAP.md).

## Схемы и контракты

- [PostgreSQL, каталоги и DBML](database/README.md).
- [Таблицы, поля и внешние ключи](database/SCHEMA_REFERENCE.md).
- [Модель данных и владельцы](core-data-model.md).
- [Прямые ссылки на код и тесты Core/Runtime](core-database-coverage.md).
- [Прямые ссылки на код и тесты Education](education-database-coverage.md).
- [Диаграммы бизнес-процессов](processes/README.md).
- [HTTP-контракты OpenAPI](../contracts/openapi).
- [Схемы событий](../contracts/events).
- [API пользовательских сессий Core](../apps/backend/src/Core/Auth/Api/SESSIONS.md).
- [Контракт подключения почтовой доставки](../apps/backend/src/Core/Communication/Api/README.md).
- [Обновление и проверка документации](../scripts/documentation/README.md).

## Безопасность и персональные данные

- [Аутентификация, MFA и ключи доступа](security/AUTHENTICATION_AND_MFA.md).
- [Защита транспорта, клиента и секретов](architecture/SECURITY_HARDENING.md).
- [Персональные данные в Core](architecture/PRIVACY_COMPLIANCE_CORE.md).
- [Расширение обработки данных модулями](architecture/PRIVACY_MODULE_CONTRIBUTORS.md).
- [Хранение, ограничения и уничтожение](architecture/RETENTION_ERASURE.md).
- [Инвентарь данных Core](privacy/CORE_DATA_INVENTORY.md).
- [Граница данных Commercial](privacy/CONTROL_PLANE_PRIVACY.md).
- [Резидентность данных](privacy/DATA_RESIDENCY.md).
- [Согласие на распространение](privacy/DISTRIBUTION_CONSENT.md).
- [Матрица безопасности ИСПДн](privacy/ISPDN_SECURITY_MATRIX.md).
- [Свидетельства уничтожения](privacy/PERSONAL_DATA_DESTRUCTION_EVIDENCE.md).
- [Ответ на запрос об обработке](privacy/PROCESSING_INFORMATION.md).
- [Обработчики и передача](privacy/PROCESSORS_AND_TRANSFERS.md).
- [Политика промышленной обработки](privacy/PRODUCTION_PROCESSING_POLICY.md).
- [Конфигурация приватности при развёртывании](../deployment/privacy/README.md).

## Лицензии и вклад в проект

- [Компоненты сторонних авторов](../THIRD_PARTY_NOTICES.md).
- [Оформление и происхождение иконок](../apps/frontend/src/shared/ui/icons/NOTICE.md).
- [Лицензия шрифтов OFL 1.1](licenses/OFL-1.1.ru.md).
- [Правила изменений в репозитории](../AGENTS.md).
