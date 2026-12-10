# Универсальный движок Activity

Русский · [English](ACTIVITY_ENGINE_V3.en.md)

Activity — общая среда для тренажёра печати, устного счёта, логических заданий, упражнений на память и тестов. Education и домашние задания используют `/api/activity`, а не реализуют эти упражнения отдельно.

## Контракт плагинов

Каждый вид активности реализует [ActivityPluginInterface](ACTIVITY_PLUGIN_CONTRACT.md) из `App\Activity\Application`. Плагин определяет код, версию, название, категорию, возможности, схему настроек и допустимые параметры свободной практики. `generateExercise(config, seed, content)` воспроизводимо формирует упражнение на сервере. `evaluate(config, exercise, submission, telemetry, content)` рассчитывает итог, метрики, детализацию и необходимость ручной проверки.

`ActivityPluginRegistry` хранит один плагин на код.

| Код | Плагин | Категория |
| --- | --- | --- |
| `platform-typing` | `TypingActivityPlugin` | Печать |
| `platform-math-sprint` | `MathSprintActivityPlugin` | Математика |
| `platform-logic` | `LogicActivityPlugin` | Логика |
| `platform-memory` | `MemoryActivityPlugin` | Память |
| `platform-assessment` | `AssessmentActivityPlugin` | Оценивание |

Псевдонимов нет. Старые коды заменены миграцией `education/016_platform_brand.sql`. Настройки определяет схема плагина: для печати — `timeLimitSeconds`, `language`, `mode`, `difficulty`, `maxAttempts`; для логики — `rounds`, `difficulty`, `language`, `maxAttempts`. Миграции `activity/005_activity_config_canonical.sql` и `education/030_activity_config_canonical.sql` обновили сохранённые конфигурации. Устаревшие `durationSeconds`, `roundCount` и `mode: phrases` отклоняются с `422 invalid_input`.

## Хранение попыток

- `activity.items` хранит описание активности и активную версию в организации.
- `activity.versions` хранит неизменяемые опубликованные настройки, содержимое и правила.
- `activity.assignments` связывает активность с группой, учеником или домашним заданием и может переопределять часть настроек.
- `activity.attempts` хранит состояние участника, ответы, снимок упражнения, телеметрию, результат и ручную проверку.
- `activity.question_bank` хранит общие вопросы организации.

Создание, черновик и сдача попытки используют серверное время, оптимистичную версию записи, идемпотентность и лимиты назначения. До разрешённой публикации результата ключи ответов недоступны участнику.

## Владельцы реализации

`ActivityEngineService` — прикладная граница. `ActivityAuthoringService` владеет активностями, версиями, копированием и назначениями. `ActivityAttemptService` отвечает за создание, черновики и чтение попыток. `ActivityGradingService` рассчитывает, пересматривает, публикует и аннулирует результаты. Банк вопросов, аналитика и каталог плагинов выделены в отдельные службы.

`ActivityAccess` проверяет права доступа к записям. `ActivityAttemptRows` содержит общие SQL-операции истечения срока и завершения. Транзакция, проверка версии, идемпотентность и публикация событий после фиксации принадлежат конкретной операции.

`ActivityRunnerView.vue` использует один таймер `useActivityCountdown.ts` и показывает упражнение через `activityRunnerPlugins.ts` и `ActivityRunnerStage.vue`. Черновики сохраняются через одну очередь с задержкой и одним активным запросом. Интерфейс игнорирует ответы от предыдущего запуска или со старой версией. Конструктор, прохождение и результаты используют общие компоненты плагина.

## API и доступ

`/api/activity` обслуживает плагины, активности, версии, назначения, попытки, результаты, аналитику, банк вопросов и получателей заданий. Права — `activity.use`, `activity.create`, `activity.assign`, `activity.review` и `activity.manage`.

При `EDUCATION_ENABLED=1` действует `EducationActivityDomainPolicy`. Права Activity проверяются вместе с членством и учебной ролью. `HomeworkAttemptLinker` связывает результат с назначением домашнего задания, не выполняя оценивание повторно.

## Новый плагин

Реализуйте общий интерфейс в `App\Activity\Infrastructure\Plugins`, зарегистрируйте устойчивый уникальный код и задайте схему настроек. Добавьте проверки воспроизводимости генерации, оценки, сокрытия ответов и валидации. Пользовательский плагин добавьте в каталог и документацию.
