# Отправка писем Core

Русский · [English](README.en.md)

Модуль вызывает `EmailService::queue` с `QueueEmailCommand` в транзакции своей операции. Сервис добавляет `communication.email.requested` в `core.outbox_events`. Команда `php yii communication:process-email` обрабатывает очередь. Публичного HTTP-метода отправки произвольных писем нет.

Поле `locale` содержит тег BCP 47, например `ru-RU` или `en-US`. Перед записью сервис нормализует `ru` и `en` и выбирает поддерживаемую локаль. [Контракт событий, выбор языка и обработка ошибок](../../../../../../docs/architecture/COMMUNICATION.md).
