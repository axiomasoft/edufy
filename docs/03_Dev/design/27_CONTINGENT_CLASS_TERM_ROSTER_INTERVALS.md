---
type: implementation-note
created: 2026-11-05
owner: Contingent / SchoolOrg
status: source_slice_implemented_admission_unavailable
---

# Contingent: retained enrollment intervals одного class/org_term

Завершён самостоятельный T.2 source slice существующего ECOSYSTEM-EVOLUTION: owning
Contingent SQL reader перечисляет сохранённые enrollment intervals за выбранные даты,
выдаёт exact current projection revision и имеет actual native SchoolOrg consumer.
**Полнота исторического roster не доказана. Production read admission недоступен**;
положительные scoped SQL/consumer tests используют явно названный admission fixture.
Report authorization, policy, sensitive persistence, approval и Files не приняты.
Действуют [T.1](24_CLASS_TERM_ATTENDANCE_REPORT.md),
[ADR-009](../ADR/ADR-009_school_process_ownership.md) и
[SchoolOrg context snapshot](26_SCHOOLORG_CLASS_TERM_CONTEXT_SNAPSHOT.md).

## Owning surface и admission

[ClassRosterIntervalsReader](../../../modules/school/Contingent/src/Contracts/ClassRosterIntervalsReader.php)
связан Contingent provider с
[ClassRosterIntervalsEloquentReader](../../../modules/school/Contingent/src/Infrastructure/Reporting/ClassRosterIntervalsEloquentReader.php).
Он принимает exact `ClassTermContext`, canonical actor ID, optional expected source revision
и row limit 1..10000. SchoolOrg, term/year/class/grade/dates/timezone проверяются fresh
SchoolOrg reader, а не присланными labels/dates. Выбранный year не заменяется current year.

Student IDs и индивидуальные intervals — sensitive. Новый trusted local port
[AttendanceRosterReadAdmission](../../../modules/school/SchoolOrg/src/Contracts/AttendanceRosterReadAdmission.php)
принадлежит report owner SchoolOrg и требует current principal, exact report object/action/
assignment и processing-policy admission. Его actual production binding
[UnavailableAttendanceRosterReadAdmission](../../../modules/school/SchoolOrg/src/Application/Reports/UnavailableAttendanceRosterReadAdmission.php)
всегда отказывает с `report_roster_read_admission_unavailable`. Это требуемый вход, **не новый
работающий authorizer**, grant или service capability. Actor UUID/role/body policy refs,
старые Contingent Director/Admin grants и teacher role не открывают reader.

Admission вызывается до первого enrollment SELECT и повторно перед возвратом result;
оба вызова вне SQL transaction. Ambient transaction, wrong/unset/platform/person tenant
отклоняются до admission IO. Новых HTTP/write surfaces, permissions, policies, grants,
таблиц, audit/outbox или report storage нет. Existing metadata-only diagnostic path доступен
как прежде; новый roster path по умолчанию отказывает до sensitive source SQL.

## Какие факты перечисляются

Actual writers `EnrollmentWriter`/named FSM edges закрывают прежние school/class episodes
и открывают новые при class transfer, school transfer, leave/return и promotion. Reader
сохраняет это владение, ничего не пишет и не вызывает checkpoint `observe`.
`ActiveStudentRoster.forClass` остаётся current `is_active` roster; `JournalStudentReader`
проверяет известные student IDs, а не предоставляет историческое перечисление. Они не изменены.

Для term с включительными local dates `[starts_on, ends_on]` reader выбирает class rows:
`school_id=selected school`, `class_id=selected class`, `enrolled_at <= ends_on` и
`left_at IS NULL` либо **`left_at > starts_on`**. Branches disjoint, без SQL OR/UNION и
без отключения tenant guard. `is_active`/school `status` не используются как historical filter.
Departed/reentered students и current academic_leave не пропадают из прошлого периода.

Для найденных student IDs в том же MVCC snapshot читаются:

- все overlapping class episodes этих students в этой школе, включая другие классы,
  как dependencies для выявления historical ambiguity;
- overlapping school episodes этих students в этой школе без active/left filter.

Own [mapping](../../../modules/school/Contingent/src/Application/Reporting/ClassRosterIntervalMapping.php)
проверяет tenant, dates/order и current row state consistency. Непустые class episodes
одного student в выбранном периоде не должны пересекаться, включая other-class conflict;
school episodes также не должны пересекаться. Для каждого target class segment нужна
ровно одна school episode, покрывающая весь segment. Orphan/partial coverage, overlap,
duplicate row и invalid date/state — explicit refusal, без silent trimming или first row.
Reader не проверяет глобальные episodes в другой школе и не выдаёт такой completeness claim.

`enrolled_at` включительно, `left_at` исключительно. Сегмент ограничивается term как
`[max(enrolled_at, starts_on), min(left_at ?? ends_on+1, ends_on+1))`.
Join в последний день включается; leave ровно в первый день исключается. Adjacent transfer
segments не пересекаются. Разрешённый writer zero-length episode не даёт участия; если
row попала в scan, она остаётся hash dependency. Class episode не склеивается через school
readmission boundary: provenance требует одну подтверждающую school episode на segment.

[ClassRosterIntervals](../../../modules/school/Contingent/src/Contracts/ClassRosterIntervals.php)
содержит transient sensitive `intervals`: student_id, class_enrollment_id,
school_enrollment_id, original enrolled_at/left_at, from_inclusive/until_exclusive.
Other-class rows не экспортируются. Это текущие retained facts о прошлых датах, **не доказательство
всей прошлой истории**, не subject-map policy или право их раскрывать. Текущий education_form
и status не выдаются за temporal obligation/exemption policy; attendance denominator не вычисляется.

## Consistency, revision и повторное использование

Contingent queries выполняются в своём top-level PostgreSQL `REPEATABLE READ READ ONLY`
transaction через writer PDO, owning Eloquent models и explicit tenant predicates. Primary,
related class и school row sets видят одно поколение. Каждый из трёх наборов ограничен
rowLimit; student ID batches по200, дополнительная row даёт `roster_scan_limit`, а не
успешный truncated scan. Interval ограничен366 local dates. SQL-lock и external IO отсутствуют.

SchoolOrg context перечитывается с exact expected revision **до и после** owning roster
transaction, admission — вне неё. Изменение metadata между этими checks даёт отказ.
Это bracketed equality checks отдельных owner projections, **не один атомарный общий snapshot
SchoolOrg+Contingent и не concurrent effect fence**. Изменение после snapshot boundary возможно;
authority и source fencing будущего approval ещё требуются. ABA при восстановлении прежних
values/timestamps не исключён. Старый result не является бессрочной current lease.

Revision: `contingent.class-term-intervals.v1:<sha256>` от compact UTF-8 fixed projection JSON:
contract version, exact selected IDs, SchoolOrg context revision, from/until_exclusive,
все enumerated related class и school projections. Rows сортируются по UUID, keys — ASCII
sort; current owner timestamps нормализованы в UTC с microseconds. Включены:

| Набор | Exact поля |
|:--|:--|
| Class rows | id, school_id, student_id, class_id, enrolled_at, left_at, is_active, created_at, updated_at |
| School rows | id, school_id, student_id, enrolled_at, left_at, status, created_at, updated_at |

Row membership/insert/delete, period/scope/context, corrections без updated_at тоже меняют
digest. Это content address, не monotonic change frontier. Никакие names, diagnoses, reasons,
order/file refs, grades/attendance rows или staff/guardian lookups не читаются.

`observedAt` — statement_timestamp первого SELECT owning roster snapshot. `fetchedAt` —
clock reader после получения rows и post-read context/admission checks. Это observation/fetch
time, не correction time/closure/watermark. Times не входят в source revision; они входят в
T.1 source/content hashes. Новый read с `expectedRevision` всегда перечитывает actual rows;
отличие даёт `roster_changed`, отсутствие/ambiguity/integrity/deny/outage не использует старый
positive. SQL QueryException с student bindings заменяется на non-payload
`roster_source_unavailable` **без previous exception**; raw error не идёт в report boundary/log.

## Native SchoolOrg consumer и blockers

[AttendanceReportRosterDrafts.prepare](../../../modules/school/SchoolOrg/src/Application/Reports/AttendanceReportRosterDrafts.php)
реально разрешает source binding и передаёт actual DTO в `AttendanceReportDrafts.prepareObservedRoster`.
Pure mapping проверяет exact context revision и scope. `selected` intent и owner `context`
остаются раздельными. Source DTO/actor ID сами не удостоверяют authority; только trusted
source reader performs admission, а его production binding сейчас закрыт.

В transient document попадает **только source envelope**: returned_scope, exact revision/times,
available/current на момент observation, `completeness=partial`, `checkpoint=null` и gaps
`verified_opening_baseline_missing` / `authoritative_change_frontier_missing`.
Student IDs, enrollment IDs, individual intervals и derived roster counts не копируются в draft.
Context остаётся partial, Journal attendance missing, все counts/metric values null/incomplete.
Diagnostic preview всегда nonconfirmable с unconditional source/authority/policy blockers.
Новых human decisions/approvals/Files effects нет. Sensitive persistence остаётся закрытым.

## Реальные проверки и очередь

Selection сохранён до execution. Новый tests registry добавлен до runner discovery;
ledger дополнен **фактическими file-level outcomes** из native receipts, без synthetic PASS.
Штатные sequential batches:

| Owning selector | Результат |
|:--|:--|
| Contingent unit `ClassRosterIntervalsTest` | 16 tests / 43 assertions PASS, `s204330181809/tuple-1.json` |
| SchoolOrg unit `AttendanceReportRosterTest` | 3/19 PASS внутри67/213, `s204330181809/tuple-2.json` |
| Affected `AttendanceReportDraftTest` | 64/194 PASS в том же tuple-2 |
| Contingent application `ClassRosterIntervalsReaderTest` | 19/89 PASS, `s204551227015/tuple-1.json` |
| SchoolOrg application `AttendanceReportRosterConsumerTest` | 2/17 PASS, `s204551227015/tuple-2.json` |

Первоначальные SQL16/76 и consumer2/17 в `s204330181809` сохранены до SQL-error redaction fix.
Unit mapping/core не менялись после первого batch; их GREEN не повторялся. Actual PG cases
проверяют tenant/default deny до sensitive SQL, dated history/leave/reentry/boundaries, integrity,
limits трёх collections, correction/delete/reuse, real missing-table failure/redacted error,
second-connection commit и context change. Production role/permission/revoke protocol **не**
квалифицирован: positive/deny-after-read admission — explicit `RosterAdmissionFixture`.

[Evidence/result](../../../storage/hybrid/edufy-roster-intervals/20261105T163015Z/result.json)
содержит raw receipts/hashes, source inventory, review, scoped static checks и preservation.
Application uses guarded PG16 test owner login, не foreign `runtime_app`. Fresh Docker inventory
определил subnet override только для собственных suite runs; старые ресурсы не чистились.
Manifest обновлён штатно, Composer/manifests/locks/pins не менялись. Full/model/upload/release/
images/package suites не запускались. Scoped syntax/Pint/workspace/manifest/contracts/export/
ledger PASS, violations0; новые31 links PASS. Workspace preservation98518 hashes: missing/
unexpected0, прежние ledger prefixes/HEAD/tree/staged/pins и locks/manifests сохранены.
Отдельный external network comparison обнаружил пересоздание agelto_core_test_core с прежними
labels/config/subnet; её ID сохранность не заявляется, команд её изменения не выполнялось.
Own run networks после штатного cleanup отсутствуют.

**Следующий доступный owner slice — Journal class/org_term held-session inventory snapshot**:
SchoolOrg-owned local reader port, Journal adapter/binding без cyclic require или SQL к соседу;
exact context/roster revisions, session statuses и explicit materialization/closure gaps.
Нельзя выводить expected opportunities из числа attendance rows или усреднять daily percentages.
Source read admission и privacy boundary обязательны и там. Inventory сам не доказывает
denominator, unmarked или полноту исторической разметки.

Остаются factual inputs: approved report-specific principal/object/action/assignment/processing
admission; verified Contingent opening baseline/change frontier; SchoolOrg historical calendar
baseline/frontier и timetable materialization; Journal held opportunities/counts/unmarked/closure
с roster/group/calendar binding; approved retention/subject-map/hold/preview policy до sensitive
storage; own durable versions/audit/reopen/status/reconcile/approval; SchoolOrg visibility и Files
immutable bytes/version receipt/school-compatible status. Full T.2-A/T.2/N3.1/S.2 и C2/C3/P8.3/P8.4
не закрыты. Package integrations остаются завершающим этапом прежнего плана.

## Продолжение source queue — 2026-11-05

Journal retained current session inventory впоследствии завершён:
[owning SQL/DTO/revisions, actual native consumer и реальные проверки](28_JOURNAL_CLASS_TERM_SESSION_INVENTORY.md).
Его отдельный admission default unavailable; production authority не квалифицирована.
Предыдущие указания «следующий Journal inventory» выше относятся к состоянию этого блока.
Текущий следующий source slice — SchoolOrg retained dated class/group membership intervals snapshot;
Contingent interval enumeration уже готова, verified opening baseline/change frontier ещё missing.
Inventory не opportunities/attendance denominator и не historical materialization/closure.
