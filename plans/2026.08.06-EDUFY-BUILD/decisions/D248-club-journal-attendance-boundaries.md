---
id: D248
date: 2026-09-15
status: accepted
item: P7.4
items: ['P7.4']
supersedes: []
superseded_by: null
actor: 'Codex / gpt-5.6-sol / high; explicit owner-authorized scoped design'
---

# D248 — Read-граница уроков и школьная авторизация посещаемости секции

## Решение

Владелец явно разрешил уточнить существующий P7.4 без нового item: dependency
Clubs → Journal в карте P0.9, typed Journal read уроков на дату/интервал,
tenant-safe binding, школьная attendance authorization, Files/Inputs/Validation/tests.
Дословный запрос сохранён в brief/01-refinements.md; provider-written текущий
owner-message digest и route — artifacts/P7.4-design/route-evidence.json.
Это design-разрешение на указанный контракт; продукт выполняется отдельным plan-run.
P0.9/P3/P4/P16 и их исходы не переоткрываются. D89 сохраняет режимы и слепые зоны;
его запрет самостоятельной приписки ребра заменён только этим явным разрешением.
Исторические решения не переписываются и D89 целиком не отменяется.

### 1. Владение и DAG

P7.4 добавляет Journal в depends_on Clubs в таблице модулей, машинном JSON и
DAG `docs/03_Dev/design/19_MODULE_MAP.md`; рядом фиксируется эта конечная дельта.
В `deptrac.yaml` добавляется ровно JournalContracts к разрешениям Clubs.
Топологический порядок уже допускает зависимость Clubs → Journal; обратного
Journal → Clubs, Clubs → Timetable, нового Platform bypass или suppression нет.
Journal → TimetableContracts уже разрешён; время звонков/эффективная сетка читаются
через порт владельца Timetable. SQL/Models sch_* остаются только в Timetable,
jrn_* — только в Journal. Clubs не получает foreign Eloquent/Builder/relations/SQL.

### 2. Минимальный Journal Contracts

`StudentLessonReader::forInterval(string $schoolId, array $studentIds,
DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array`:
PHPDoc list<string> UUID вход, array<string, StudentLessonReadResult> выход;
один результат на каждый дедуплицированный studentId. Это batch-поверхность,
не per-session N+1. Отдельный forDate не нужен: дата переводится в интервал
[локальная полночь даты, локальная полночь следующей даты) школы. Абсолютные
моменты сравниваются в UTC, TZ берётся существующим SchoolOrg Contracts SchoolReader;
неизвестная/невалидная TZ не подменяется UTC. DST-день не предполагает 24 часа.
Окно имеет startsAt < endsAt; интервалы полуоткрытые, точное касание не конфликт.

Readonly `StudentLessonReadResult`: studentId, schoolId, startsAt, endsAt,
`StudentLessonReadState` (complete/unavailable/not_applicable),
list<StudentLessonData> lessons, nullable string reason.
Readonly `StudentLessonData`: classSubjectId, nullable sessionId,
DateTimeImmutable startsAt/endsAt. Нет grade/attendance/homework/documents,
Model, Builder, Collection или чужого Domain enum. Связанный Contracts enum
и валидируемый PHPDoc generic сохраняют типизированность массива.
Complete требует reason=null и доказанное полное покрытие окна/состава/времени.
Only complete + lessons=[] означает «конфликтов нет».
Unavailable требует reason, lessons=[]; partial lessons не выдаются за полный ответ.
Not_applicable требует reason, lessons=[] и доказанную структурную неприменимость.
Недостающий ключ результата, invalid DTO/state/window, provider exception,
неподключённый reader, отсутствующие данные/материализация не становятся complete.

Reason-коды unavailable: unknown_student, unknown_timezone, incomplete_schedule,
unknown_period_time, incomplete_membership, owner_unavailable, invalid_result.
Not_applicable: no_enrollment_in_club_school — только при подтверждённом существовании
ученика и достоверном отсутствии датированного школьного зачисления в окне;
внешкольная секция получает external_club в Clubs без вызова Journal.
Живой пользователь без доказуемого student-факта — unknown_student, а не доказательство
межшкольной пары. Нет поиска школы ученика или уроков другого tenant.
Для multi-day окна без зачисления только в части окна оценивается датированный
состав на каждой локальной дате; неизвестный сегмент делает весь результат unavailable.

### 3. Реальный owner read и binding

JournalServiceProvider связывает scoped интерфейс с
Journal Infrastructure StudentLessonReader; constructor DI использует TenantContext,
Identity AccountReader/SchoolMembershipReader, Contingent JournalStudentReader, SchoolOrg JournalSubjectReader/SchoolReader и
Timetable Contracts LessonWindowReader. ClassSession — собственная Journal модель.
До любых запросов нужен явный школьный контекст, schoolId равен TenantContext.schoolId,
assertSchool подтверждает его. Platform/missing/mismatched context отклоняется
исключением без данных и без преобразования в not_applicable. Caller-input schoolId
не даёт права runForSchool. Clubs передаёт только школу уже авторизованной owner-строки.
Cache/binding не захватывает tenant/student Models; A→B→A и worker finally restoration
проверяются одним долгоживущим container. Read-фасад не пишет и не материализует уроки.

Состав уроков на дату определяется batch Contingent enrolledAmong(studentIds,
date, classId) для classId кандидатов и SchoolOrg groupMembersAmong на каждую
дату/groupId, а не наличием marks или attendance. Для school-level покрытия
используется enrolledAmong(..., classId=null); classIdsOverlapping/activeTeachingIds
допустимы для единичного student read, но не как loop на каждого участника batch.
Существование account IDs проверяется batch
AccountReader::notificationRecipientIds(studentIds) (существующая проекция живых
UUID, не отправка уведомления); exists допустим для единичного read. Наличие student-факта —
датированное Contingent зачисление или inSchool(...).student в той же школе.
Если этот существующий разрешённый порт не доказывает student-факт, включая
ученика другой школы без доступного подтверждения, ответ unknown_student/
incomplete_membership, а не guessed not_applicable. Подтверждённая структурная
неприменимость сохраняет not_applicable; отсутствие доступных фактов — unavailable. Граница left_at исключительна по существующему Contingent контракту;
состав подгруппы проверяется на дату конкретного урока. Если существующий порт не
даёт доказать принадлежность/полноту для сегмента, результат incomplete_membership.
Нельзя объявить неизвестный student подтверждённым только потому, что enrolled=false.

В Timetable добавляется конечный supporting readonly Contracts:
`LessonWindowReader::effectiveForInterval(string $schoolId,
DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): LessonWindowReadResult` и
`periodWindows(string $schoolId, array $requests): LessonWindowReadResult`
(PHPDoc list<LessonPeriodRequest>; request readonly: periodId, local date).
LessonWindowReadResult readonly: bool complete, list<LessonWindowData> lessons,
nullable reason; false всегда содержит reason и не обещает покрытие пустым списком.
LessonWindowData readonly: classSubjectId (nullable только для periodWindows),
local date, nullable periodId, nullable classId/groupId, status planned/held/cancelled
как validated Contracts string, startsAt/endsAt DateTimeImmutable. Period lookup
возвращает periodId/date, остальные неприменимые ID null; результаты объединяются
только по полному period/date ключу. Missing period/invalid times дают
unknown_period_time; effective coverage failure — incomplete_schedule.
TimetableServiceProvider scoped binding → Timetable Infrastructure LessonWindowReader.
Реализация переиспользует исправленный effective-day candidate/calendar/parity engine
P16.2/P3.3, собственные Period/TimetableEntry/LessonChange и SchoolOrg Contracts.
Никаких импортов Journal, новых Timetable writes/схем или новых зависимостей.

Journal объединяет полный effective план с собственными materialized held/cancelled
по (classSubjectId, local date, periodId), со временем через batch periodWindows.
Held/cancelled защищённые факты приоритетны над новым planned candidate; cancelled
не пересекается, held учитывается, план dedup'ится. Перенос учитывается на целевой
дате, added вне сетки включён, замены не создают вторую строку, календарные исключения
и подгруппы сохранены. Отсутствие jrn строки не означает отсутствие будущего урока:
полный план читается без зависимости от horizon materializer. Если план/полнота
недоступны, unavailable даже при пустой jrn выборке. Старый held с отсутствующим
period или неизвестным временем также unavailable; guessed time запрещено.
Загрузка batch/chunk по датам/UUID, не один SQL/read на ученика/занятие; тест query
budget учитывает число chunks/дней, не требует constant queries для бесконечного окна.

### 4. Attendance authorization — существующий разрешённый порт

Новой Identity permission-поверхности или гранта не требуется.
`Identity\Contracts\SchoolMembershipReader::inSchool(string $userId,
string $schoolId): SchoolMembershipData` уже даёт positions активного staff;
MembershipRoleSource сопоставляет admin/SchoolAdminRole и director/DirectorRole,
JournalPolicy уже использует admin/director как школьный административный write.
Owner binding — ContingentServiceProvider → SchoolMembershipEloquentReader.
Clubs импортирует только Identity Contracts, никогда эти реализации/роли/JournalPolicy.

ClubAttendancePolicy сначала проверяет owner session/club/tenant соответствие и
датированное активное club membership ученика. Допущенный активный руководитель
конкретной секции — ClubLeadership::canLead(userId,clubId) по D246/P7.2.
Альтернативный школьный admin branch требует schoolId != null, совпадающего явного
school context и inSchool(actorId, session.schoolId).positions с admin или director.
Отсутствующие/throwing/unknown membership facts дают отказ; учитель/методист/секретарь,
родитель/ученик, platform admin, ended staff, admin другой школы не удовлетворяют ему.
Школьный admin не становится club leader и не получает HoldSession/CancelSession
через этот fallback. Внешкольная секция допускает только verified leader.
Human actorId поступает из доверенного process entry, marked_by всегда он и NOT NULL;
UUID входа не доказывает полномочия, произвольный marked_by и AI-маркировка запрещены.
SessionId/studentId/clubId/tenant spoofing отклоняется до записи в любом overlap mode.

### 5. Режимы и отсутствие данных

| Read/пара | enforce | warn (сохранённый default) | off |
|:--|:--|:--|:--|
| complete, есть пересечение | отказ write/materialize | write + conflict warning + аудит | reader не вызывается |
| complete, нет пересечения | write | write | reader не вызывается |
| unavailable/exception/missing binding | отказ, причина проверки недоступна | write + unavailable warning + аудит | reader не вызывается |
| доказанная not_applicable | write + аудит «проверка неприменима» | write + тот же аудит | reader не вызывается; структурная неприменимость фиксируется по известным owner-фактам |

Неприменимость не превращается в no-conflict и не переписывает настройку на off.
Warn допускает сознательное бизнес-решение с явным предупреждением; tenancy/auth
остаются fail-closed при любом mode. Enforce откатывает owner candidate/session
write, attendance и outbox side effects; разрешённый safety-аудит отказа не содержит
данные другой школы. Материализация проверяет всех датированных активных участников
candidate, batch read выполняется до upsert; точечный урок проходит тот же фасад.
Scope D89 сохранён: уроки другой школы и external club не детектируются через bypass.
ClubOverlapResult readonly отражает mode, outcome clear/conflict/unavailable/not_applicable,
reason и конфликтующие typed lesson интервалы; off имеет отдельный outcome unchecked.
Возвращаемый writer/materializer результат несёт warnings, а не только запись в лог.

### 6. Files и проверки

P7.4 Files включает нормативную карту/одну Deptrac dependency, Journal и Timetable
названные Contracts/DTO/Infrastructure/providers, Clubs Policy/Overlap result/providers,
registries и тесты. Tables jrn_*/sch_* не изменяются; Clubs temporal migration сохраняется.
Required Reads перечисляют существующие порты и effective-day engine, D248 и producers;
новые planned файлы не объявляются уже существующими Required Reads.
Validation проверяет mode×data матрицу на write/materializer, truthful empty vs unknown,
реальный owner read со school/time/group/transfer границами, container A→B→A,
active/ended admin/director и verified/unverified/foreign leader, marked_by spoofing,
negative Contracts/SQL/DAG fixtures и actual test discovery. Старый global RED
не прячется; уровни/enforce/warn/off/allowlist/suppressions/baseline не ослабляются.
Files∩digest-inputs на нормативной карте обрабатывается штатным spec→product→closure
anchor split, без self-invalidating evidence bypass. Исходный dirty snapshot D235
сохраняется; shared journal/status/decision views обновляются владельцами с preimages,
чужой PHP/composer/миграционный diff не staged/committed этим design.

## Consequences

P7.4 остаётся единственным исполнителем уточнённого периметра и Not started до
отдельного plan-run; готовность контракта не объявляет продуктовые тесты зелёными.

**Переиспользовано:** D87/D88/D89, D245/D246/P7.1–P7.3, P16.2 effective-day,
Contingent/SchoolOrg dated membership, Identity SchoolMembershipReader и active-role
facts, существующий TenantContext и EventBus/outbox.
**Новое:** конечный typed read и supporting time/coverage Contracts, отдельная attendance
Policy, наблюдаемая unknown/mode матрица и ровно разрешённое Clubs→JournalContracts ребро.
Новый item, phase reentry, schema/permission grant или HTTP/UI не создаются.

RAG:— (проверенные repository ports, owner bindings, ClassSession/Period,
BuildSessionCandidates, нормативная карта и P7.4 до/после; evidence P7.4-design).

## Почему

Отклонены: прямой jrn_*/sch_* SQL в Clubs или Journal→Timetable Model;
полагаться только на пустую материализацию (не доказывает план); stub с complete=[];
заменить unknown режимом off; выдать platform-admin полномочия школьного admin;
ввести новый permission grant вместо существующего typed active-role порта;
переоткрыть P0.9/P16.2 или создать отдельный item. Supporting Timetable read выбран,
поскольку только владелец располагает периодами и effective-day engine; его read
не меняет write-семантику и сохраняет существующее направление Journal→Timetable.
