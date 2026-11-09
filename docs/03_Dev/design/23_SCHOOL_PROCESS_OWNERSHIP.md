---
type: contract
created: 2026-11-05
status: designed
item: ECOSYSTEM-EVOLUTION S.1
---

# Владение тремя внутренними школьными процессами

## Принятое решение S.1

[ADR-009](../ADR/ADR-009_school_process_ownership.md) назначает существующий **SchoolOrg / school**
владельцем внутреннего process lifecycle и школьного документа для отчёта класса за четверть,
характеристики ученика и родительского собрания. Шаблон процесса, экземпляр, назначенная
работа, срок, review, approval и document version принадлежат этому владельцу. Они не являются
первичными фактами Journal, Government, Identity, Files или AI runtime.

Это законченный договор S.1 для дальнейших T.1/S.2. Он не объявляет новые handlers, хранилище,
авторизацию или пользовательский journey реализованными. SchoolOperations, новый deployable,
общий граф переходов/DSL, универсальный tasks engine и второй план/controller не вводятся.
Словарь находится у [SchoolOrg](../../../modules/school/SchoolOrg/CONTEXT.md#ubiquitous-language).

## Фактические входы и disposition

Пути ниже относятся к текущему worktree Edufy. Evidence сохраняет их hashes и отделяет
статическую проверку кода от runtime qualification.

| Текущий вход | Факт и disposition | Чего он не даёт |
|:--|:--|:--|
| [SchoolEvent](../../../modules/school/SchoolOrg/src/Domain/Models/SchoolEvent.php), [migration](../../../modules/school/SchoolOrg/database/migrations/2026_09_13_020120_create_org_school_events_table.php) | **KEEP / SchoolOrg**: школа, academic year, class/grade scope, organizer, дата/время/место; `parent_meeting`, `planned/held/cancelled`. Будущее расширение остаётся здесь. | Строка/organizer UUID не доказывают current principal, право организовать собрание или утверждение протокола. |
| [SchoolEventParticipant](../../../modules/school/SchoolOrg/src/Domain/Models/SchoolEventParticipant.php) | **KEEP / SchoolOrg**: participant/role, invited/confirmed/declined/present/absent, timestamps. | RSVP не доказывает delivery, presence, guardianship или personal_data consent. `held` не утверждает текст протокола. |
| [TchReport](../../../modules/ai/AiCore/src/Domain/Models/TchReport.php), [ConfirmDictation](../../../modules/ai/AiCore/src/Application/Dictation/ConfirmDictation.php) | **KEEP / AiCore**: текущий writer после авторского confirmation создаёт `final`, сохраняет school/author/kind/text/task. Его работа и historical records не меняются. | `final` — не school approval, не версия школьного документа и не доказательство источников quarter/class. `period_report` как kind не создаёт quarter workflow. |
| [SchoolJournalAnalyticsReader](../../../modules/school/Journal/src/Contracts/SchoolJournalAnalyticsReader.php), [metrics](../../../modules/school/Journal/src/Contracts/SchoolJournalDailyMetrics.php), [checkpoints](../../../modules/school/Journal/src/Contracts/JournalSourceCheckpoints.php) | **KEEP / Journal**: собственные факты, school/day-derived metrics, bounded partial observation. **ADAPT later**: отдельный class/term source contract у владельца. | Среднее процентов за дни, пустой результат или closed term не доказывают complete class attendance. |
| [Analytics source](../../../modules/school/Analytics/src/Application/Sources/JournalSource.php), [SchoolFactsHandlers](../../../modules/school/Analytics/src/Presentation/Internal/SchoolFactsHandlers.php) | **KEEP / Analytics**: проекции и government-oriented forms `daily_dashboard/academic_year/contingent_counts/report_counts`. | Каталожный `school.facts.read` имеет draft status; имеющийся handler не является student/teacher object authorizer и не содержит готового class/term report. |
| [CntTemplate](../../../modules/content/ContentStudio/src/Domain/Content/Models/CntTemplate.php), [SelectTemplate](../../../modules/content/ContentStudio/src/Application/Content/Pipeline/SelectTemplate.php) | **KEEP / ContentStudio**: структура и rotation учебного content/script. | Это не утверждённый school process template. Название Template не переносит владение делопроизводством. |
| [Government contour](processes/CONTOUR-08_government-report.md), [ContingentExportPublisher](../../../modules/government/Government/src/Application/Reporting/ContingentExportPublisher.php) | **KEEP / Government**: свои snapshots, suppressed aggregates, export intent и его recovery. | Internal report approval не меняет Government projection, не экспортирует файл и не создаёт ministry authority. |
| [SchoolPermissionReader](../../../modules/school/SchoolOrg/src/Contracts/SchoolPermissionReader.php), [membership roles](../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/MembershipPermissionReader.php), [VisibilityDispatcher](../../../modules/school/SchoolOrg/src/Presentation/Internal/VisibilityDispatcher.php) | **KEEP / SchoolOrg**: текущие permission facts и fail-closed object dispatch. Для будущих процессных операций нужен свой точный action/object policy. | Teacher/Homeroom permissions сейчас пусты; Director/SchoolAdmin имеют отдельные Contingent grants, не новые report rights. Unregistered document object не видим. |

**Catalogue delta S.1 = 0.** Composition, service/module catalogs, Composer/locks, SQL ownership,
K1/K2 grants и capabilities не меняются. Все новые process/document понятия — проектируемое
расширение SchoolOrg. Перед их реализацией owning schema/API/grant/lifecycle изменения
поставляются вместе с кодом и соответствующей штатной генерацией, а не вручную объявляются готовыми.

## Отчёт класса за четверть

**Назначение:** внутренний отчёт о посещаемости одного класса за учебный term конкретной школы.
Term, а не произвольный calendar quarter, задаёт период; вариант с другими показателями
требует собственного source mapping. Документ не заменяет Journal и не является Government формой.

| Часть процесса | Владелец и результат |
|:--|:--|
| Инициатор/author | Текущий классный руководитель этого класса либо назначенный школьный сотрудник с отдельным process permission. Principal проверяет Identity; SchoolOrg проверяет current school/class assignment и точное действие. Роль из body не принимается. |
| Scope и источники | SchoolOrg: school/class/academic year/term/calendar; Contingent: roster/membership на требуемый период; Journal: разрешённые attendance facts и coverage; Analytics: только явно согласованный derived metric с provenance. Текущих school/day metrics недостаточно для class/term. |
| Template и draft | SchoolOrg фиксирует template version, purpose, school/class/term, author, admitted source refs/revisions/observed_at/coverage и текстовые предложения отдельно. Missing/partial/unknown остаются такими; AI/диктовка не создают цифры. |
| Работы/сроки | SchoolOrg назначает подготовку, проверку missing facts и review; due date и reassignment сохраняют историю. Задача исправить источник не исправляет Journal автоматически. |
| Review и approval | Назначенный текущий reviewer проверяет факты/период/числа; текущий уполномоченный director или school-admin подтверждает точную document version. Author и school approver — разные роли этого процесса; авторское подтверждение не заменяет school approval. Конкретные permissions ещё не реализованы. |
| Effect | Один immutable school-approved document version у SchoolOrg с author/editor/reviewer/approver и source binding. Нет изменения отметок, отправки родителям, ministry submission или file upload этим же эффектом. |
| История/retention | Versions, returned-for-revision и approvals сохраняют связь с предшественником. Source correction делает старый результат superseded/stale для нового использования без переписывания history. SchoolOrg отвечает за document retention/subject map; Files отдельно исполняет bytes hold/delete. Численные сроки и lifecycle регистрации — обязательный вход до durable sensitive storage/export. |

T.1 уточняет schema, exact preview/version и completeness contract этого одного отчёта.
Новая mutation не открывается по наличию document ID, machine bearer, author ID,
`app.contingent.documents.read` или существующей AiTask confirmation.

## Характеристика ученика

**Назначение:** внутренний school-authored документ о конкретном ученике для явно указанной
цели и аудитории. Медицинские выводы, диагнозы, private AI conversation и материалы о третьих
лицах не становятся источниками по умолчанию.

| Часть процесса | Владелец и результат |
|:--|:--|
| Инициатор/author | Текущий классный руководитель ребёнка либо явно назначенный школьный сотрудник. SchoolOrg связывает current student/class/school и действие; Identity проверяет actor. Произвольный teacher не получает доступ ко всем учащимся школы. |
| Источники | Contingent — current/historical enrollment с требуемой датой; Journal — только разрешённые учебные/поведенческие факты по purpose; автор — атрибутированные наблюдения и исправления. AiCore knowledge map/summary/private sessions не являются автоматически допустимым свидетельством. Нет готового общего teacher read всех этих источников. |
| Template/draft/tasks | SchoolOrg ведёт versioned purpose/audience template, evidence refs, author assertions отдельно от owner facts/AI inference, сбор недостающих фактов, review и сроки. Student mismatch не исправляется подстановкой нового learner. |
| Approval/effect | Назначенный reviewer и отдельный уполномоченный school approver подтверждают точную версию/цель/ученика/аудиторию. SchoolOrg сохраняет внутреннюю версию; передача родителю или внешней организации — отдельное действие с собственным current authorization и exact payload. |
| История/retention | Correction/withdrawal блокирует новое раскрытие старой версии, сохраняя audit refs. Subject mapping включает ученика, автора и упомянутых лиц. Retention/erasure/hold disposition утверждается для этого purpose до хранения/раскрытия; текущий retain handler учебного состава не предоставляет бессрочное хранение характеристик. |

Guardianship, school parent visibility и допустимое personal_data processing проверяются
раздельно у существующих Identity/School/consent owners. `ParentLink.consent_given` не
считается guardianship или personal_data consent. Parent role и существование документа
не открывают draft, отзывы staff или сведения другого ребёнка.

## Родительское собрание

**Назначение:** организационное мероприятие класса/школы с программой подготовки и,
если требуется, отдельным школьным протоколом. Его существующий event ID — идентичность
мероприятия; экземпляр подготовки ссылается на него, не заводит второе событие.

| Часть процесса | Владелец и результат |
|:--|:--|
| Инициатор/organizer | Текущий homeroom teacher для своего класса либо текущий сотрудник с точным school event permission. Поле organizer_id — сохраняемый факт, не входная авторизация. |
| Источники/аудитория | SchoolOrg — event/class/date/place и current assignments; Contingent — roster; Identity — current guardian links; School — current parent visibility. Список кандидатов получателей не является разрешением раскрыть learner-specific сведения. |
| Template/draft/tasks | SchoolOrg ведёт версию agenda/protocol template, подготовку повестки, назначенных ответственных, сроки, review текста и точный candidate invitation payload. Каждая работа принадлежит конкретному мероприятию. |
| Approvals и effects | Agenda/protocol review и school approval ведёт SchoolOrg; organizer/назначенный reviewer и отдельный school approver имеют свои действия. Event `planned/held/cancelled` и participant RSVP/attendance остаются SchoolOrg. Invitation send требует отдельного разрешённого действия; его delivery receipts — Notifications/Messenger. |
| Встреча и протокол | `held` утверждает только факт состоявшегося мероприятия. Approved protocol — отдельная версия документа; `confirmed` участника означает RSVP, `present` — attendance. Ни один из них не выводится из отправки сообщения или генерации AI. |
| История/retention | SchoolOrg хранит изменения места/даты/отмены, назначения, программу и protocol versions раздельно. Existing `org_archive` регистрирует retain для участников; это не готовая policy для новых agenda/protocol/transcripts. Message retention остаётся Community; записи аудио/транскрипта в этом процессе не вводятся. |

Классная повестка/массовая рассылка не содержит индивидуальных оценок, характеристики
или private transcript. Смена состава/guardian revoke после подготовки audience требует
повторной проверки перед отправкой; готовый список recipients не является positive grant.

## Общий lifecycle и эффект

Для каждого процесса SchoolOrg проектирует versioned template → bound draft → review →
exact preview → school-approved version. Это vocabulary результата, не новый generic FSM.
Изменение текста, source binding, цели, learner/class/period, audience или template version
после preview требует нового review/confirmation. Reopen создаёт последующую revision;
раннее approval не переносится на изменённый документ. Завершение назначенной работы
само по себе не утверждает документ и не запускает внешние эффекты.

Before-sensitive-IO/disclosure/effect повторяются current principal и owner object checks.
Identity credentials не сохраняются в process/document, payload roles и machine credentials
не создают пользовательскую provenance. Краткая локальная transaction фиксирует только
собственный SQL/audit/outbox; HTTP/Files/Notifications IO не выполняется под SQL-lock.
Существующие K1/K2 и command-registry протоколы переиспользуются после owning contract,
а не копируются в AiCore/BFF или новый chassis.

Future command input связывает operation identity с canonical actor, school, process/document,
точной revision/hash и целевым действием. Replay тех же входов возвращает тот же owning
результат после current reauthorization; changed actor/input конфликтует. Потерянный ответ
остаётся unknown до owning status/reconcile, без нового version/send/export по догадке.
Native operation names/URIs и journal этих новых эффектов пока не определены и не реализованы.

## Граница AiCore и остальных владельцев

AiCore может предложить текст и сослаться на разрешённые исходные факты. Его existing
`TchReportStatus::Final` сохраняет смысл author-confirmed report; новый школьный документ
имеет отдельный факт approval SchoolOrg. Нельзя автоматически присвоить school-approved
состояние историческим `tch_reports` или напрямую читать таблицу из school.

Owner-authorized source read, source revision/hash и sensitive-content disposition должны
появиться до импорта AiCore report. Raw transcript не включается вместе с текстом отчёта
автоматически. Целевой школьный процесс можно выполнить вручную без модели и AI task;
нынешний voice/dictation writer не включается и не мигрирует этим договором.

Files получает только подтверждённый artifact contract после current school visibility
callback. Нынешний unregistered object в `VisibilityDispatcher` закрыт. K2 разрешён
school runtime, но сам EXECUTE не даёт новой document authority или готового export protocol.
Hold сохраняет bytes, не предоставляет право раскрытия. Official Government submission,
Journal corrections, parent delivery и package Actions остаются у соответствующих owners
и требуют отдельных exact-effect contracts.

## Приёмка S.1 и границы следующих блоков

У каждого из трёх процессов определены единственный owner, initiator, sources, template,
draft/tasks/approval/effect/history/retention и запрещённые эффекты. Catalogue delta нулевая;
legacy facts имеют KEEP disposition. Это можно принять статической сверкой без запуска
SQL/BPM/model/upload и без повторения предыдущих passage/auth tests.

Перед runtime обязательны: конкретные commands и permissions; trusted human admission;
source audience/period/completeness/revision contract; own schema/version/audit/retention;
при внешнем эффекте — callback, exact outcome/replay/unknown и owner/client PG16 checks.
Ни один отсутствующий вход не подменяется factory, пустым ответом или чужим package PASS.

Следующий самостоятельный блок — **T.1: schema/source mapping и preview/effect contract
внутреннего class/term attendance report у SchoolOrg**. Необходим class/term evidence,
а не усреднение `SchoolJournalDailyMetrics`. После контракта T.2 реализует один report
writer; S.2 отдельно реализует и проверяет каждый оставшийся процесс. N3.1 использует
полученный точный owner effect. Внешние package bindings остаются завершающим этапом;
C2/C3/P8.3/P8.4, runtime qualification и rollout этим S.1 не закрываются.
