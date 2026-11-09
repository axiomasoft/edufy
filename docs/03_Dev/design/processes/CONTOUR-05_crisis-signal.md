---
tags: [edufy, design, contour, crisis, moderation, notifications]
created: 2026-10-28
status: draft
item: P5.5
---

# CONTOUR-05 — кризисный сигнал (Moderation / AI → School → Identity → родительский или штатный inbox)

Контур одного кризисного сигнала. Новых имён операций и событий нет. Используются существующие события `moderation.crisis.manual_required`, `moderation.crisis.fork_failed`, `aicore.crisis.detected` и `notifications.crisis.inbox_delivered`, а также операции `school.audience.resolve` и `identity.contacts.resolve`. Категория уведомления — `crisis`, обязательная (crisis floor), канал только `in_app`. Критерии доставки и открытые пункты P1–P3 берутся из `docs/05_AI/crisis-delivery-predicates.md`; этот документ его не меняет. Происхождение «prescreen → AI → Notifications» остаётся открытым (P1–P3), здесь оно не заявлено закрытым.

Содержимое кризиса — тело сообщения, фрагмент AI, комментарий жалобы — не входит в логи, алерты, payload outbox и тексты исключений.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| Moderation | Принимает ручной сигнал (жалоба `danger`, решение модератора), при риске в prescreen делает необязательный fork к AI; пишет сигнал и аудит | `ManualCrisisEscalation`, `CrisisFork`, события `moderation.crisis.manual_required`, `moderation.crisis.fork_failed` |
| ai AiCore | Необязательный участник. Фиксирует кризис и принимает ответный receipt от Notifications | `aicore.crisis.detected`, `notifications.crisis.inbox_delivered` |
| school | Текущая аудитория: законные представители ученика или действующие admin/director школы | `school.audience.resolve` |
| identity | Текущий контакт и канал `in_app` для каждого получателя | `identity.contacts.resolve` |
| notifications | Принимает сигнал как намерение, после коммита читает владельцев и одной транзакцией пишет все inbox, receipt и дедупликацию | `RecordCrisisInbox`, `DeliverCrisisInbox`, `RecordManualCrisisInbox`, `DeliverManualCrisisInbox` |

Ребра FSM здесь не вводятся: контур использует уже описанные процессы `sanctions.*` и `complaint.*` Moderation. Фиксация сигнала в этих процессах не меняет статус жалобы.

## Последовательность

1. Жалоба с причиной `danger` или решение модератора вызывает `ManualCrisisEscalation`. `RecordManualCrisisSignal` в той же транзакции пишет сигнал и событие `moderation.crisis.manual_required` (только `report_id` и `trigger_source`). Повтор для той же жалобы второго события не создаёт.
2. После коммита, вне транзакции, Moderation пробует передать сигнал AI через `CrisisReporter`. Пока AI не подключён, порт — заглушка `AiCrisisReporter`: `CapabilityUnavailable` до сети. Отказ пишется аудитом `moderation.crisis.manual_without_ai`; человеческий путь не прерывается.
3. Альтернативный вход: prescreen с меткой `crisis_risk` запускает `CrisisFork` после вердикта. Вердикт `allow`/`hold`/`reject` не меняется. Сбой fork пишет предупреждение `moderation.crisis_fork_failed` и событие `moderation.crisis.fork_failed` (`school_id`, `prescreen_task_id`, `surface`).
4. Notifications принимает `manual_required` или `aicore.crisis.detected` как `DeferredIntent` под замком доставки: читать School и Identity на этом шаге нельзя. Допустимы только поля сигнала; лишнее поле (например `transcript_fragment`) или платформенный scope отклоняют сигнал до намерения.
5. `Deliver…Inbox.execute()` вне SQL-транзакции читает текущую аудиторию (`school.audience.resolve`) и контакты (`identity.contacts.resolve`). Нужны все получатели: `active`, `in_app`, `canonical_account_id` равен запрошенному.
6. Одна транзакция пишет inbox каждому получателю, receipt `notifications.crisis.inbox_delivered` (для AI-пути) и переводит намерение в `confirmed`. Повторная доставка тех же событий ничего не пишет.

## Инварианты

- Ручной сигнал фиксируется и доходит до inbox без AI и без Commerce.
- Inbox обязателен: отключённые push/email/sms и дайджест не отменяют `in_app` (crisis floor).
- Нет текущего доказательства получателей (School недоступен или не настроен, пустая аудитория, отозванный или слитый контакт) — нет ни одного inbox, нет receipt, намерение `uncertain`. Получатель не выдумывается и не берётся из устаревшего списка.
- Inbox всех получателей, receipt и подтверждение намерения откатываются вместе; потерянный ACK коммита не повторяет эффект.
- Вызов чтения владельцев внутри открытой SQL-транзакции отклоняется (`LogicException`).
- Содержимое кризиса не попадает в лог, исключение, outbox-алерт и payload. Данные inbox — только идентификаторы (`event_id`, `report_id` или `crisis_event_id`, `student_id`).
- Сбой fork не меняет вердикт prescreen.

## Отказы

| Отказ | Результат | Где доказано |
|---|---|---|
| AI не подключён при ручном сигнале | Сигнал и аудит есть, inbox выдан | `modules/moderation/Moderation/tests/Feature/CrisisWithoutAiTest.php`, `ManualCrisisContourTest.php`, `NativeManualCrisisInboxTest.php` |
| Отзыв контакта у модератора, затем актуальный состав School | `uncertain`, затем доставка текущему составу | `modules/moderation/Moderation/tests/Feature/ManualCrisisContourTest.php` |
| School недоступен, пустая аудитория, отозванный или слитый контакт | Ни inbox, ни receipt; `uncertain`; после восстановления одна доставка | `modules/notifications/Notifications/tests/Feature/Contours/CrisisDeliveryContourTest.php`, `NativeCrisisInboxTest.php`, `NativeManualCrisisInboxTest.php` |
| School не настроен | Заглушка `SchoolCrisisStakeholderReader`, нет inbox и receipt; лог содержит только `event_id` и класс исключения | `CrisisDeliveryContourTest.php`, `NativeCrisisInboxTest.php` |
| Сигнал с лишним полем содержимого или без школы | Отклонён до намерения; содержимого нет ни в тексте, ни в логе, ни в строках | `CrisisDeliveryContourTest.php`, `NativeCrisisInboxTest.php` |
| Сбой fork к AI | Вердикт сохранён, одно событие `fork_failed`, содержимого в логе и payload нет | `modules/moderation/Moderation/tests/Feature/Contours/CrisisSignalContourTest.php`, `NativeRootCrisisPredicatesTest.php` |
| Закрытый `CrisisReporter`, ручной сигнал | `CapabilityUnavailable` без содержимого; payload outbox содержит только `report_id`, `trigger_source` | `CrisisSignalContourTest.php` |
| Откат receipt, потерянный ACK, вызов в транзакции | Эффект не дублируется, намерение не теряется | `NativeCrisisInboxTest.php`, `NativeManualCrisisInboxTest.php` |

Исходная цепочка prescreen → AI → Notifications с общим студенческим контекстом не доказана: у замороженного `moderation.prescreen.request` нет студенческого контекста (P1 / Q08), полномочия AI-handoff отложены (P2). Контур этого не закрывает.

## Наблюдаемость

- Fork: предупреждение `moderation.crisis_fork_failed` с `school_id`, `prescreen_task_id` и `message` исключения; событие `moderation.crisis.fork_failed`.
- Доставка: предупреждение `notifications.crisis.inbox_unresolved` или `notifications.manual_crisis.inbox_unresolved` с `event_id` и классом исключения, без текста исключения.
- Состояние намерения `carrier_intents`: `pending`, `uncertain`, `confirmed`; число `unresolved` возвращает `execute()`.
- Receipt `notifications.crisis.inbox_delivered` с областью школы; для ручного сигнала receipt не создаётся.
- Аудит `moderation.crisis.manual_without_ai` показывает пропущенную передачу AI.
- Тест канала `testing` читает журнал настоящим обработчиком Monolog и содержит контрольную запись с содержимым: чистый прогон доказательный.

## Безопасность

- Содержимое кризиса остаётся в источнике (жалоба, сообщение) и в AI при его наличии. В outbox, inbox, receipt, логе и исключении только идентификаторы.
- Получатели определяются владельцами в момент доставки; payload сигнала не может подставить `recipient_ids` или платформенный scope.
- Чтения School и Identity идут вне SQL-замков; отказ владельца оставляет намерение, а не создаёт частичный результат.
- `message` исключения fork попадает в лог предупреждения дословно. Закрытые порты отдают только имя возможности. Если адаптер AI когда-либо будет включать текст в исключение, его нужно проверить этим же тестом.
- Прочтение получателем не доказывается: засчитывается сохранённый inbox, а не прочтение.
