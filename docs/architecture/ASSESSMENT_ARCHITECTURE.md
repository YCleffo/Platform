# Оценивание и банк вопросов

Русский · [English](ASSESSMENT_ARCHITECTURE.en.md)

Конструктор, прохождение и результаты тестов принадлежат движку Activity. Education использует тот же контракт, что другие плагины. Отдельного API тестов Education нет.

## API

- `GET/POST /api/activity/items` и `GET/PUT /api/activity/items/{id}` — список и редактирование активностей. В списке доступны `questionsCount`, `attemptsCount` и `avgScore`.
- `GET /api/activity/items/{id}/versions` и `POST /api/activity/items/{id}/duplicate` — история неизменяемых версий и копирование.
- `POST /api/activity/items/{id}/assignments` — назначение группе, ученику или домашнему заданию.
- `POST /api/activity/items/{id}/attempts` — начало попытки. Маршруты попытки обслуживают черновик, сдачу и результат.
- `/api/activity/question-bank` — банк вопросов. `/api/activity/attempts/{id}/review` — ручной пересмотр результата.

Плагин выбирается через `pluginCode: "platform-assessment"`. При `EDUCATION_ENABLED=1` проверяются членство в организации, доступ ученика к своей попытке и права преподавателя.

## Данные

| Таблица | Назначение |
| --- | --- |
| `activity.items` | Описание, статус и активная версия |
| `activity.versions` | Неизменяемые снимки `content.questions`, срока, числа попыток, проходного балла и правил проверки и показа ответов |
| `activity.question_bank` | Переиспользуемые вопросы, категории, теги, сложности, ответы и пояснения |
| `activity.attempts` | Состояние, версия записи, ответы, телеметрия, итог и заметки ручной проверки |
| `activity.assignments` | Назначения группам, ученикам и домашним заданиям |

Миграции `002_activity_consolidation.sql` и `004_activity_final_consolidation.sql` перенесли прежние версии, попытки и банк из `education.assessment_*`, сохранив идентификаторы и историю. Работающие маршруты не читают старые таблицы.

## Конструктор и версии

`AssessmentConstructor.vue` собирает редактор. Черновики, изменения, сохранение и защита несохранённых правок находятся в `useAssessmentEditorModel.ts`, `useAssessmentQuestions.ts`, `useAssessmentPersistence.ts` и `useUnsavedChangesGuard.ts`. Общие части — `AssessmentEditorHeader.vue`, `AssessmentMetadataForm.vue`, `AssessmentQuestionList.vue`, `AssessmentQuestionCard.vue`, `AssessmentSettingsPanel.vue`, `AssessmentVersionPanel.vue` и `AssessmentPreviewPane.vue`.

Один типизированный реестр выбирает редактор вопросов. `single_choice` и `multi_choice` используют общий редактор вариантов. Редактор, предпросмотр, прохождение и результаты работают с одной моделью.

Черновик редактируется через `activityApi`. Публикация создаёт неизменяемую версию. Старая попытка сохраняет свой `versionId`, вопросы, ответы и оценки. Дубликат становится новым черновиком.

## Прохождение и оценка

Движок выдаёт упражнение без `answerKey` и `explanation`, пока правила `revealAnswersPolicy` не разрешат показ результата.

| Тип вопроса | Проверка |
| --- | --- |
| `single_choice` | Совпадение ID варианта |
| `multi_choice` | Совпадение набора вариантов |
| `true_false` | Равенство логического значения |
| `short_text` | Сравнение после удаления крайних пробелов без учёта регистра |
| `numeric` | Абсолютная разница в пределах допуска |
| `matching`, `ordering` | Точное совпадение пар или порядка |
| `long_text` | Ручная проверка |

При записи проверяются `revision` и серверный срок. Просроченный черновик или ответ отклоняется. Ручная проверка сохраняет альтернативную оценку и примечания в той же попытке.

## Результаты и домашние задания

`/api/activity/attempts/{id}` и экран результатов показывают один канонический итог. На него же опирается журнал преподавателя, учащегося и родителя. `HomeworkAttemptLinker` сопоставляет попытку назначению и отмечает завершение домашнего задания.
