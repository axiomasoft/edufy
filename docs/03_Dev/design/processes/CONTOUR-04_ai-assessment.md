---
tags: [edufy, design, contour, ai, journal, assessment]
created: 2026-10-28
status: draft
item: P5.4
---

# CONTOUR-04 — AI-проверка (Journal → ai.runs → consent/entitlement/reservation → предложение → подтверждение учителем)

Контур одной проверки домашнего задания. Новых имён нет. Журнал зовёт уже существующие `ai.runs.request`, `ai.runs.read` и `ai.runs.decide`. Платный прогон держит кредит через `commerce.reservations.reserve`, `commerce.reservations.capture` и `commerce.reservations.status`. Право агента — `commerce.entitlements.check`. Согласие ученика на `personal_data` — `identity.consent.read`. Агент — `homework_check`, цена берётся из каталога AI. Системный прогон нескольких сервисов в этот документ не входит.

Пока у журнала нет контекста вызова, порты `AgentRunner`, `AgentTaskReader` и `TaskConfirmation` — заглушки `Unavailable`. Они бросают `CapabilityUnavailable` до сети. Провайдер в проверке контура — `AICORE_LLM_DRIVER=fake`. Резерв — double `commerce.reservations.*`, не локальная реализация денег.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| school Journal | Просит проверку и, после предложения, подтверждает её учителем преподавания | `RequestAiCheck`, `AiCheckPortAdapter`, `ConfirmAiCheck`; клиент `HttpAgentRuns` |
| ai AiCore | Принимает прогон, проверяет право и согласие, резервирует кредит, пишет предложение и ждёт того, кто запустил | `ai.runs.request`, `ai.runs.read`, `ai.runs.decide` |
| commerce | Говорит, включён ли агент, и держит резерв до capture | `commerce.entitlements.check`, `commerce.reservations.reserve`, `commerce.reservations.capture`, `commerce.reservations.status` |
| identity | Текущее согласие `personal_data` школы на ученика, если в запросе есть `student_id` | `identity.consent.read` |

Ребро журнала после подтверждения — `submission.review_ai`, затем `submission.return`. Ребро AI на предложение — `task.await_confirmation`; принятие инициатором — `task.confirm` и `task.complete`. Чужой актор предложение не принимает.

## Последовательность

1. Сдача уже в `submitted` или `ai_checked`. Режим `ai.homework_check_mode` равен `on_teacher_request` для ручного запроса и `auto_on_submit` для запроса со сдачи. `off` прогон не запускает.
2. `AiCheckPortAdapter` сначала коммитит намерение. Вызов `ai.runs.request` идёт только после SQL-транзакции, с тем же `operation_id`. Неизвестный ответ помечает намерение `unknown` и не создаёт новый intent.
3. `StartAgentRun` снаружи транзакции читает entitlement. Если в запросе есть `student_id`, читает текущее согласие `personal_data` и отсутствие стирания. Платная цена открывает `RunIntentGate`: строка намерения, затем `commerce.reservations.reserve` с `purpose=ai.run:homework_check`. Отказ или тишина резерва задачу не создаёт.
4. Воркер с `AICORE_LLM_DRIVER=fake` пишет черновик `preview` (`ai_suggested_value` `5`). Capture подтверждён — задача `awaiting_confirmation`, предложение не attested. Потерянный capture оставляет `output` пустым.
5. Журнал читает `ai.runs.read`. Пока прогон ждёт подтверждения, зеркалит preview в сдачу и проводит `submission.ai_checked`. Повтор того же `operation_id` второй прогон не открывает.
6. Учитель вызывает `ConfirmAiCheck`. Команда читает предложение и зовёт `ai.runs.decide` (`decision=confirm`) внутри своей SQL-транзакции, затем пишет одну оценку `ai_confirmed` и возвращает сдачу. Шасси не выпускает wire-вызов из открытой транзакции: настроенный `HttpAgentRuns` здесь получает отказ и оценка не появляется. Принятие самим AI (`ConfirmAgentRun`) делает только инициатор, без второго capture и без записи в журнал. Живой путь «одна оценка и прежний preview» в одном процессе доказан локальными фактами владельца, не этим wire-вызовом.

Повтор `ai.runs.decide` с тем же `operation_id` и тем же телом — ответ владельца, без второй оценки. Другое тело того же id — `idempotency_conflict`.

## Инварианты

- Нет текущего согласия `personal_data` или агент выключен entitlement — нет задачи и нет резерва.
- Неподтверждённый резерв (`timeout`, `unavailable`, отказ) не создаёт задачу и не публикует предложение.
- Один `operation_id` — одна задача. Другое тело того же id задачу не подменяет.
- Пока capture не подтверждён, `output` пуст и прогон не attested.
- Подтверждённое предложение не меняет `output`. Второй capture на подтверждении инициатора не уходит.
- `ai.runs.decide` сам по себе не пишет строку `jrn_marks`. `ConfirmAiCheck` с проводным клиентом из открытой транзакции тоже не пишет её.
- Оценка `ai_confirmed` в живом командном пути журнала ровно одна, preview сдачи остаётся прежним. Это локальные факты владельца, не double `ai.runs`.

## Отказы

| Отказ | Где доказано |
|---|---|
| Нет согласия, агент выключен, резерв `timeout` или `unavailable`: задачи нет | `modules/ai/AiCore/tests/Feature/Contours/AiAssessmentContourTest.php` |
| Успешный резерв и fake-провайдер: одно неаттестованное предложение `5`; повтор операции и чужое тело | тот же файл |
| Потерянный capture не открывает `output` | тот же файл |
| Инициатор подтверждает, `output` не меняется, резерв остаётся `captured`; чужой актор не подтверждает | тот же файл. Один capture без повтора на подтверждении — `modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php`. Снятое согласие — `modules/ai/AiCore/tests/Feature/Run/ProposalBoundaryTest.php` |
| Клиент `commerce.reservations.*`: отказ, дубликат, timeout, неверный статус | `modules/ai/AiCore/tests/Unit/Clients/Commerce/HttpCommerceReservationsTest.php` |
| Клиент согласия и entitlement по отдельности | `modules/ai/AiCore/tests/Feature/Run/ConsentClientTest.php`, `modules/ai/AiCore/tests/Feature/Run/AgentEntitlementsClientTest.php` |
| Неизвестный ответ журнала, повтор замороженного намерения, сбой preview, чужая задача на один `operation_id` | `modules/school/Journal/tests/Feature/Homework/HomeworkAiRequestTransactionTest.php` |
| Режим `off` не зовёт прогон; `on_teacher_request` и `auto_on_submit` зеркалят только ответ владельца | `modules/school/Journal/tests/Feature/Homework/NativeHomeworkAcceptanceTest.php` |
| Одна оценка `ai_confirmed`, preview не переписан, откат журнала не отменяет уже ответивший AI | `NativeHomeworkAcceptanceTest.php`, `modules/ai/AiCore/tests/Feature/HomeworkCheck/HomeworkCheckE2eTest.php` |
| Закрытые порты журнала не подтверждают, не отклоняют и не снимают проверку | `modules/school/Journal/tests/Feature/Homework/NativeHomeworkOwnerBoundaryTest.php` |
| Настроенный `ai.runs.read` видит предложение; `ai.runs.decide` и `ConfirmAiCheck` из транзакции оценку не пишут; timeout и `unavailable` чтения тоже | `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php` |
| Контекст `ai.runs.request` / `read` / `decide` без сети при пустом URL или чужом scope | `modules/school/Journal/tests/Unit/Clients/Ai/ConfiguredAgentRunsTest.php` |

Сквозной compose Journal → AiCore → Commerce → Identity в этот контур не входит.

## Наблюдаемость

- Резерв идёт с `operation_id` намерения. Повтор того же id не открывает второй резерв.
- Неизвестный резерв остаётся `reserve_unknown` и тем же `operation_id`. Неизвестный capture остаётся `settlement_outcome=unknown`, состояние резерва не становится `captured`.
- Предложение до подтверждения: статус задачи `awaiting_confirmation`, `attested=false`, в preview есть `ai_suggested_value`.
- Отказ проводного клиента журнала — `CapabilityUnavailable`, владелец `ai`, причина с префиксом `wire:`.
- Закрытый порт без контекста — capability `school.ai.agent_task_reader.isAwaitingConfirmation` или `school.ai.task_confirmation.confirm`.

## Безопасность

- Резерв и capture вызываются только вне локальной SQL-транзакции. Чтение платного результата тоже.
- Согласие проверяется до провайдера и снова на принятии, если у задачи есть `student_id`. Исторической записи недостаточно.
- Entitlement читается до резерва и снова до отдачи attested-результата. Локальный каталог агентов сам право не выдаёт.
- Подтверждение AI принимает только `initiated_by`. Журнал дополнительно требует право записи в это преподавание.
- В предложение не подставляется оценка журнала. Оценка `ai_confirmed` появляется только командой журнала после ответа владельца, и проводной вызов из её транзакции до владельца не доходит.
