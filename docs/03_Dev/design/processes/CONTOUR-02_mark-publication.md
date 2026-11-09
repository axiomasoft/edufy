---
tags: [edufy, design, contour, journal, marks]
created: 2026-10-28
status: draft
item: P5.2
---

# CONTOUR-02 — публикация оценки (Journal → outbox `journal.mark.published` → Analytics/Notifications)

Контур одного события `journal.mark.published` версии 1. Новых имён нет: класс события — `Journal\Domain\Events\MarkRecorded`, запись — существующий `Journal\Contracts\MarkWriter::record`. В `apps/school/service.json` нет HTTP-операции записи оценки, поэтому replay `operation_id` к этому контуру не относится. Системный прогон нескольких сервисов в этот документ не входит.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| school Journal | Владелец факта: `CurrentMarkWriter::record` проводит политику, пишет оценку и одну строку outbox | `journal.mark.published` v1, payload `mark_id` + `student_id` |
| school Analytics | Подписчик реестра `analytics.digest_project`: `DigestSubscriber` читает уже записанное событие | то же имя и версия 1 |
| notifications | Потребитель имени (`apps/notifications/service.json`) | `event-routing.php`: категория `grades`, аудитория `student`, `entity_field=mark_id`, `visibility=mark` |

Запись разрешена учителю этого преподавания и администратору или директору той же школы. Чужой учитель, секретарь и методист оценку не ставят, если они не учитель этого преподавания.

## Последовательность

1. `MarkWriter::record` открывает транзакцию школы. `JournalPolicy::write` (для урока — `writeSession`) читает должность в этой школе. Дальше создаётся строка оценки `source=manual` и `JournalEvents` публикует `MarkRecorded`.
2. В `carrier_outbox` появляется одна строка: `name=journal.mark.published`, `schema_version=1`, `owner_module=journal`, актор `user` с id записавшего. Payload — ровно `mark_id` и `student_id`. Подписчики реестра: `notify.route_event`, `analytics.digest_project`.
3. Исправление идёт отдельным вызовом `MarkWriter::correct` и отдельным событием `journal.mark.corrected` (`mark_id` новой версии, `corrects_mark_id`, `student_id`). Вторую строку `journal.mark.published` оно не пишет.
4. Analytics принимает конверт в `DigestSubscriber::handle`, если версия 1 и в payload есть `student_id`. Повтор того же `event_id` дайджест не меняет.
5. Notifications держит имя в таблице маршрутов. Живой `RouteDomainEventListener` до маршрутизации требует capability `notifications.events.route`. Сейчас она `available: false`, поэтому слушатель отказывает и строку `notifications` не пишет.

Сбой публикации outbox откатывает оценку и строку события вместе. Адаптер `notifications.intents.submit` (`HttpNotificationIntent`) на этом пути не вызывается: `record` его не использует.

Полей `recipient_ids` в контракте события нет. Аудитория `student` без этого списка не собирает получателя из `student_id`.

## Инварианты

- Одна успешная запись — одна строка `journal.mark.published` версии 1. Payload не шире контракта и содержит id созданной оценки и ученика.
- Отказ политики не создаёт ни оценку, ни эту строку.
- Аудит здесь не отдельное ребро FSM: побочный эффект записи — сама строка оценки и outbox одной транзакции. Сбой outbox снимает оба.
- Исправление не публикует оценку второй раз. Соседнее событие — только `journal.mark.corrected`.
- Потребитель не выводит адресата из `student_id`. Пока capability маршрута закрыта, событие не создаёт строку `notifications`.
- Повтор доставки того же конверта в дайджест не меняет уже записанный `ParentDigest`.

## Отказы

| Отказ | Где доказано |
|---|---|
| Чужая шкала, недопустимое значение, чужой учитель; администратор той же школы проходит | `modules/school/Journal/tests/Feature/Marks/JournalWorkflowTest.php` |
| Сбой outbox откатывает оценку и не оставляет `journal.mark.published` | тот же файл |
| Ровно одна строка `journal.mark.published` на запись; отказ политики не публикует; исправление оставляет одну публикацию и одну строку `journal.mark.corrected` | `modules/school/Journal/tests/Feature/Contours/MarkPublicationContourTest.php` |
| Дайджест: спор прячет `last_mark_at`; повтор того же события идемпотентен | `modules/school/Analytics/tests/Feature/ParentDigestTest.php` |
| Имя есть в таблице маршрутов среди соседних событий журнала | `modules/notifications/Notifications/tests/Feature/Routing/EventRoutingRegistryTest.php` |
| Маршрут категории `grades` / аудитории `student` с `mark_id`; `recipient_ids` нет, родители из `student_id` не появляются | `modules/notifications/Notifications/tests/Feature/Contours/MarkNotificationContourTest.php` |
| Закрытая capability `notifications.events.route`: слушатель отказывает, повтор тоже, строк уведомлений нет | тот же файл |

Сквозной compose Journal → Notifications в этот контур не входит.

## Наблюдаемость

- Outbox: `name=journal.mark.published`, `schema_version=1`, `actor_type=user`, `actor_id` записавшего, payload без посторонних полей.
- Исправление видно отдельной строкой `journal.mark.corrected`, а не второй публикацией.
- Отказ потребителя — `CapabilityUnavailable` операции `notifications.events.route`, без строки уведомления.
- Дайджест читает `student_id` и школу конверта; текст оценки в событие не входит.

## Безопасность

- Политика записи читает активные должности в школе предмета. Чужой учитель той же школы получает отказ, строка события не появляется.
- Контракт события несёт только `mark_id` и `student_id`. Значение оценки, комментарий и `recipient_ids` в outbox этой публикации не пишутся.
- `ResolveRecipients` для аудитории `student` возвращает только явно переданный список `recipient_ids`. Без него список пуст, родители не достраиваются.
- Уведомление не создаётся, пока `notifications.events.route` закрыта. Повтор отказа тоже ничего не пишет.
