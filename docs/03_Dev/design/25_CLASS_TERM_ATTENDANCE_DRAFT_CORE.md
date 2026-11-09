---
type: implementation-note
created: 2026-11-05
owner: SchoolOrg
status: partial_native_T2A
---

# T.2-A — нативное ядро draft и диагностического preview

Завершена доступная **pure-часть T.2-A**, предусмотренная [T.1](24_CLASS_TERM_ATTENDANCE_REPORT.md)
при отсутствии report-specific processing/retention/subject-map policy. Это работающий native
код SchoolOrg, проверенный owning unit runner; **полный T.2-A и T.2 не приняты**.
Нет sensitive persistence, новых endpoints/permissions, current actor/object admission,
owning status/reconcile, school approval или Files effect. Subsequent companion
[current context reader/native consumer](26_SCHOOLORG_CLASS_TERM_CONTEXT_SNAPSHOT.md) реализован
после этого pure slice; historical sources/closure всё ещё отсутствуют.

## Реализованная поверхность

[AttendanceReportDrafts](../../../modules/school/SchoolOrg/src/Application/Reports/AttendanceReportDrafts.php)
скрывает schema loading, semantic checks, арифметику и binding за тремя операциями:

| Метод | Результат и ограничение |
|:--|:--|
| `prepare(scope, documentId, authorId)` | Candidate r1 с selected scope, missing sources и nullable counts/revisions/times/policy. `illustrative` не удостоверяет источники. Никаких owner reads или записей. |
| `prepareObservedContext(context, documentId, authorId)` | Pure mapping настоящего companion owner context в transient draft; whole context partial, counts null. DTO не предоставляет human authority. |
| `prepareObservedRoster(context, roster, documentId, authorId)` | Pure exact context/roster binding и source envelope; не копирует individual IDs/intervals, не вычисляет counts. Actual owning reader отдельно требует source admission. |
| `revise(document, expectedRevision, editorId, changes)` | Только `author_assertions`; source/counts/metric/scope/template/decisions нельзя исправить user patch. Новая candidate revision/predecessor hash/editor ID; review/author confirmation/preview очищаются. Stale expected revision отклоняется. Это не конкурентный SQL fence и не replay protocol. |
| `preview(document, now)` | Структурная/semantic/hash проверка и [AttendanceReportPreview](../../../modules/school/SchoolOrg/src/Application/Reports/AttendanceReportPreview.php) с отсортированными blockers. `confirmable` **всегда false**; confirmation token не выдаётся. |

IDs/actor fields и policy refs этих pure методов — входные данные, а не проверенные
полномочия. Будущий owning writer обязан выполнить trusted principal/object/action admission,
прочитать реальные sources, связать subject map/policy и сериализовать persistence/replay.
Прямой вызов helper не предоставляет такого права. Companion reader добавил local provider binding; новых HTTP handlers нет.

## Template/schema и проверка данных

Модуль содержит точные bytes immutable T.1 release:
[template v1](../../../modules/school/SchoolOrg/resources/reports/class-term-attendance/v1/template.json) и
[schema](../../../modules/school/SchoolOrg/resources/reports/class-term-attendance/v1/report.schema.json).
Конструктор проверяет pinned SHA-256 обоих ресурсов и использует существующий
[Wire SchemaValidator](../../../packages/wire/src/Contracts/SchemaValidator.php) из уже объявленного
`edufy/wire`; Composer/pins/locks не менялись. JSON resource ID не регистрирует wire operation.
Ресурсы живут в owning package и доступны при его штатном vendor sync, без зависимости
production кода от корневого `docs/`. T.1 docs остаются исходным immutable design snapshot.
Новый release должен получить новый version и reviewed hashes; runtime fallback отсутствует.

Помимо schema, проверяются school audience, exact returned source scope, учебный term с
`starts_on < ends_on`, IANA timezone, exact complete coverage, observed_at <= fetched_at как
instants, count integrity, source/content/preview hashes, predecessor и human decision bindings.
Дубликаты provenance IDs отклоняются. Native input guard до schema отвергает float
(включая 80.0), nested objects/resources и рекурсивные/слишком глубокие arrays; JSON Schema
сама допускает integral float, а PHP arithmetic/canonical data требуют точных integers. Ошибки
[InvalidAttendanceReport](../../../modules/school/SchoolOrg/src/Application/Reports/InvalidAttendanceReport.php)
содержат только pointer/reason; source values/авторский текст не включаются в message.

N = present + late + remote; excused остаётся в D и не входит в N. В complete claimed input
D равен сумме пяти statuses, unmarked=0, session inventory counters известны и unresolved
planned=0. Null/partial/stale/unavailable/unknown дают incomplete metric с null N/D/percent.
Доказанный на уровне структуры complete claimed D=0 даёт not_applicable/percent=null;
это **не доказательство source completeness** и не разрешает approval. Показания даже
самосогласованного body не являются owning observation.

Расчёт выполняется integer long division до четырёх знаков ratio с half-up rounding в percent
до двух знаков. Он не использует float или N×10000, поэтому не переполняется на допустимом
safe JSON integer limit. Проверены 1/32→3.13%, excused-only→0.00%, разные daily denominators
→10.00% вместо 50%, near-maximum counts и очень малая доля. Промежуточная сумма для integrity
не превращает missing counts в факты 0.

Private encoder ограничен schema domain: ASCII object keys, safe integers, UTF-8 strings/null
и arrays, без float. Он соответствует T.1 canonical bindings в этой области, не является общей
JCS библиотекой. Retained T.1 examples проверяют реальные межъязыковые hashes из Python T.1
против native PHP реализации. Source/content/schema/template hashes различаются по назначению.

## Блокировка effect и данные проверки

Два blockers нельзя убрать полями body: `school_report_admission_unavailable` и
`class_term_source_read_unqualified`. Остальные объясняют missing policy/assignment/source,
incomplete metric, unreviewed inference/correction, отсутствие human decisions, истёкший preview,
неоконченный school-local term и future source observation. Временная граница term проверена
на точном local midnight; timestamps с различными offsets сравниваются как instants.

Наличие роли в body, policy string, source revision string, старого approval/preview hash не
создаёт авторизацию. Код не выдаёт school-approved версию, не принимает Files manifest как
результат draft workflow и не пишет Journal. Existing AiCore TchReport(final), Government
reporting, K2 и unregistered visibility сохраняют прежние границы.

[AttendanceReportDraftTest](../../../modules/school/SchoolOrg/tests/Unit/Reports/AttendanceReportDraftTest.php)
и fixtures находятся у SchoolOrg. Три retained T.1 examples — структурные примеры; остальные
counts и `fixture-untrusted-*` source/policy claims — явные synthetic/adversarial данные.
Resealed negative fixtures изолируют ошибки period/coverage/counts/metadata от hash tamper.
Ни одна fixture не выдаётся за actual source revision или реальные школьные данные.

## Evidence и следующий самостоятельный slice

Selection сохранён до запуска. `tools/bin/suite school SchoolOrg unit --filter=AttendanceReportDraftTest`
дал **64 tests / 194 assertions PASS** в `s1756473702735`; предыдущий набор 46/137 PASS в
`s1747013665098`. Промежуточные semantic61/188 (`s1748543672503`) и native-value63/192
сохранены как предыдущие input revisions; финальный64/194 включает review-fix native data guard. Предварительные отказы address-pool и отсутствовавшей регистрации нового
теста в active ledger сохранены как failures, не тестовые PASS. Для временной run-owned сети
использован явный non-overlapping subnet через сохранённый compose override; чужие сети не
изменялись. Standard wrapper, vendor freshness и owning test runner сохранены.
[Evidence/result](../../../storage/hybrid/edufy-report-draft/20261105T133549Z/result.json) содержит
raw receipts/hashes, review, structural checks, сохранность initial tree/history и границы claims.

**Следующий на момент pure core source slice — SchoolOrg exact context snapshot — впоследствии
завершён**: [контракт/проверки](26_SCHOOLORG_CLASS_TERM_CONTEXT_SNAPSHOT.md). Его scope: school/class/year/
org_term с quarter scheme/number/labels/grade/date/timezone и owner revision/calendar binding.
Прежние `SchoolClassData`/`JournalTermData` не расширены; новый owning contract проверяет
exact tenant/school/year/grade/ambiguity и согласованную projection revision. Current calendar
не historical completeness/Journal closure. Actual PG16 application22/108 и новый unit21/63 PASS
имеют собственное evidence, distinct от этих pure unit64/194. Contingent
[retained intervals/native consumer](27_CONTINGENT_CLASS_TERM_ROSTER_INTERVALS.md) впоследствии
реализованы с default-unavailable source admission и explicit baseline/frontier gaps. Текущая
очередь — Journal held-session inventory, затем source closure/authority/policy/persistence.

В T.2-A остаются genuine operation-specific report permissions/principal/object admission,
revisioned processing/retention/subject-map policy, storage/audit/reopen и owning status/reconcile.
Их отсутствие не мешает самостоятельному context source slice; sensitive storage остаётся
закрытым. Затем Contingent historical enumeration/baseline/frontier и Journal class/term
held-opportunity source/closure с current authority и exact roster/group/calendar revisions.
Для Journal — SchoolOrg-owned local reader interface и Journal adapter, без cyclic require.
School approval/N3.1 native effect и Files school callback/exact-version receipt/status требуют
собственных owner qualification; current files.attachments.status Government-specific.
Package bindings/Actions остаются завершающим этапом. C2/C3/P8.3/P8.4/rollout не закрываются.

## Продолжение source queue — 2026-11-05

Journal retained current session inventory впоследствии завершён:
[owning SQL/DTO/revisions, actual native consumer и реальные проверки](28_JOURNAL_CLASS_TERM_SESSION_INVENTORY.md).
Его отдельный admission default unavailable; production authority не квалифицирована.
Предыдущие указания «следующий Journal inventory» выше относятся к состоянию этого блока.
Текущий следующий source slice — SchoolOrg retained dated class/group membership intervals snapshot;
Contingent interval enumeration уже готова, verified opening baseline/change frontier ещё missing.
Inventory не opportunities/attendance denominator и не historical materialization/closure.
