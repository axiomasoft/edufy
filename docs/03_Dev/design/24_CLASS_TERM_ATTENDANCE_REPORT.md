---
type: contract
created: 2026-11-05
status: designed
owner: SchoolOrg
---

# T.1 — посещаемость одного класса за учебную четверть

T.1 завершён как contract/design результат ECOSYSTEM-EVOLUTION. Единственный будущий
writer школьного документа — **SchoolOrg / service school**, по [ADR-009](../ADR/ADR-009_school_process_ownership.md)
и [S.1](23_SCHOOL_PROCESS_OWNERSHIP.md). Этот контракт не регистрирует HTTP operations,
permissions, document object или таблицы. Runtime, persistence, source qualification и Files
journey — **NOT_RUN / не реализованы T.1**. JSON Schema здесь описывает данные будущего
owner, не является записью в `contracts/school` и не открывает wire URI.

## Фиксированный продукт и комплект

Один документ `class_term_attendance`, template v1: **«Посещаемость обязательных проведённых
занятий класса за учебную четверть»**. Scope — ровно одна school, class, academic_year и
`org_terms.id` с quarter scheme, purpose `internal_class_term_attendance_review`.
Audience — только текущие назначенные сотрудники этой школы, прошедшие отдельный report
object/action check; не все сотрудники по одной роли. Нет списка учащихся, индивидуальных
пропусков, причин болезней, transcript, оценок, parent recipients или ministry payload.
Агрегаты класса также считаются sensitive; узкая audience не делает их анонимными.

- [Версионированный template v1](class-term-attendance/v1/template.json): exact bytes SHA-256
  закреплён в schema и каждом примере. Изменение template означает новую immutable version.
- [Schema 2020-12](class-term-attendance/v1/report.schema.json): strict properties, typed nulls,
  scope, sources, counts, provenance, audit, preview/approval и отдельный artifact manifest.
- [Draft с missing inputs](class-term-attendance/v1/examples/draft-missing.json),
  [partial draft с correction request](class-term-attendance/v1/examples/draft-partial.json),
  [заблокированный preview](class-term-attendance/v1/examples/preview-blocked.json).
- [Арифметические векторы](class-term-attendance/v1/arithmetic-cases.json) и
  [негативные contract cases](class-term-attendance/v1/contract-cases.json).

Все examples — `evidence_kind=illustrative`, с вымышленными UUID и датами **выбранного scope**,
без реальных детей и owner reads. Числа partial example — только учебный набор проверки формата;
source revisions/checkpoints/observed_at/fetched_at в нём **null**. Они не являются source facts.
Значения времени preview и пяти минут в примере — структурная иллюстрация, не утверждённый TTL.
Нет примера «approved» с поддельными source revisions. Положительные арифметические векторы
не удовлетворяют approval gates документа. JSON Schema проверяет структуру; semantic checks
и настоящий owner authorizer обязательны отдельно. Ни body, ни schema не удостоверяют grant.

## Период и разрешение scope

Будущий SchoolOrg читает в explicit school tenant:

1. [SchoolReader.get](../../../modules/school/SchoolOrg/src/Contracts/SchoolReader.php):
   active school и валидный IANA timezone, без fallback на timezone сервера.
2. [SchoolClassReader.get](../../../modules/school/SchoolOrg/src/Contracts/SchoolClassReader.php):
   `schoolId` совпадает, `academicYearId` закреплён, grade известен. `isActive=false` блокирует
   новое действие, кроме отдельно разрешённого archive read; active не доказывает history.
3. [JournalSubjectReader.term/yearPeriod](../../../modules/school/SchoolOrg/src/Contracts/JournalSubjectReader.php):
   term и year существуют, принадлежат той же school/year; `starts_on < ends_on` (actual org_terms constraint), term полностью
   внутри year, grade попадает в `[grade_from, grade_to]` с null как открытой границей.
4. [AcademicTerm](../../../modules/school/SchoolOrg/src/Domain/Models/AcademicTerm.php) содержит
   `term_type/number/name`; [JournalTermData](../../../modules/school/SchoolOrg/src/Contracts/JournalTermData.php)
   их не возвращает. Нужен owning context snapshot с quarter scheme и полными полями;
   не выводить scheme из длины дат. Нулевой/множественный applicable term — отказ, не first row.
5. [ScheduleSource.calendar](../../../modules/school/SchoolOrg/src/Contracts/ScheduleSource.php)
   и [ScheduleCalendarDay.applies](../../../modules/school/SchoolOrg/src/Contracts/ScheduleCalendarDay.php)
   дают calendar exceptions по date/class/grade. Для полного term нужны exact revision и
   coverage календаря/сеток/проведённых занятий, не только сегодняшний список exceptions.

Даты term — включительные school-local dates, а не calendar Q1/Q2. Для timestamp query
интервал `[local midnight(starts_on), local midnight(ends_on + 1 day))`, преобразованный в UTC
по закреплённому school timezone. Journal `date` сопоставляется как local date. Нельзя выбирать
`DATE_TRUNC('quarter')`, брать current academic year вместо указанного или обрезать чужой period.
Закрытый term не доказывает полноту; открытый term допускает draft, но итоговое approval
требует окончания term по local date и owner closure всех входов. Future-dated данные не входят.

## Source mapping и фактические ограничения

Каждая source group в schema содержит owner, existing_port, exact missing_input,
availability, nullable `returned_scope`, validity=current/stale/revoked/unknown,
`source_revision`, `checkpoint`, `observed_at`, `fetched_at`, completeness,
coverage.from/to/gaps и unit. Available source возвращает exact school/class/year/term scope;
foreign returned_scope отвергается, missing source имеет returned_scope=null. Complete требует
missing_input=null и действительного owning port. Это общий envelope наблюдения, не новая шина/authorizer.
`observed_at` — время, засвидетельствованное owner; `fetched_at` — фактическое время получения
потребителем. Ни одно не заменяет revision или closure. Если порт не отдал время/revision,
они null. Нельзя генерировать timestamp «последней полноты» по now(). Revision opaque:
сравнивать exact equality, не сортировать hash как sequence.

| Поля schema | Actual owner / port или точный missing input | Period / единицы / coverage и binding |
|:--|:--|:--|
| `scope.school_id/timezone`, selected class/year IDs, grade | SchoolOrg `SchoolReader.get`, `SchoolClassReader.get` | Current object checks плюс exact term context. DTO не содержит context revision; сейчас unknown, не complete. |
| `scope.term_id/starts_on/ends_on`, year bounds, grade applicability | SchoolOrg `JournalSubjectReader.term/yearPeriod`, `JournalTermData` | Inclusive org_term dates; term/year/class school equality обязателен. Year DTO отдаёт только даты, tenant остаётся обязательным. |
| `scope.term_type/term_number`, display names, context/calendar revision | SchoolOrg `AcademicTerm/AcademicYear/SchoolClass/CalendarDay`; owning snapshot **отсутствует** | `term_type` и label не добавлять из request как fact. Owner-local reader нужен; `updated_at` одной class не revision всего scope. |
| `scope.purpose/audience` | Versioned SchoolOrg template + current assignments/permissions | Purpose const; audience school равна scope school. Audience assignment revision сейчас отсутствует для document. Это policy/intent, не source percentage. |
| `sources.context.*` | SchoolOrg; существующие reader/DTO выше | Coverage всего term/calendar и coherent school/class/year/term snapshot пока отсутствуют. |
| `sources.roster.*` | Contingent [JournalStudentReader](../../../modules/school/Contingent/src/Contracts/JournalStudentReader.php), [implementation](../../../modules/school/Contingent/src/Infrastructure/JournalStudentReader.php) | `enrolled_at <= lesson_date < left_at`; left_at null — открытый конец. Это eligible check над известными IDs, не historical roster enumeration или completeness. |
| Historical class roster / group eligibility, distinct eligible students | Contingent `StudentEnrollment/SchoolEnrollment`, SchoolOrg `JournalSubjectReader.groupMembersAmong` | Нужны enumerable historical intervals + opening baseline/change frontier и exact revisions. Current `ActiveStudentRoster.forClass` фильтрует `is_active`; не заменяет roster term, выбывших нельзя терять. |
| Existing roster checkpoint | [ContingentSourceCheckpoints.observe](../../../modules/school/Contingent/src/Contracts/ContingentSourceCheckpoints.php) | School/interval, row_counts, revision, **partial**; gaps opening baseline/change frontier. Не отдаёт roster rows или observed_at в result. `left_at >= from` в observation scan не меняет exclusive enrollment semantics. |
| `counts.present/late/remote/absent/excused` | Journal `jrn_attendance`, единственный writer [AttendanceWriter](../../../modules/school/Journal/src/Contracts/AttendanceWriter.php) → [MarkAttendance](../../../modules/school/Journal/src/Application/Attendance/MarkAttendance.php) | Count unique `(student_id, class_session_id)` только для eligible held sessions. Class/term reader с current human object authority и точными revisions **отсутствует**. SchoolOrg не делает прямой SQL к данным соседа вместо его Contracts. |
| `counts.expected/unmarked/held_sessions/cancelled_sessions/unresolved_planned_sessions` | Journal `ClassSession` + Contingent historical eligibility + SchoolOrg class/group/calendar; Timetable materialization как upstream inventory | Полный held-session universe и authoritative disposition planned/cancelled, attendance closure, roster/group/calendar binding **отсутствуют**. Unit status/expected/unmarked — student_session; остальные — sessions. `expected` не `count(attendance rows)` и не students × days. |
| `sources.attendance.*` | [SchoolJournalAnalyticsReader.dailyMetrics](../../../modules/school/Journal/src/Contracts/SchoolJournalAnalyticsReader.php), [actual reader](../../../modules/school/Journal/src/Infrastructure/SchoolJournalAnalyticsEloquentReader.php), [JournalSourceCheckpoints](../../../modules/school/Journal/src/Contracts/JournalSourceCheckpoints.php) | Actual school/day ratio включает excused в numerator и округляется до 4 знаков; нет class/count denominator. Checkpoint school/day **partial**, gap `authoritative_daily_closure_missing`, row_counts attendance/marks, нет class/term closure. Ни один не admissible input для final v1 metric. |
| `metric.*`, `source_binding_sha256` | SchoolOrg deterministic derivation из owner-admitted counts/bindings | Формула ниже; production calculation ещё не реализована. Null, incomplete и n/a различны. |
| `author_assertions.*`, `ai_inferences.*` | Human author/editor, AiCore proposal после разрешённого read | Атрибутированное свидетельство/предложение, не owner attendance fact. Нет автоматического импорта TchReport/transcript. |
| `audit.*`, `document.*`, `template.*`, `preview`, `school_approval` | Будущий SchoolOrg writer; accepted Identity principal + SchoolOrg current object/action policy | Own revision/hash и exact human decisions. Сейчас нет persistence/commands/operation-specific grants для report. |
| `policy_inputs.*`, `scope.audience.assignment_revision` | School policy/lifecycle owners; SchoolOrg materializes exact approved policy/assignment refs | Нужны до sensitive persistence/approval/export. Null — blocker, не бессрочное разрешение. |
| `files_export.*` | SchoolOrg export intent; Files bytes/version/binding/outcome | Отдельный эффект после approval; точный manifest ниже. Существующего school document callback/status qualification нет. |

Checkpoint `observe` у Journal/Contingent записывает reporting observation (`firstOrCreate`),
поэтому T.1 его **не вызывает**. Hash кода/receipt аудита — не source revision данных.
Нужный future class/term source должен вернуть согласованный snapshot всех dependencies,
не max(updated_at) с возможными пропущенными deletes, и текущий correction/revoke state.
При невозможности согласовать revisions — partial/unknown, повторный сбор без смешивания
поколений. Historical archive/revocation должны входить в frontier, не исчезать из digest.

[Analytics JournalSource](../../../modules/school/Analytics/src/Application/Sources/JournalSource.php)
делегирует dailyMetrics. [SchoolFactsHandlers](../../../modules/school/Analytics/src/Presentation/Internal/SchoolFactsHandlers.php)
выбирает daily_dashboard/academic_year/contingent_counts/report_counts;
[GovernmentSchoolFactsWireHandlers](../../../modules/school/Analytics/src/Presentation/Internal/GovernmentSchoolFactsWireHandlers.php)
проверяет school scope, но не новый teacher report object. `school.facts.read` имеет draft
catalog status. Projection row, empty map и existing Government envelope не доказывают
class/term history. Analytics не становится вторым attendance writer. Для v1 optional Analytics
input исключён: при его отсутствии report не должен ждать неиспользуемый derived source.

## Арифметика и полнота

Metric key `attended_held_opportunities_percent_v1`; unit **student_session**, не student_day,
часы, минуты или средний daily percent. N — attended opportunities; D — все обязательные
eligible opportunities на **проведённых** занятиях класса за term.

1. Journal перечисляет полный universe sessions и сверяет class_subject/class/group/school/year.
   Состояния actual `planned/held/cancelled` заданы [migration](../../../modules/school/Journal/database/migrations/2026_09_13_030080_create_jrn_class_sessions_table.php).
   Только `held` даёт opportunities. Planned в прошедшем term без окончательного owner disposition
   — gap, не автоматически cancelled. Отсутствие sessions не доказывает закрытие timetable history.
2. Для каждой held session берутся ученики класса на её дату по Contingent; для группы —
   пересечение class roster и SchoolOrg group membership на дату. Один session/student — одна
   opportunity. Transfer/leave/group change учитываются на точную дату. Неактивность сейчас не
   удаляет historical participation. Отпуск не исключает D автоматически: нужна явная owner
   exemption obligation policy; v1 не поддерживает произвольное ручное исключение.
3. Cancelled sessions, даты вне term и лица вне eligible roster исключаются до D. Counts
   cancelled sessions — отдельная unit sessions. Дубликат, orphan attendance, чужая class/group,
   неизвестный status или несовпадающая date — integrity gap, а не молчаливый discard для complete.
   `delivery_mode=remote` не доказывает `attendance.status=remote`.
4. Для каждой opportunity нужен один из пяти [AttendanceStatus](../../../modules/school/Journal/src/Domain/Enums/AttendanceStatus.php).
   `unmarked` означает missing row, а не absent/present. Comment/minutes_late/excuse_type не
   требуются в report и не раскрываются. Absence episode без разрешённого resulting attendance
   не подставляет count. Current [writer policy](../../../modules/school/Journal/src/Policies/JournalPolicy.php)
   защищает запись преподавания; не даёт SchoolOrg права читать весь класс за term.
5. `N = present + late + remote`; `D = expected`. При полной разметке
   `D = present + late + remote + absent + excused`, `unmarked=0`.
   При известном D, но неполной разметке: `D = sum(five statuses) + unmarked`.
   Все counts — неотрицательные integers, без bool/float; арифметика без overflow.
   Excused — уважительное отсутствие в D, в N не входит. Это **новая явно названная метрика**,
   не изменение существующего Journal daily rate (там excused включён в numerator).
6. Когда все source groups complete, closed, совпадают по scope/coverage/binding, gaps пусты
   и unmarked=0: `percent = ROUND_HALF_UP(100 × N / D, 2)` как decimal string. Не округлять
   промежуточные ratio, не суммировать готовые daily percentages. `1/32 → 3.13%`.
   `1/1` и `0/9` дают `1/10=10.00%`, среднее `50%` запрещено.
7. Доказанный complete `D=0`, все пять counts=0 → status `not_applicable`, percent null,
   N=D=0; текст «нет обязательных проведённых занятий в подтверждённом срезе».
   Это может быть approved только с доказанной полнотой и пояснением reviewer. Пустой ответ
   unknown/partial не проходит эту ветку: counts/N/D/percent остаются null/incomplete.
8. Partial counts можно показать в draft с пометкой «наблюдаемая часть, итог не вычислен».
   Итоговые metric N/D/percent null и status incomplete, даже если наблюдаемые counts сходятся.
   Не объявлять ни 0%, ни coverage 100% по числу rows, closed term или большой выборке.

| Пробел / отказ | Draft и preview | Approval / export |
|:--|:--|:--|
| Missing/unavailable/unknown source, null revision/checkpoint/observed_at | Typed nulls, gaps, blocked preview; source read отказ не раскрывает cached sensitive payload | Блокирует; никакого promotion в complete. |
| Partial roster/calendar/session history, truncated scan, unmarked | Частичные counts только с маркировкой, без итогового процента | Блокирует. Bound scan превышен — явный отказ, не truncated success. |
| Term/school/year mismatch, invalid dates, foreign object | Отказ при binding; черновик другого объекта не исправляется подстановкой ID | Блокирует; не сохранять чужие facts в draft. |
| Нет необязательного author observation или AI текста | Пустые массивы разрешены; ручной отчёт полноценен | Не блокирует, если обязательные факты и review complete. |
| Correction request / неверное AI число | Отдельная assertion; reviewer возвращает или явно исключает спорный текст | Unresolved blocking correction нельзя подтвердить; принятие текста не изменяет counts. |
| Нет новых grants, retention/processing policy, subject map | Структурный пример возможен; sensitive durable draft закрыт до policy/admission | Блокирует. Body role/actor_id не заменяет policy. |
| Source correction/revoke либо stale authority | Stale marker и новое получение; исторические bytes не переписываются | Блокирует новое use/disclosure, требует новый draft/preview/confirmation. |

## Human authority и audit

Будущие semantic actions **create/read/edit/submit_review/review/preview/author_confirm/
school_approve/reopen/export/status** требуют отдельных operation-specific report permissions.
Названия здесь — vocabulary контракта, не зарегистрированные permissions или URIs.
Admission получает current canonical human principal у Identity; machine credential разрешает
вызвать owner, но не решает school policy. Acting_as для v1 только self; delegation не принимается.

SchoolOrg проверяет school tenant, class/term equality, current assignment, точное action и
object/revision. Author — текущий homeroom teacher этого класса либо явно назначенный staff;
editor/reviewer — назначенные текущие staff с нужным action. Approver — текущий director/admin
с отдельным school_approve grant, **другой account, чем author и любой editor этой revision**.
Reviewer может совпасть с author только если будущая утверждённая school review policy явно
это допускает; default — другой account. Approver может быть reviewer при отдельном grant.
Наличие role position или organizer_id недостаточно; deny/unavailable не превращается в allow.

Факты текущего кода: [TeacherRole](../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/TeacherRole.php)
и [HomeroomTeacherRole](../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/HomeroomTeacherRole.php)
имеют пустые permissions; Director/SchoolAdmin имеют Contingent grants.
[MembershipPermissionReader](../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/MembershipPermissionReader.php)
не даёт `app.contingent.documents.read` смысл новых report read/edit/approve/export.
[HomeroomClassRevisionReader](../../../modules/school/SchoolOrg/src/Contracts/HomeroomClassRevisionReader.php)
— revision текущих class assignments, не source closure документа.
Новых grants/authorizer T.1 не добавляет. До T.2 нового runtime allowance нет.

Audit будущего writer append-only: operation/correlation, canonical actor, role/assignment/policy
revision **фактического решения**, school/class/period, object/revision и before/after hashes,
action, reason, timestamp, predecessor, review/author confirmation/school approval и source bindings.
Credentials, raw transcript, student names, comments и полные bytes в технический log не входят.
Schema содержит author/editor/review/confirmation facts, а не весь operational audit log.
Присланные actor IDs только отображаются после сверки с trusted admission, не являются доказательством.

## Revision, preview и точный локальный effect

| Переход (будущий writer) | Binding, guard и результат |
|:--|:--|
| Create → draft r1 | Versioned template, selected scope/purpose/audience, nullable sources, own document ID. Policy/admission требуются до sensitive persistence. |
| Edit draft / returned review | Optimistic expected revision; каждое сохранение создаёт следующую revision/predecessor hash. Source counts редактируются только новым owner snapshot, ручная правка — assertion. |
| Submit / review | Freeze exact content/source/template/scope; reviewer accepted/returned с reason и hash. Изменение текста, editor list, policy или source binding отменяет применимость review. |
| Author confirmation | Автор подтверждает точный content hash. Это отдельный факт, не school approval. Изменение content требует нового author confirmation. |
| Preview | Показывает полный документ, числа/формулу/units, gaps, source times/revisions, policy/audience, effect и blockers; binds exact approver и operation ID. Blocked preview информационный и не confirmable. |
| School confirmation → approved version | Текущий отдельный approver подтверждает exact unexpired preview с пустыми blockers; author confirmation и accepted review совпадают с exact hashes. Один immutable school-approved version + own audit/outcome атомарно. |
| Reopen | Новый draft r+1, predecessor старого content hash, reason и actor; old version/approval неизменны, новые review/preview/confirmations обязательны. |
| Source correction / revoke / withdrawn authority | Append lifecycle invalidation/disposition; old approval остаётся историческим фактом. Нельзя переписать старые sources или переносить approval в новый draft. Для reuse нужны current sources/authority, не copy старого preview. |

Точный effect **только** «создать одну immutable school-approved document version для exact
scope/template/source binding». Не пишет Journal/Contingent/Analytics, не вызывает Files,
Notifications/Messenger, Government, AI task completion или внешний submission. Approval не
меняет attendance, не отправляет родителям, не подтверждает все AI proposals. Возврат из review
и reopen — local SchoolOrg decisions; rollback после commit не стирает approved history.

Binding algorithm v1:

- Template hash — SHA-256 exact UTF-8 bytes `template.json`; immutable release сохраняет bytes.
- `source_binding_sha256` — SHA-256 JCS полного `sources` объекта, включая coverage, nulls,
  times и revisions. Времена повторного fetch меняются — новый binding и preview; автоматического
  обновления observation time внутри прежней confirmation нет.
- `document.content_sha256` — SHA-256 JCS объекта с ключами `contract_version`, `template`,
  `scope`, `counts`, `metric`, `author_assertions`, `ai_inferences`, `policy_inputs`,
  `source_binding_sha256`, `document_identity={id,revision,predecessor_sha256}`, `author_id`,
  `editor_ids`. Последние два берутся из audit. State/review/preview/approval не входят,
  чтобы не возникала циклическая hash-зависимость. Любое содержательное изменение даёт новый hash.
- Preview `binding_sha256` — SHA-256 JCS `{document_id,revision,content_sha256,template,
  source_binding_sha256,scope,author_confirmation,review,policy_inputs,preview}`; `preview`
  здесь только `{id,operation_id,effect,actor_id,acting_as,issued_at,expires_at}`.
  Confirmation содержит preview/operation IDs и exact binding hash. Hash не заменяет проверку прав.
- Keys ASCII, counts integers в безопасном JSON range; проценты decimal strings; строки UTF-8,
  без Unicode normalization или неявного trim. Array order сохраняется; owner перед sealing
  фиксирует порядок assertions/inferences/editor IDs. Raw template bytes hashing отличается от JCS.
  Offline validator реализует только этот ограниченный data domain, не новую JCS библиотеку runtime.

Preview expires по будущей school preview policy revision, без выдуманного production TTL.
Изменение document/source/template/class/period/purpose/audience/policy, actor, author/reviewer
решения, истечение срока либо source invalidation требует нового preview/confirmation.
Даже неизменный hash не разрешает use после revoke. Current source checks, principal/object/action
checks повторяются перед sensitive read, preview, commit, export и каждой выдачей bytes.

Authority IO заканчивается **до** короткой local transaction; HTTP/Files/Notifications под
SQL-lock/transaction запрещены [ADR-007](../ADR/ADR-007_service_cells_target_architecture.md).
T.2 обязан доказать races: expected document revision, local assignment/policy/source revisions
повторно сверяются под local fence, Identity proof должен оставаться current/valid до admission.
Если актуальность remote input нельзя доказать на границе — отказ/stale, не старый positive cache.
Полный scope snapshot/closure пока отсутствует, поэтому эта схема не утверждает закрытую revoke race.

## Operation identity, replay и recovery

Будущий owner command journal переиспользует существующий school command-registry механизм
([SchoolOrgServiceProvider](../../../modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php),
[org_wire_commands](../../../modules/school/SchoolOrg/src/Domain/Models/WireCommand.php),
[PostgresIdempotencyRegistry](../../../packages/wire/src/Server/PostgresIdempotencyRegistry.php)),
не AiCore/BFF ledger и не второй authorizer. Vocabulary `approve_school_document_version` —
выбранный local domain effect для собственного **N3.1 subset**. Новых wire names/URIs нет;
full N3.1 package Actions journey остаётся непринятым.

Canonical command identity: caller namespace + operation_id; immutable admitted input включает
semantic action, canonical actor/acting_as=self, school/document/expected_revision,
content/source/template/scope/purpose/audience bindings, preview ID/hash и confirmation.
Request hash включает весь этот canonical input; transport credentials/correlation timestamps
в него не входят. Identity refresh того же account не меняет human actor; другой account не
может присвоить старый operation. Journal хранит immutable hash и outcome с локальным effect
в одном commit; grants проверяются до выдачи прежнего результата также при replay/status.

| Случай | Требуемая семантика owning writer |
|:--|:--|
| Same operation + same admitted input | После current authorization вернуть тот же version/outcome, effect count=1. Смена текущих прав может запретить disclosure результата, не переписать outcome. |
| Same operation + changed actor/input/hash | Conflict; не создавать version, не раскрывать старый payload другому actor. Новый ввод требует новых preview/confirmation и operation ID. |
| Different operations confirm same frozen revision concurrently | Уникальный local approval/version fence даёт один version; проигравший получает conflict/already decided без второго effect. |
| Timeout/lost reply / crash after commit | Client outcome unknown; новый operation не генерировать. Authorized status по прежнему ID возвращает retained outcome/version/hash. Reconcile читает local committed custody, не повторяет effect по догадке. |
| Busy / in_progress | Не считать отсутствием; bounded status/reconcile. Pending command нельзя затереть failed/absent только из-за timeout. |
| Absent | Только authoritative absence под тем же admission fence, исключающим старый in-flight writer. Это не cancellation. До доказанной quiescence unknown сохраняется; повтор возможен только тем же input/ID по owner protocol. |
| Rejected | Терминальный no-effect reason; authorization refusal не перезаписывает ранее applied outcome. Изменённый payload — новая попытка/preview/ID. |
| Cancel до commit | Только owning cancel с exact operation, current authority и serialized no-effect fence. Возвращает cancelled/not_applied. При гонке applied побеждает: cancellation не удаляет version. |
| Cancel после commit / voice interruption | Already applied; возможны revoke/supersede/reopen отдельным owner действием, не undo или удаление audit. |

Status тоже sensitive read: exact namespace/actor/object/school binding, текущие права; не
превращать 403/unavailable в absent. Состояния status: `absent/in_progress/applied/rejected/
cancelled/unknown`; applied содержит exact approved_version_id/hash, rejected/cancelled
явно no-effect. Technical Actions outcome и school approval разные факты; будущий package
adapter переводит подтверждение в один owner command, не вызывает `ai.runs.decide` и не
копирует Action approval в `ai_tasks.confirm_*`. Credentials не сохраняются для auto replay.

## Отдельный Files export и disclosure

После local approval export остаётся отдельной явно выбранной операцией и permission.
Object specification для T.2: **version object** `(school, document_id, revision, content_hash,
approved_version_id)` с собственным exact revision; предлагаемое обозначение
`school_class_term_attendance_version` — design token, **не зарегистрированный morph/object type**.
[VisibilityDispatcher](../../../modules/school/SchoolOrg/src/Presentation/Internal/VisibilityDispatcher.php)
сейчас возвращает invisible/revision0 для unregistered object. До настоящего callback/registry
и actor checks export запрещён; K2 EXECUTE `school_runtime` не является document grant.

Будущий export preview связывает approved version, template/hash, source binding,
**current** permitted audience и policy revisions, renderer key/version, media_type=application/pdf,
exact artifact bytes SHA-256/size, requesting canonical actor и отдельный operation ID.
Renderer выводит counts/units/source freshness, accepted assertions с attribution, принятые
AI inferences с пометкой, school approval identity/time; не включает draft comments/rejected AI,
ученические имена/diagnoses/raw transcript. AI не формирует executable renderer/template.
Изменение renderer/format/bytes/audience — новый preview/confirmation/operation, даже если
school content hash прежний. Bytes hash не равен content hash JSON документа.

`files_export` schema — **описание outcome manifest**, не текущая Files response schema:
разделены document/source/audience/bytes hashes, size, file ID, immutable file-version ID,
binding ID/object_revision/version_number, phase/outcome/disclosed_at. Native [Binding](../../../modules/files/Files/src/Domain/Models/Binding.php) имеет file_version_id,
version_number и object_revision, [File](../../../modules/files/Files/src/Domain/Models/File.php) —
sha256/version_number. [FileData](../../../modules/files/Files/src/Contracts/FileData.php) не отдаёт
эти exact version/hash поля; нужный receipt/read у Files — обязательный вход T.2, не SQL из school.
Ready требует доказанных bytes+version+binding
и current visibility; не объявлять ready по одному file_id. `disclosed_at` только фактическая
выдача с receipt, не upload/ready. Export ready не означает delivered родителю/министерству.

1. SchoolOrg сохраняет exact export intent/phase/outcome/operation IDs и hashes у себя;
   текст/bytes не идут в log. До bytes generation проверяет current source reuse/visibility/policy.
2. Вне SQL transaction Files принимает immutable bytes по exact hash/size. Upload accepted,
   bytes accepted, bound ready и downloaded — разные facts. При lost reply outcome unknown,
   frozen input/operation не меняются, используются owning status/reconcile.
3. Если требуется atomic binding SchoolOrg document+Files attachment, admission/prepare вне
   transaction; только существующий K2 `files.commit_binding_v1` внутри краткой owning local
   transaction по exact expected document revision и prepared hash. Его права/expiry/caller
   namespace не заменяют human/object checks. Не вводить второй SQL binding protocol.
4. Новый SchoolOrg callback обязан различать attach/export/read и exact version/audience;
   до boundary-qualified callback/download resolver никакой disclosure. После приёма bytes,
   но до binding/revocation race, artifact остаётся private/unbound; local approval сохраняется.
5. Partial save не создаёт ready. Reconcile сохраняет pending/unknown custody до реального
   owner outcome; не upload заново с новым ID и не объявляет старые bytes отсутствующими.
   Orphan lifecycle — Files policy с SchoolOrg disposition; автоматического cleanup T.1 нет.
6. Перед каждой выдачей — current Identity principal и SchoolOrg visibility exact version,
   source correction/revoke и artifact hash/version/binding equality. Receipt не бессрочный grant.
   Hold предотвращает удаление bytes и **не разрешает disclosure**; stale/revoked version закрыта.

Фактические порты [Files Contracts](../../../modules/files/Files/src/Contracts/NamedFileReference.php),
[FilesHandlers](../../../modules/files/Files/src/Presentation/Internal/FilesHandlers.php) и
[Files CONTEXT](../../../modules/files/Files/CONTEXT.md) дают upload/prepare/attach/download и
immutable command custody. Но `files.attachments.status` сейчас строго Government /
ministry_staff_verification / ministry / attachments.prepare по
[request schema](../../../contracts/files/http/v1/attachments.status.request.schema.json),
не общий SchoolOrg report status. Нельзя переименовать Government object/credential или
считать его successful tests квалификацией school export. Нужен подходящий owning outcome
protocol для school; отсутствие — явный blocker T.2 export. Antivirus/scan retired по Q05;
новую scan зависимость этот контракт не создаёт.

[Government ContingentExportPublisher](../../../modules/government/Government/src/Application/Reporting/ContingentExportPublisher.php)
сохраняет свой intent/recovery. [Официальный контур](processes/CONTOUR-08_government-report.md)
остаётся Government; draft contracts government.reports.request/status не получают authority
от school approval. Внутренний report export не создаёт ministry submission или parent send.

## Subject map, retention, erasure и hold

SchoolOrg отвечает за subject mapping **до durable sensitive draft**: все contributing student IDs
(через owner-controlled mapping, без roster в PDF), author/editors/reviewer/approver и упомянутые
лица assertions. Для v1 лишние third-party/person-level narratives отклоняются/редактируются
до хранения. Aggregate не освобождает от erasure mapping. Identity canonical merge/erasure
события не меняют историческую подпись, но меняют текущую authority и disclosure disposition.

Необходимые policy inputs с owner/revision: lawful processing purpose/basis; audience и small-cell
sensitivity; revisioned retention schedule для drafts/approved/audit/export/derived caches;
trigger начала/окончания retention; subject-link/index access; erasure/restriction workflow;
legal hold authority/scope/release; допустимое archive access; preview TTL; source invalidation
и максимальное допустимое окно freshness. **Численные сроки не назначены T.1.** Null policy
блокирует sensitive persistence/approval/export. Нет policy — нельзя принять бессрочный retain.

SchoolOrg исполняет document redaction/restriction/erasure и связывает versions/exports/cache;
Journal/Contingent сохраняют собственные correction/retention решения, не удаляются report writer.
Files отвечает за byte versions/deletion/hold, SchoolOrg — за disposition references и запрет
нового disclosure до завершения erasure/hold resolution. Hold lookup unavailable → закрыто;
отмена hold не публикует файл. При разрешённом уничтожении history может сохранять минимальный
нечувствительный tombstone/hash/outcome по утверждённой policy; immutable version означает
запрет silent edits, не обязанность держать sensitive bytes вечно.
[SchoolOrgRetainHandler](../../../modules/school/SchoolOrg/src/Infrastructure/Erasure/SchoolOrgRetainHandler.php)
с DP-08/историей состава и existing `org_archive` участников встреч не являются retention policy
нового отчёта. Personal_data consent, если требуется policy, проверяется настоящим owner;
`ParentLink.consent_given` не заменяет guardianship/personal_data consent. Parent доступа в v1 нет.

## Следующий доступный T.2 / N3.1 slice

Следующий самостоятельный slice **T.2-A: SchoolOrg native draft/revision + blocked preview**,
без model, диктовки и Files IO. Реализовать внутри `modules/school/SchoolOrg/` template v1
loader/schema validation, отдельные report action/object permissions и trusted principal
admission, own optimistic version storage/audit/status/reopen по этому контракту. Сначала
получить revisioned processing/retention/subject-map policy, затем разрешать sensitive storage.
Если policy нет — разрешены pure contract validation/source DTO работы, не сбор sensitive drafts.
Не объявлять полный T.2 по этому bounded slice.

Затем owning source slice: SchoolOrg exact context snapshot (DTO сейчас не возвращает
term_type/number/labels/revision/calendar closure); Contingent historical roster enumeration
с baseline/frontier вместо current ActiveStudentRoster и partial checkpoint; Journal
class/term count reader с human object authority, held-session closure, unmarked и exact
roster/group/calendar revisions вместо school/day percentages. Journal/Contingent facts
получаются по Contracts, не прямым SQL соседнего модуля. Analytics формы не использовать
как замену отсутствующим inputs. Все gaps остаются blockers approval.

[SchoolOrg composer](../../../modules/school/SchoolOrg/composer.json) сейчас требует Contingent,
но не Journal; [Journal composer](../../../modules/school/Journal/composer.json) уже требует SchoolOrg.
Не добавлять обратную циклическую зависимость или обход SQL. Для native count reader применим
существующий pattern ActiveStudentRoster: SchoolOrg определяет свой local reader port, Journal
реализует его owner adapter и регистрирует binding у себя. Counts/closure остаются фактами Journal;
actual class/term port/DTO/binding ещё должны быть поставлены в T.2. T.1 manifests не меняет.

**N3.1 native subset:** закрепить выбранный effect approve_school_document_version в настоящем
SchoolOrg owning command-registry/status/reconcile contract и проверить changed input/replay/
revoke/commit-loss/cancel. T.1 уже задаёт его semantics; API/permissions/owning handler ещё
отсутствуют. N3.1 package adapter/Action journal и N3.2 host effect journey остаются завершающим
этапом. Approval slice допускается после полного source/policy/authority входа; export — после
своего SchoolOrg callback, exact artifact/version binding и school-compatible Files status.
Existing [AiCore ConfirmDictation](../../../modules/ai/AiCore/src/Application/Dictation/ConfirmDictation.php)
и TchReport(final) остаются AiCore: нет SchoolOrg source-authorized import/read, автоматической
school approval, прямого school→AiCore SQL или raw transcript disclosure.

## Evidence и пределы

DOC/STATIC selection сделан до проверок: schema/examples, арифметика/source/period,
негативные cases, ссылки от real paths, applicable workspace/contracts/manifest/export/ledger
checks и preservation. Raw receipts, source hashes, review и исходные before snapshots:
[run evidence](../../../storage/hybrid/edufy-class-term-report/20261105T114746Z/result.json).
Offline schema/semantic проверки доказывают согласованность design; scenario review не является
runtime assertion. PostgreSQL/model/upload/full/release/images/package suites **NOT_RUN**.
Каталоги/SQL/grants/Composer/pins/locks/tooling student slice не изменяются. Full T.2/S.2,
C2/C3/P8.3/P8.4, runtime, package admission и rollout этим T.1 не закрываются.
