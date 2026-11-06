---
type: implementation-note
created: 2026-11-05
owner: SchoolOrg
status: current_metadata_snapshot_implemented
---

# SchoolOrg: exact current context одного класса за org_term

Завершён самостоятельный source slice T.2 существующего ECOSYSTEM-EVOLUTION:
реальный owning SQL reader, DTO, revision/scope contract и native diagnostic draft consumer.
Это **текущие организационные metadata**, наблюдаемые у SchoolOrg; whole `sources.context`
остаётся `partial`. Исторический календарь, roster, materialization/closure занятий,
report admission/policy/persistence, school approval и Files этим результатом не приняты.
Действуют [ADR-009](../ADR/ADR-009_school_process_ownership.md),
[T.1](24_CLASS_TERM_ATTENDANCE_REPORT.md) и [pure core](25_CLASS_TERM_ATTENDANCE_DRAFT_CORE.md).

## Owning read и значение результата

[ClassTermContextReader.read](../../../modules/school/SchoolOrg/src/Contracts/ClassTermContextReader.php)
связан штатным [provider](../../../modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php) с
[ClassTermContextEloquentReader](../../../modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php).
Старые `SchoolReader`, `SchoolClassReader`, `JournalSubjectReader`, `ScheduleSource` и их DTO
сохранены. Reader не расширяет HTTP catalog и не проверяет права human на report.
Он предназначен для внутреннего source/draft path с explicit school tenant.

[ClassTermSelection](../../../modules/school/SchoolOrg/src/Contracts/ClassTermSelection.php) содержит
ровно четыре canonical UUID выбранного school/class/academic_year/org_term. Это **selected intent**,
без присланных dates/grade/labels/timezone и без утверждения существования/доступности объекта.
[ClassTermContext](../../../modules/school/SchoolOrg/src/Contracts/ClassTermContext.php) возвращает
отдельные observed `facts`, exact selection, opaque `revision`, `observedAt`, `fetchedAt`.
Публично сконструированный DTO, как любой локальный data object, не является authority receipt.

Успех утверждает на момент наблюдения:

- школа существует и active, её timezone — известный IANA identifier без server fallback;
- класс существует, active, принадлежит выбранным school/year, grade известен и в 1..11;
- выбранный year существует в этой школе, dates корректны; `is_current` возвращается как fact,
  но **не участвует в выборе** year и не требуется `true`;
- выбранный term существует в этой school/year, `term_type=quarter`, number 1..4, dates
  включительные, `starts_on < ends_on`, целиком внутри year, grade bounds применимы;
- среди применимых этому grade periods нет другой scheme, дубликата quarter number или
  пересечения с выбранным term, включая общую boundary date; first row не выбирается;
- возвращены текущие applicable calendar exception rows внутри selected dates: school-wide,
  данного grade и данного class, с exact academic_year binding. Чужой class/grade/school
  не включаются; применимая row с другим year вызывает integrity refusal.

Это current name/grade/dates/timezone, даже для прошлогоднего term: reader не утверждает,
что эти значения были такими же исторически. Он возвращает все применимые exceptions,
сохраняет их scope и `day_type/moved_from_weekday`, не придумывает приоритет перекрывающихся
exceptions, default study days, held sessions или closure. Пустой список означает только
отсутствие **нынешних** applicable rows в прочитанном snapshot. Label берётся из owner row;
quarter не выводится из длины периода или календарного Q1/Q2.

## Consistency, times и exact revision

Reader требует свой top-level PostgreSQL transaction: `REPEATABLE READ READ ONLY`.
Ambient transaction отвергается, чтобы не наследовать ранний snapshot или `READ COMMITTED`.
Все Eloquent queries идут через writer PDO одного default SchoolOrg connection, с explicit
school predicates и штатным tenant scope/SQL guard; raw business SQL и bypass guard отсутствуют.
Первый SELECT устанавливает MVCC snapshot; subsequent school/class/year/terms/calendar reads
видят одно поколение, даже если другое соединение успело commit. SQL-lock, remote IO и
записи отсутствуют; transaction заканчивается до возврата consumer. Ошибка откатывает read
transaction и не заменяется cache/fallback. Scan ограничен 1000 terms и 10000 school calendar
rows выбранного date interval; дополнительная row даёт отказ, а не truncated success.

`observedAt` — PostgreSQL `statement_timestamp()` первого snapshot SELECT; это **время
наблюдения**, не время изменения данных, watermark или факт полноты. `fetchedAt` — UTC clock
owning reader после получения projected rows, до pure validation/возврата. При clock order
`observedAt > fetchedAt` возвращается отказ. Times не входят в source revision; новый fetch
того же содержания может сохранить revision и изменить report source/content binding,
поскольку T.1 hashes включают observation times. Время истечения reuse не выдумано.

Revision имеет вид `schoolorg.class-term-context.v1:<sha256>`. Fixed projection JSON v1
кодирует `{contract, scope, facts}` compact UTF-8 без normalization/trim; поля идут в owning
projection order, списки сортируются по UUID. Integers, booleans, dates и nullable values
имеют явные типы; `updated_at` нормализован в UTC с microseconds. Это bounded projection
encoding, не новый общий canonical JSON protocol. В digest входят:

| Projection | Exact поля |
|:--|:--|
| `scope` | school_id, class_id, academic_year_id, term_id |
| `school` | id, name, timezone, is_active, updated_at |
| `class` | id, school_id, academic_year_id, name, grade, is_active, updated_at |
| `academic_year` | id, school_id, name, starts_on, ends_on, is_current, updated_at |
| `term` и `year_terms` | id, school_id, academic_year_id, term_type, number, name, grade_from, grade_to, starts_on, ends_on, updated_at |
| `calendar` | id, school_id, academic_year_id, date, day_type, grade, class_id, moved_from_weekday, updated_at — только applicable rows |

`year_terms` — вся прочитанная school/year collection, включая ambiguity dependencies.
Даже изменение другой четверти или неприменимого grade term консервативно меняет revision;
невалидный period этой collection также вызывает отказ. Это не утверждает полноту четырёх
четвертей. Calendar revision охватывает membership списка и все перечисленные значения:
insert/delete/change scope/date/year тоже влияют; current row hash не заменяется
`max(updated_at)`. Comment, school settings/contact details, room/homeroom assignments,
persons, timetable и чужие таблицы не читаются/не входят как facts. Их `updated_at` side
effects могут консервативно изменить revision соответствующей row. Human authority и
assignment revisions должны поставляться отдельно. Числа `closed`/closure не выдуманы.

Для reuse caller передаёт `expectedRevision` тому же reader; reader всегда делает **новое**
согласованное чтение. Любое отличие digest даёт `context_changed`, отсутствие/deletion,
inactive/mismatch/ambiguity дают refusal; SQL/outage failure распространяется без старого positive.
Новые metadata не подставляются автоматически под прежний draft/preview. Старый snapshot
остаётся историческим observation, а новый draft требует нового получения/binding/решений.

Equality доказывает равенство текущей projection в новом snapshot. Это **не concurrent writer
fence**, не монотонный event sequence, не historical baseline/change frontier и не доказательство
отсутствия ABA между наблюдениями при восстановлении тех же values/timestamps. Изменение после
snapshot boundary возможно; будущие sensitive операции требуют своих current authority checks,
local revision fencing и source correction/revoke/closure protocol. Ни commit read transaction,
ни полученный hash не разрешают последующее disclosure. HTTP/Files/Notifications под SQL
transaction/lock по-прежнему запрещены.

## Actual native consumer

[AttendanceReportContextDrafts.prepare](../../../modules/school/SchoolOrg/src/Application/Reports/AttendanceReportContextDrafts.php)
реально разрешается container и вызывает owning reader с exact selection/optional expected
context revision, затем `AttendanceReportDrafts.prepareObservedContext`. Возвращает `selected`,
`context` и transient `document` отдельно; dates/grade/number/timezone draft scope берёт из
owner context. Документ использует прежний immutable T.1 schema/template без изменения bytes.
Labels и calendar projection доступны в accompanying context и связаны source revision;
они не добавляются произвольно в frozen v1 schema.

`sources.context` получает `availability=available`, `validity=current` **на момент observation**,
exact returned scope, настоящий projected revision/times и `completeness=partial`.
`checkpoint=null`; gaps явно сохраняют отсутствие historical calendar baseline/frontier и
timetable materialization/Journal closure. Whole context **не complete**. Roster/attendance
остаются missing; counts/metric не вычисляются. `evidence_kind=owner_observation` относится к
actual metadata read, не квалификации всех sources или авторизации author ID.

`AttendanceReportDrafts.preview` остаётся **всегда confirmable=false** с unconditional
`school_report_admission_unavailable` и `class_term_source_read_unqualified`, а также
source/policy/assignment blockers. Sensitive persistence, audit/reopen/status/reconcile,
human decisions, school approval и export отсутствуют. Не добавлены routes, permissions,
migrations, grants или external effects. Existing AiCore `TchReport(final)` не изменён.

## Проверки и следующий owner slice

Selection зафиксирован до запуска. Штатный sequential `suite --batch` выполнил:

- новый pure mapping/revision/native consumer: **21 tests / 63 assertions PASS**,
  `s20114529564/tuple-1.json`;
- actual SchoolOrg application/guarded PG16: **22 tests / 108 assertions PASS**,
  `s20114529564/tuple-2.json`; explicit tenant отказал до SQL, выбран non-current year,
  проверены mismatch/absence/inactive/grade/date/scheme/ambiguity/timezone/calendar/reuse/delete,
  scan bound и ambient transaction refusal;
- affected existing draft core: **64 tests / 194 assertions PASS** внутри первоначального
  unit batch **75/237**, `s20091317152/tuple-1.json`. Дополнение тестов snapshot не меняло core;
  первый application **19/93** сохранён в tuple-2 как предыдущий test input.

Interleaved second connection реально commit school+term+calendar correction после первого
owner read: читатель получил целиком прежнее поколение, следующий read — целиком новое,
expected old revision — refusal. Test проверяет actual isolation/read-only settings. Это
локальная PG consistency qualification, **не HTTP/human authorization или historical closure**.
Fixtures используют настоящие owning rows без детей; CalendarDay events отключены только
при fixture setup, чтобы не вызывать неотносящийся schedule recalculation.

[Evidence/result](../../../storage/hybrid/edufy-context-snapshot/20261105T160008Z/result.json)
содержит raw suite receipts/inputs/hashes, checks, review, source inventory и preservation.
Run-owned compose override использует подсеть, выбранную из **нового** Docker inventory;
предыдущая подсеть не переиспользована вслепую, чужие сети не менялись. Manifest обновлён
штатно: SchoolOrg tests Feature16→17, Unit4→5; fingerprints вручную не редактировались.
Scoped Pint/syntax, workspace/manifest/contracts/export и final ledger PASS (violations0),
новые32 links PASS. Preservation98204 file/link hashes PASS: missing/unexpected0, старые ledger
prefixes, HEAD/tree/staged/pins, 79 locks/283 manifests и preexisting Docker networks сохранены.
Промежуточные bookkeeping failures сохранены рядом с итоговыми receipts.
Model/upload/full/release/images/package suites не запускались.

**Следующий на момент context slice Contingent interval reader впоследствии реализован**:
[контракт/actual tests/admission limits](27_CONTINGENT_CLASS_TERM_ROSTER_INTERVALS.md).
На момент этого snapshot требовались: enumerable class participation за selected dates, exact current revision и native
SchoolOrg consumer; opening baseline/change frontier должны возвращаться честно как missing/
unknown, пока нет owning доказательства. Current `ActiveStudentRoster.is_active` не заменяет
исторические intervals, departed students нельзя терять. Затем требуются baseline/frontier
closure и Journal held-session universe/counts/unmarked с roster/group/calendar bindings и
human object authority. SchoolOrg определяет local Journal port, Journal — adapter/binding,
без cyclic Composer require и прямого SQL к соседнему модулю.

Остаются factual inputs: SchoolOrg historical calendar frontier/materialization; report-specific
principal/object/action/assignment admission; утверждённые processing/retention/subject-map/
hold/preview policies до sensitive persistence; own durable versions/audit/reopen/status/reconcile;
Files school visibility callback, immutable bytes/version receipt и school-compatible status
(нынешний status Government-specific). Native approval/N3.1 и полный T.2/S.2 не закрыты;
package integrations остаются последним этапом прежнего плана.

## Продолжение source queue — 2026-11-05

Journal retained current session inventory впоследствии завершён:
[owning SQL/DTO/revisions, actual native consumer и реальные проверки](28_JOURNAL_CLASS_TERM_SESSION_INVENTORY.md).
Его отдельный admission default unavailable; production authority не квалифицирована.
Предыдущие указания «следующий Journal inventory» выше относятся к состоянию этого блока.
Текущий следующий source slice — SchoolOrg retained dated class/group membership intervals snapshot;
Contingent interval enumeration уже готова, verified opening baseline/change frontier ещё missing.
Inventory не opportunities/attendance denominator и не historical materialization/closure.
