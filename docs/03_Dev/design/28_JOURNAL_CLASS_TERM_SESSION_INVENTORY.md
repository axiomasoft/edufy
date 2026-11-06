---
type: implementation-note
created: 2026-11-05
owner: Journal
status: retained_current_inventory_implemented
---

# Journal: retained current session inventory одного class/org_term

Самостоятельный source slice T.2 существующего ECOSYSTEM-EVOLUTION: owning SQL adapter,
SchoolOrg-owned local reader/DTO, exact revision и actual native SchoolOrg consumer.
Действуют [ADR-009](../ADR/ADR-009_school_process_ownership.md),
[T.1](24_CLASS_TERM_ATTENDANCE_REPORT.md), [draft core](25_CLASS_TERM_ATTENDANCE_DRAFT_CORE.md),
[context](26_SCHOOLORG_CLASS_TERM_CONTEXT_SNAPSHOT.md) и [roster intervals](27_CONTINGENT_CLASS_TERM_ROSTER_INTERVALS.md).
Inventory утверждает только **нынешние сохранённые занятия и их состояния**, с current
структурной применимостью. Это не attendance denominator, полный universe или closure.

## Владельцы, admission и consumers

[ClassTermSessionInventoryReader](../../../modules/school/SchoolOrg/src/Contracts/ClassTermSessionInventoryReader.php)
принадлежит SchoolOrg. Его реализация
[ClassTermSessionInventoryEloquentReader](../../../modules/school/Journal/src/Infrastructure/Reporting/ClassTermSessionInventoryEloquentReader.php)
связана Journal provider: Journal уже требует SchoolOrg. SchoolOrg не требует Journal,
не читает его SQL и не импортирует его implementation. Journal читает только свои sessions;
SchoolOrg teaching/group facts получает через свой public Contracts port. Новых manifests,
locks, migrations, permissions, endpoints или writers нет.

[AttendanceSessionReadAdmission](../../../modules/school/SchoolOrg/src/Contracts/AttendanceSessionReadAdmission.php)
— отдельный trusted current report-specific source admission для exact actor/context.
Actual SchoolOrg binding `UnavailableAttendanceSessionReadAdmission` всегда отказывает.
Входные UUID, DTO/body policy refs, Teacher/Homeroom, Contingent Director/Admin и даже
положительный roster admission **не открывают** Journal read. Production protocol текущего
principal/object/action/assignment/policy ещё отсутствует. Будущий admission должен покрывать
чтение candidate teaching/group/session metadata, включая явно unresolved school/year streams.
Все его вызовы идут до sensitive IO и перед возвратом, вне SQL transaction. Подмена binding
в тестах `SessionAdmissionFixture` — явный synthetic allow/deny fixture, не qualification authority.

[AttendanceReportSessionDrafts.prepare](../../../modules/school/SchoolOrg/src/Application/Reports/AttendanceReportSessionDrafts.php)
— реальный native consumer. Получает exact current context, вызывает local inventory port с
optional expected revision, затем pure `AttendanceReportDrafts.prepareObservedSessions`.
Возвращает отдельно `selected`, `context`, `inventory`, `document`: selected intent не
подменяется owner facts. Pure helper сверяет selected IDs, context revision и dates; переносит
только source envelope/revision/times. Session/group/teaching IDs и rows не копируются в draft.
Accompanying inventory — sensitive transient DTO, не публичный HTTP response/storage.

Whole `sources.context` и `sources.attendance` остаются partial, checkpoint=null;
roster этого consumer остаётся missing (существующий отдельный roster consumer сохранён).
Counts все null, metric incomplete, diagnostic preview всегда nonconfirmable. Report source
unit остаётся frozen schema `student_session`, но gaps явно говорят, что student opportunities
и attendance ещё не прочитаны. Это не присваивает inventory единицу denominator. Source revision
связывает inventory; human authority из DTO не выводится. Approval/export/persistence отсутствуют.

## Actual sources и смысл применимости

Реальные bindings: `ClassSessionWriter → ConductLesson`, Timetable writer → Journal adapter
→ `SynchronizeSessions`; `AttendanceWriter → MarkAttendance`. Migration ограничивает session
status `planned/held/cancelled`, delivery `onsite/remote` и XOR class/group. `conduct` переводит
planned→held, `amend` меняет тему held, `cancel` переводит held→cancelled. Materializer создаёт
planned/cancelled candidates, обновляет только planned, сохраняет held/cancelled и может
**физически удалить** устаревший planned. Discipline FK задаёт cascade к teaching, но session→teaching restrict защищает referenced
teaching от такого удаления. Retained rows/hash не восстанавливают утраченную историю. Эти writers не изменены.
Attendance имеет свои student/session/date/status rows, corrections/absence effects;
новый inventory их **не читает**, не подменяет ими sessions и не вызывает partial checkpoints.
Journal dailyMetrics — другой school/day ratio; среднее daily percentages не вычисляется.

[ClassTermTeachingReader](../../../modules/school/SchoolOrg/src/Contracts/ClassTermTeachingReader.php)
→ [ClassTermTeachingEloquentReader](../../../modules/school/SchoolOrg/src/Infrastructure/ClassTermTeachingEloquentReader.php)
добавляет owning current structural projection, не расширяя старые `JournalSubjectReader` и
`ScheduleSource`. Последний уже различает group с собственным class_id и межклассовую группу
без класса; `JournalSubjectReader.groupMembersAmong` имеет dated membership predicate, но
не выдаёт coherent revisioned class/term interval inventory. Его вызов не заменяет будущий
membership snapshot. Новая projection не читает student membership или teacher identity.

| Candidate | Наблюдаемое правило |
|:--|:--|
| Direct class teaching | `ClassSubject.class_id == selected class`, group=null. Year берётся из freshly validated selected class/context. |
| Class-bound group | Group.class_id == selected class, exact school/year; subject адресован этой группе, class=null. Даже inactive group сохраняется для исторических dates; current activity не стирает held rows. |
| Cross-class group | Group.class_id=null, exact selected school/year. Sessions возвращаются отдельно как unresolved, никогда не приписываются классу по year/name/kind. Нужен dated membership/roster intersection и obligation policy. |
| Other class/year/school | Не приписывается и не входит в returned rows/dependencies. Никакого global cross-tenant integrity scan. |

Groups выбранного класса с неверным year дают `group_year_mismatch`, а не silent exclude.
Relevant teaching с нарушенным XOR даёт ambiguity refusal. Из groups выбираются все current
rows с selected class независимо от year (для проверки mismatch), плюс school/year groups с
class=null. Из subjects — selected class и candidate group IDs. У groups/subjects нет
historical valid-from teaching scope; current association не доказывает её значение на дату урока.
Несколько teachings одной discipline не сливаются: owning identity — class_subject_id.

Journal читает union трёх explicit school/date веток: selected class_id, candidate group_id,
relevant class_subject_id. Это обнаруживает mismatch даже если session audience и teaching
разошлись. Overlap запросов дедуплицируется по row UUID в одном MVCC snapshot. Date interval
включает обе term boundaries; outside dates не становятся cancelled и не входят в digest.
Relevant session обязана exact match teaching class/group, допустимые date/state/mode и
уникальный `(class_subject_id,date,period_id|null)` slot. Orphan/несовместимый teaching,
invalid state/date, duplicated identity/slot дают refusal. DB FK/check/unique также сохраняются;
unit negatives не выдаются за обход этих actual PG constraints. Отсутствующий selected context,
чужой tenant, stale revision, ambiguity, overflow и SQL failure не возвращают cached positive.

## Snapshot, exact projection revision и times

Каждый owning reader требует собственный top-level PostgreSQL transaction, без ambient tx:
`REPEATABLE READ READ ONLY`, writer PDO, explicit school predicates и штатный tenant SQL guard.
SchoolOrg groups/subjects принадлежат одному SchoolOrg MVCC snapshot, Journal branch queries
— одному Journal snapshot. Нет SQL-lock, HTTP/Files/Notifications IO или write под transaction.

Journal берёт fresh context + teaching projection до своего read, затем снова проверяет
те же context/teaching revisions после collection и admission перед disclosure. SchoolOrg teaching
reader также bracket-checks context. Это **bracketed equality отдельных snapshots**, не combined
atomic generation, historical frontier, writer fence или ABA proof. Любое изменение после
snapshot boundary возможно; равенство digest не предоставляет authority следующей операции.

`observedAt` — PostgreSQL statement_timestamp первого snapshot SELECT соответствующего owner;
`fetchedAt` — UTC reader clock после collection. Проверяется порядок instants. Times не входят
в source revision, не являются временем изменения row, watermark или closure. Teaching times
не выдаются за Journal observation. Draft hash, в отличие от revision, связывает source times.

| Revision | Fixed projection v1, входящая в SHA-256 |
|:--|:--|
| `schoolorg.class-term-teaching.v1` | exact selection + context revision; groups: id, school_id, academic_year_id, class_id, kind, is_active, created_at, updated_at; subjects: id, school_id, class_id, group_id, discipline_id, created_at, updated_at |
| `journal.class-term-session-inventory.v1` | exact selection + context revision + teaching revision + term dates; sessions и unresolved sessions с applicability; dependencies — exact deduplicated candidate session rowset |
| Session row | id, school_id, class_id, group_id, class_subject_id, date, period_id, timetable_entry_id, status, delivery_mode, created_at, updated_at |

Lists сортируются по UUID; fixed owning JSON field order/typed null/bool/string, compact UTF-8,
без normalization/trim; timestamps UTC с microseconds. Это projection encoding, не новый общий
canonical JSON protocol. All projected values и row membership включены: insert, physical delete,
status/date/audience/provenance correction даже без updated_at меняют revision или дают refusal.
Timetable entry/period IDs — наблюдаемые retained references, не результат нового Timetable
read: owning timetable contents/year/slot validity и historical materialization этим slice не
подтверждены. Их removal/nulling/correction в session projection меняет revision; изменение
самой Timetable row не входит в этот digest и остаётся отдельным source input/gap.
Teacher IDs, topic/notes, room, attendance/absence/student facts не читаются/не входят; их изменения
через общий updated_at могут консервативно изменить digest. Rebinding teaching/group меняет
owning revision/selection даже при той же session. Никакой max(updated_at) substitution.

`expectedRevision` всегда сравнивается после **нового** owning read; mismatch →
`session_inventory_changed`, changed dependencies/context могут дать более ранний integrity/stale
refusal. Новое содержание не подставляется автоматически под прежний draft. SQL QueryException
санитизируется без previous exception/SQL bindings, fallback/cache отсутствуют.

RowLimit 1..10000, интервал максимум366 local dates. Groups combined и subjects combined
ограничены отдельно, Journal — distinct candidate sessions. Каждый SQL branch получает limit+1,
overflow возвращает refusal, не truncated success. IDs передаются пачками по200. Запросы overlap
читают row максимум по одной class/group/subject ветке. Current context имеет свои прежние bounds.
Внешние classes/years не раздувают scope; unresolved streams данного school/year учитываются
консервативно, но не становятся class sessions. Результат не доказывает полный timetable universe.

## Evidence, ограничения и следующий slice

Фактические команды, receipts, test IDs/hashes, intermediate RED и итог сохранены в
[evidence/result](../../../storage/hybrid/edufy-session-inventory/20261105T170000Z/result.json) и
[validation map](/home/vostrikov/.local/share/swissknifeman/workspaces/axioma/projects/edufy/plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md#t2-journal-inventory).
Selection сделан до runner. Actual native consumer тестируется в **Journal owning application
composition**, поскольку SchoolOrg Composer не требует Journal; это тот же production SchoolOrg
consumer/Journal binding, без cyclic require. Positive authority — explicit fixture; guarded PG16
test owner login не runtime principal/policy qualification. Старые unrelated GREEN не повторяются.

Следующий доступный owner slice: **SchoolOrg retained dated class/group membership intervals
snapshot**, exact context/teaching revision, joined_at inclusive/left_at exclusive, собственная
current source admission и ambiguity checks, включая cross-class candidate groups. Native consumer
должен сохранить индивидуальные IDs вне draft. Это добавит вход для roster∩group на дату,
но само не даст approved obligation policy, historical teaching/calendar baseline/frontier,
verified Contingent opening baseline/change frontier, Journal full materialization/session universe,
expected opportunities/statuses/unmarked и closure. Contingent interval enumeration уже готова.

Current report principal/object/action/assignment admission и approved processing/retention/
subject-map/hold/preview policies ещё нужны до sensitive persistence, audit/reopen/status/reconcile,
human decisions, school approval и Files exact-version receipt/visibility/school-compatible status.
Ни пустой inventory, ни ended term/current calendar exceptions не снимают эти gaps.
Full T.2/N3.1/C2/C3/P8.3/P8.4/rollout не приняты; package integrations остаются завершающим этапом.
