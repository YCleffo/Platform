# План развития Platform

## PLATFORM_22_R4 · Universal Messenger

Единый Messenger использует `/api/chat`, `chat.*` и общие средства просмотра файлов. В накопленной истории перед удалением таблиц Education миграция сверяет участников, сообщения, вложения, реакции и позиции чтения. Приёмка включает обновление с историческими данными, несколько пользователей в браузере, восстановление WebSocket и проверку прав после отзыва доступа. [Архитектура Chat](../architecture/CHAT_ARCHITECTURE.md)

## PLATFORM_22_R5 · Уведомления и Realtime

Оболочка открывает общую панель и историю. Модули используют один API, общую очередь Web Push и персональные события Realtime. Доставка Control Plane зависит от проверенной связи между коммерческим аккаунтом и получателем Core. Выпуск требует подтверждения фактической доставки Web Push на desktop, Android и iOS PWA и прохождения всех 19 проверок Platform CI на одном коммите. [Notifications](../architecture/NOTIFICATIONS.md) · [Feature Matrix](../audits/PLATFORM_22_FEATURE_MATRIX.md)

## Границы модулей

- Core управляет идентичностями, организациями, правами, настройками и общими пользовательскими сервисами.
- Commercial управляет подписками, оплатой, развёртываниями и биллингом. Учебные данные принадлежат Education. [Commercial](../architecture/COMMERCIAL_CONTROL_PLANE.md)
- Education включает учебные сценарии, Activity, файлы ученика и класс. Развёртывание модуля опционально. [Education](../architecture/EDUCATION_BACKEND.md)
