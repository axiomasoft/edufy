---
type: adr
created: 2026-11-05
status: designed
---

# ADR-009: внутренние школьные процессы у SchoolOrg

## Решение и область

В S.1 ECOSYSTEM-EVOLUTION выбран существующий `SchoolOrg` в service `school` владельцем
трёх новых внутренних процессов: отчёта класса за четверть, характеристики ученика и
подготовки родительского собрания. Он владеет их шаблонами, экземплярами, назначенными
работами, сроками, согласованиями и школьными версиями документов. Это расширение
организационного контекста, который уже владеет классами, периодами, мероприятиями и
участниками. Полный контракт — [23_SCHOOL_PROCESS_OWNERSHIP](../design/23_SCHOOL_PROCESS_OWNERSHIP.md).

Решение завершает **контракт владения S.1**, а не runtime поставку. Новых таблиц, операций,
grants, modules, providers или deployables оно не включает. Реестр остаётся21 context/14 apps;
SchoolOperations и универсальный BPM не создаются. Действуют границы
[ADR-006](ADR-006_apps_per_service_monorepo.md),
[ADR-007](ADR-007_service_cells_target_architecture.md) и
[ADR-008](ADR-008_unified_ai_platform_integration.md).

## Основание в текущем коде

- `SchoolOrg\Domain\Models\SchoolEvent` уже хранит `parent_meeting` и состояние
  `planned/held/cancelled`; `SchoolEventParticipant` хранит RSVP/attendance.
  Это persistence, не готовые authenticated команды процесса или согласование протокола.
- `AiCore\Application\Dictation\ConfirmDictation::confirm` уже создаёт `TchReport` со
  статусом `final`. Его авторское подтверждение сохраняется как существующий факт AiCore.
  S.1 не переименовывает эти записи в черновики и не объявляет их утверждёнными школой.
- `Analytics` владеет производными read models. `SchoolJournalAnalyticsReader` возвращает
  school/day metrics, а `JournalSourceCheckpoints` явно сообщает `completeness=partial`.
  Это не готовый источник полного отчёта class/term.
- `ContentStudio\CntTemplate` используется при создании учебного контента/сценариев;
  он не является шаблоном школьного делопроизводства.
- Government владеет своими агрегатами, annual snapshots и export intents. Контур
  [CONTOUR-08](../design/processes/CONTOUR-08_government-report.md) не предоставляет
  исполнителя teacher quarter report; `government.reports.*` остаются draft contracts.

## Сравнение вариантов

| Вариант | Причина решения |
|:--|:--|
| Расширить SchoolOrg для трёх определённых процессов | Выбран: process scope определяется школой, классом, периодом и мероприятием; организационный факт сохраняется рядом с существующим владельцем. Human-only процесс не зависит от AI task. |
| Развить все процессы в AiCore на основе `tch_reports` | Не выбран: авторская диктовка и школьное утверждение имеют разных субъектов и последствия. Общий процесс собрания потребовал бы переносить существующий event owner или заводить конкурирующий календарный факт. |
| Сделать владельцем Government | Не выбран: внутренний школьный документ и министерский отчёт имеют разную аудиторию и approval authority. Government не получает персональную характеристику по факту своей юрисдикции. |
| Использовать ContentStudio templates/publication | Не выбран: производство учебного материала, legal/age review и school workflow — разные назначения. Публикация материала не подтверждает школьный документ. |
| Назначить Analytics владельцем документов и согласований | Не выбран: первичный author/reviewer/approval history не является восстановимой проекцией исходных фактов. |
| Создать SchoolOperations | Пока не нужен: новый context/каталог добавляет границу без доказанного независимого владельца данных. Три фиксированных процесса помещаются в SchoolOrg; будущий перенос потребует отдельного решения, а не скрытого универсального workflow. |

## Единственный writer и переход

`org_school_events` и участники остаются у SchoolOrg. Будущие команды собрания изменяют
эти записи у того же владельца; отдельной копии календаря или списка RSVP не будет.
Существующие `tch_reports` и `ConfirmDictation` остаются у AiCore без переноса, нового writer
или изменения значения `final`.

Новый школьный документ получает собственное, явно запрошенное школьное утверждение.
Подтверждённый автором AiCore report может стать только атрибутированным входом этой работы
через owner-authorized read, которого сейчас нет. Import не создаёт school approval и
не раскрывает transcript. Связь с источником сохраняет owner/id/version/hash, если источник
способен доказать их; без этого reuse закрыт. Генерация не может одновременно завершить
одну операцию как AiCore-author-confirmation и school approval. При будущей замене legacy
сценария нужен явный cohort cutover/one-writer inventory по D3 ADR-008; этот ADR его не выполняет.

Journal сохраняет оценки, посещаемость и свои исправления; Contingent — состав и membership;
Identity — principal/guardian/consent; Files — bytes/version/hold; Notifications и Messenger —
свои delivery/message факты. SchoolOrg не пишет за этих владельцев и не меняет оценку
при подтверждении отчёта. Подтверждение внутреннего документа не вызывает официальный
Government export, отправку родителям или запись от имени пользователя автоматически.

## Проверка и следующий вход

S.1 проверяется как DOC/STATIC по существующей validation map: current source/registry
inventory, три process outcomes, негативные contract scenarios и сохранность worktree.
Runtime tests здесь NOT_RUN: исполняемое поведение не изменяется. Источники и review evidence
зафиксированы в существующем ECOSYSTEM-EVOLUTION, без отдельного master plan.

Следующий самостоятельный T.1 — один **внутренний отчёт о посещаемости класса за org_term**:
template/schema, разрешённый actor/class/period context, sources/completeness, draft/version/
preview/approval и Files reference specification у SchoolOrg. Class/term facts reader,
report-specific authority и history/retention контракт ещё требуются; общий school/day
процент или `app.contingent.documents.read` их не заменяют. Package adapters и runtime Actions
остаются в завершающем этапе; S.2 реализации трёх процессов принимаются по отдельности.
