---
tags: [edufy, design, contour, enrollment]
created: 2026-10-28
status: draft
item: P5.1
---

# CONTOUR-01 — зачисление (Showcase → school.enrollment.activate → Contingent → событие)

Контур одной операции `school.enrollment.activate` и одного события `contingent.enrollment.activated`.
Новых имён нет: ребро FSM — `enrollment.activate` (`FSM-01_student-enrollment.md`).
Системный прогон нескольких сервисов в этот документ не входит.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| public Showcase | Вызывает активацию только для заявки `approved` и помечает её `enrolled` после подтверждённого ответа | `Showcase\Application\Ports\School\EnrollmentService`, `HttpEnrollmentService` |
| school Contingent | Владелец решения: ребро `enrollment.activate`, зёрна школы и класса, аудит, outbox | `school.enrollment.activate` |
| notifications | Потребитель `contingent.enrollment.activated` (`apps/notifications/service.json`) | маршрут `event-routing.php`: категория `enrollment`, аудитория `student` |

Роли, которым ребро разрешено: школьный админ и секретарь той же школы. Учитель, директор и методист ребро не проводят.

## Последовательность

1. Заявка витрины уже в `approved`. `ActivateRequest` вызывает `school.enrollment.activate` в scope `purpose=enrollment.activate`.
2. Contingent проводит ребро `enrollment.activate`: школьное зерно `active`, для очной формы — классное зерно, аудит `enrollment.activate`, одна строка outbox `contingent.enrollment.activated` (версия 1).
3. Полезная нагрузка события: `enrollment_id`, `student_id`, `education_form`, `entry_basis` (`initial` или `re_enrollment`), при классе ещё `class_enrollment_id`. Поля `recipient_ids` в контракте события нет.
4. Notifications принимает имя в таблице маршрутов. Живой `RouteDomainEventListener` до маршрутизации требует capability `notifications.events.route`. Сейчас она `available: false`, поэтому слушатель отказывает и уведомление не пишет.

Повтор того же `operation_id` с тем же телом — ответ владельца и прежняя строка outbox, без второго события.
Неизвестный исход вызова (timeout, unavailable) не переводит заявку в `enrolled` и сам по себе новый intent не создаёт.

## Инварианты

- Одна активная школьная запись на пару ученик+школа. Повтор — отказ `active-school-enrollment-exists`, второй строки события нет.
- Запись статуса зачисления только через именованное ребро. Прямой `UPDATE` вне ребра запрещён.
- Аудит, зёрна и outbox одной транзакции: сбой аудита или публикации снимает все три.
- Заявка витрины становится `enrolled` только после подтверждённого `EnrollmentData` с тем же учеником, школой, формой и датой.
- Потребитель не выводит адресата из `student_id`. Пока capability маршрута закрыта, событие не создаёт строку `notifications`.

## Отказы

| Отказ | Где доказано |
|---|---|
| Повторная активная пара, чужая школа, пустой контекст, неверные ученик/форма/дата/класс | `modules/school/Contingent/tests/Feature/Enrollment/ActivateEnrollmentTest.php` |
| Откат при сбое аудита, outbox или внешней транзакции; запись вне ребра `enrollment.activate` | тот же файл |
| HTTP: второй эпизод, replay того же `operation_id`, конфликт тела, потеря права перед replay, отказ политики, чужой scope, битое тело, нет bearer | `modules/school/Contingent/tests/Feature/Boundary/EnrollmentActivateWireTest.php` |
| Ровно одно `contingent.enrollment.activated` на успех; отказ и replay не добавляют второе | `modules/school/Contingent/tests/Feature/Contours/EnrollmentContourTest.php` |
| Timeout, unavailable, reject, stale и битый ответ клиента не становятся успехом и не ретраятся новым intent | `modules/public/Showcase/tests/Unit/OwnerWireAdaptersTest.php` |
| Неизвестный исход не финализирует заявку; повтор после успеха владельца второй раз не вызывает | `modules/public/Showcase/tests/Feature/Contours/EnrollmentActivationContourTest.php` |
| Маршрут категории `enrollment` / аудитории `student`; `recipient_ids` не расширяются до родителей | `modules/notifications/Notifications/tests/Feature/Routing/EventRoutingRegistryTest.php` |
| Закрытая capability `notifications.events.route`: слушатель отказывает, повтор тоже, строк уведомлений нет | `modules/notifications/Notifications/tests/Feature/Contours/EnrollmentNotificationContourTest.php` |

Сквозная доставка родителю через живые сервисы — `EnrollmentAcceptanceTest.php`, статус ledger `pending:cross-owner.runtime-scenario-acceptance`. Это не доказательство этого контура.

## Наблюдаемость

- Команда несёт `operation_id` и `correlation_id`; replay отвечает заголовком `Edufy-Idempotent-Replay: true`.
- Аудит: действие `enrollment.activate`, актор и школа.
- Outbox: `name=contingent.enrollment.activated`, `schema_version=1`, payload без посторонних полей.
- Отказ потребителя — `CapabilityUnavailable` операции `notifications.events.route`, без строки уведомления.

## Безопасность

- Вызов `school.enrollment.activate` принимает bearer вызывающего `public` и только эту операцию. Чужой вызывающий, пустой bearer и platform-scope — отказ, записей нет.
- Scope команды: `type=school`, `owner=school`, id школы заявки, `purpose=enrollment.activate`.
- Политика ребра читает активную должность админа или секретаря в этой школе. После снятия должности сохранённый успех replay не отдаёт.
- Уведомление не создаётся из `student_id` и не создаётся, пока маршрут событий не допущен capability.
