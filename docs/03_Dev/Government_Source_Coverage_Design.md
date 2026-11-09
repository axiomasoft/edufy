# Government: достоверное покрытие источника и восстановление отчётов

**Статус: проект принят, реализация разрешена владельцем 2026-10-17.** Точная команда: «Принимаю проект и разрешаю реализацию»; приняты D1–D6 версии SHA-256 `8123bb4959be3b083c6cf3ed056d687110a85eedd10e58ab09dfbedefbb7a81e` (Git `00c6e291`). Источник School ещё не реализован; A01–A12 и сквозная приёмка остаются OPEN. Production ещё не было: запуск с чистой установки не даёт основания придумывать историю до capture boundary.

Принят проект School-owned источника `government_reporting_source/1`: непрерывный захват минимальных школьных данных с go-live, сохраняемые исторические версии, полный исторический roster и ограниченно материализуемые снимки с commit cursor. Government строит свои поколения по этим снимкам, догоняет изменения до фиксированного cutoff и сверяет результат перед переключением pointer. Platform сохраняет lifecycle-функцию. Данные до границы захвата остаются unknown; первый запуск источника не делает прошлые периоды complete.

**Принятие проекта не закрывает runtime-приёмку источника отчётов.** Исходное требование «P1. Government report rebuild не реализует принятый durable generation protocol» [S01] и исторические требования восстановления отчётов [S02] сохраняются. Прежний V2 проверял только полноту проекта; runtime acceptance остаётся OPEN. Формального R review в этой работе нет.

## 1. Проверенные исходные факты

Обозначения S01–S12 приведены в §12. Для остальных путей SHA-256 сохранены в `storage/hybrid/f09-history-source-design/inputs.json`. Исходный HEAD: `675af8a44d37e3c5edc510b2f8b431b27657fa28`; начальное рабочее дерево чистое. Чтение исходников не доказывает работоспособность сервиса.

| Факт принятой ветки | Основание | Следствие для проекта |
|---|---|---|
| School daily смешивает `SchoolAnalyticsDaily` и отдельные live reads enrollment/classes/staff | `modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsReader.php:23` | Согласованный snapshot нельзя получить сохранением времени первого запроса |
| Daily feed выдаёт missing без проекции, partial при её наличии; contingent/report — partial | S06:25–61 | Сохранённые числа не являются coverage witness; это поведение сохраняется до появления настоящего источника |
| `revision` — hash facts, `generation` — timestamp; `as_of` проекции не является source cutoff | S06:69–83 | Нужны отдельно content hash, монотонная версия и commit cursor |
| Journal daily считает attendance по `date`, marks по `created_at`; отсутствие числовых оценок даёт null | S12:16–43 | Проект не переопределяет формулы, не подменяет null нулём и не вводит стороннюю аналитику |
| GIA counts читаются по school/year/date; wire возвращает только два числа | `modules/school/Journal/src/Infrastructure/Government/SchoolAttestationCountsReader.php:13`, S11:23–39 | Annual proof должен включать GIA, а не только contingent/report metadata |
| Platform directory — последний current acknowledgement; пустой список unavailable | S07:11–27; `contracts/platform/http/v1/lifecycle-school-directory.school-ids.response.schema.json:17` | Ни полный roster, ни историческое существование школы им не удостоверяются |
| School metadata reader возвращает timezone/activity/territory для известного ID | `modules/school/SchoolOrg/src/Presentation/Internal/SchoolReaderHandlers.php:16`; `modules/school/SchoolOrg/src/Domain/Models/School.php:33` | Owner существования школы — SchoolOrg; здесь ещё нет исторического перечисления |
| Government потребляет facts по HTTP; `consumes.events` пуст | S08:39–71 | Catch-up ещё не подключён; существующие contingent/journal events не образуют полный источник для отчёта |
| Пример enrollment event содержит student ID и может иметь null aggregate revision | `contracts/school/events/contingent.school_enrollment.opened/v1.schema.json:21,63` | Нельзя отправить Government все текущие школьные события вместо минимальных агрегатов |
| Daily имеет persisted intent, lease/fence, school/day checkpoint и publication head с lineage; HWM/catch-up отсутствует | S09:10–68; `modules/government/Government/src/Domain/Showcase/Jobs/RebuildMinistryStatsDailyJob.php:78,232` | Механизмы переиспользуются; source consistency добавляется отдельно |
| Annual имеет отдельный worker и membership из Government history, immutable first official row school/date; annual pointer отсутствует | S10:13–58; `modules/government/Government/src/Domain/Reporting/Services/ContingentSnapshotBuilder.php:45,128` | Нужен явный проект публикации целого annual результата с сохранением official custody |
| Government — authority истории и текущих прав; transfer и event совершаются в одной локальной транзакции | S03:G1; `modules/government/Government/src/Domain/Ministry/Actions/ChangeSchoolJurisdiction.php:31` | School ministry copy не является основанием доступа |

Receipt [S05] фиксирует **blocked**, WIP `cdc839fef42ddd2ae22914d74de657e7cf304a0f` не интегрирован. Его source barrier и результаты doubles не описывают принятую ветку. Существующий лог `storage/hybrid/f09-source-consistency/final-existing-criterion.log:102–123` действительно содержит FAIL switch-теста из-за отсутствующего cutoff/roster proof; его hash совпадает с receipt. Проверка этой ссылки — проверка документационного evidence, не новый запуск теста и не перенос прежнего GREEN. В этом child тест не воспроизводится: разрешён только дизайн.

## 2. Границы и сравнение вариантов

ADR-006 [S04] сохраняется: бизнес-код у владельцев `modules/<service>/<Module>`, composition в `apps/<service>`, wire schemas у producer в `contracts/<producer>`, технические chassis без Government business rules. Government не получает SELECT на school/platform schemas, не загружает School ORM и не получает новое SQL-исключение. K1/K2 не расширяются.

| Вариант | Что даёт | Чего не даёт / стоимость | Решение |
|---|---|---|---|
| A. Совместимый с текущими контрактами: сохранять school IDs, повторять v1 facts, сравнивать hash/time | Дешёвая диагностика drift; существующие checkpoints/negative checks остаются полезны | Между reads может измениться источник; нет исторического roster, GIA coverage, согласованного cutoff и гарантии отсутствия пропусков. Не доказывает полноту источника | Сохранить только как текущее ограниченное поведение; полную публикацию этим не обосновывать |
| B. Additive owner protocol поверх существующих School/Government модулей и outbox/inbox | Проверяемый committed prefix, ограниченные страницы, историческое покрытие после go-live; текущие read models и worker fences переиспользуются | Проект новых source carriers, wire operations, подписки и annual publication semantics принят; реализация отсутствует; serial cursor — возможное узкое место | **Принятый вариант проекта** |
| C. Общий CDC/WAL-сервис либо distributed snapshot/новый брокер | Может решать более широкие задачи | Новый владелец, deployment и протокол raw data; не создаёт отсутствующую историю и coverage сам по себе | Не нужен для этого пункта |

Минимальность B означает один School reporting source, локальный Government authority fence и имеющийся транспорт. Не вводятся общий data lake, универсальная event-sourcing платформа или новый пакет. Утверждение производительности отсутствует: объём школ/истории, частота writes и допустимые lock waits неизвестны. Если единый School cursor не проходит будущий load budget, потребуется отдельное решение о шардированном vector cursor; незаметно заменить им этот протокол нельзя.

```mermaid
flowchart LR
  SO[SchoolOrg: roster и calendar] --> HS[School: source history и coverage]
  CT[Contingent: enrollment и staff] --> HS
  JR[Journal: attendance, marks, GIA] --> HS
  HS --> SS[School worker: immutable source sessions]
  SS -->|wire: manifest, pages, catch-up| GW[Government report worker]
  HS -->|outbox: минимальный wake-up| GI[Government inbox и durable intent]
  GI --> GW
  GH[Government jurisdiction authority] --> GW
  GW --> GP[Government generation и publication pointer]
```

## 3. Владение, будущий захват и coverage

### 3.1. Источник истины и producer responsibilities

Все нижеописанные новые carriers и операции входят в **принятый проект**, но в runtime их сейчас нет. Пометки proposed/draft ниже описывают проектные имена и формы, а не установленный API; D1–D6 уже приняты. В SchoolOrg размещаются registry/history существования школы и локальный reporting capture port; Contingent и Journal владеют своими данными и capture registrations; Analytics владеет расчётом агрегатов, source sessions и HTTP facade. Внутри School — локальные Contracts; между School и Government — только данные wire. Размещение общего School cursor: SchoolOrg, доступ через его локальный reporting port; Analytics не становится владельцем enrollment или GIA.

| Dataset | Какие будущие данные захватывать в School | Для каких результатов | Кто доказывает покрытие |
|---|---|---|---|
| `school_registry` | ID, effective interval существования, activity/closure/tombstone, timezone; каждая смена и удаление | Полный roster, границы дня | SchoolOrg |
| `academic_structure` | AcademicYear starts/ends/name; SchoolClass ID/year/grade и их изменения | Class counts, students_by_grade, annual selection/form binding | SchoolOrg |
| `enrollment` | SchoolEnrollment и StudentEnrollment, устойчивые локальные связи student/class, entry/exit dates и bases; изменения/удаления | Daily students, annual admissions/withdrawals/graduates/grades | Contingent |
| `staff` | SchoolStaff employment dates, category/assigned_on, education и их изменения | Daily/annual staff и категории | Contingent |
| `journal_daily` | Attendance date/status и Mark created_at/numeric_value с изменениями/удалениями | Attendance rate, avg mark по текущим формулам S12 | Journal |
| `attestation_documents` | GiaAdmission status/decided_on/year, GiaResult discipline/attempt/held_on/passed, EducationDocument year/kind/issued_on/honors и изменения/удаления | GIA и certificates в annual | Journal для GIA; Contingent для EducationDocument |
| `coverage_closure` | Версия manifest обязательных datasets, открытие capture epoch, известные интервалы/дыры, закрытие school day/report period, отзыв witness с причиной | Доказательство отсутствия пропуска, а не только наличия строк | Каждый owning module; Analytics объединяет без повышения статуса |

Student/staff IDs, связи и исходные row versions остаются **в School**, минимально нужные для расчётов и дедупликации. Government получает только школьные агрегаты после suppression. Чужие moderation, billing, AI и Showcase метрики из `SchoolAnalyticsJob` не входят в этот источник. Для Government daily attendance/marks рассчитываются School напрямую по сохранённым Journal versions. Захват только `jrn_school_analytics_daily.updated_at` не годится: эта проекция не удостоверяет закрытие исходных данных.

Предлагаемый способ реального захвата: owner migrations ставят SQL capture triggers на каждую перечисленную таблицу и все INSERT/UPDATE/DELETE, включая bulk SQL/cascade. Они сохраняют минимальные before/after versions и invalidation marker **в транзакции исходной записи**. Создание/изменение школы проходит тот же путь. Runtime не может отключить capture, очистить историю или выполнить TRUNCATE. Внештатный migrator/import без capture разрывает epoch; repair не ставит complete задним числом. Не полагаемся только на ORM observers или набор существующих domain events: они не покрывают все SQL-пути.

Один сериализующий School cursor counter блокируется до изменения захватываемых строк и держится до commit. Инкремент транзакционный: rollback откатывает counter/versions/markers/outbox вместе; при нескольких изменениях одной транзакции cursor один, внутри него `ordinal`. Порядок locks: reporting counter → owning rows → local audit/outbox. Все capture writers обязаны соблюдать его; deadlock/timeout откатывает всю транзакцию, не пропускает marker. Это proposed correctness invariant для проверки реальными connections, а не использование timestamp, sequence allocation или transport event order как commit order.

`hwm` — последний **committed** counter этого epoch. Пока более ранний writer не commit/rollback, следующий writer не получает номер. Open/seal читают committed counter и pin сохраняемой истории короткой локальной транзакцией. Не держат транзакцию при HTTP, полном roster scan или вычислении отчёта. Несколько row versions одной сущности в cursor сворачиваются до итоговой версии; удаление оставляет tombstone. Temporal reconstruction использует `recorded_cursor <= hwm` и effective dates; задним числом введённое изменение имеет новый recorded cursor и прежнюю effective date. Ни одна страница не читает live состояние вместо закреплённых versions.

### 3.2. Capture boundary и смысл complete

Для fresh install перед первым разрешённым business write создаётся `capture_epoch` (UUID), `capture_started_at` (UTC), cursor `0`, manifest capture registrations с hash и witness «registry проверенно пуст при запуске». Это не дата установки приложения и не значение настройки rollout. Школа, созданная после старта, получает отдельный baseline witness и effective inception; импорт школы с более ранней жизнью получает `unknown_before`, а не выдуманную историю.

Baseline удостоверяет состояние **с момента приёма в систему**. Начальные enrollment/staff rows могут описывать текущие остатки; они не доказывают старые admissions, qualification или GIA. Предлагаемое правило: для любого backdated поля/импорта coverage начала периода не сдвигается назад без отдельного авторитетного источника, которого сейчас нет. Полнота registry относится к школам, заведённым в Edufy, и захваченной истории этих школ; национальный реестр всех реальных школ этим не объявляется.

Coverage witness содержит `dataset`, `school_id` (null только для глобального registry), `valid_from`, `valid_to`, `baseline_cursor`, `closed_through`, `checked_through_cursor`, `registration_hash`, `witness_id`, `witness_revision`, `status`, `reason_codes`. Dates — календарные даты зафиксированного timezone школы; cursor — record time. Неизвестные valid bounds представлены null и **не** означают бесконечное достоверное покрытие.

`complete` для формы означает одновременно:

1. Набор всех обязательных datasets этой form/algorithm version известен; их capture registrations действуют на всём запрошенном интервале и до выбранного hwm без gap.
2. Есть baseline и непрерывный захват; закрытие периода получено от owning модуля после проверки обязательных данных. Journal обязан подтвердить заполнение/закрытие дня своим workflow; scheduler по наступлению полуночи этого не подтверждает. Отсутствие closure — partial.
3. School roster полон в заявленном scope и интервале; пустота подтверждена manifest, не HTTP empty/error. Для new school часть до достоверного inception — not_applicable; более ранняя неизвестная жизнь — unknown.
4. Все обязательные компоненты агрегата рассчитаны на одном School hwm; нет unknown academic year, undated staff, отсутствующей связи класса или иной незакрытой дыры.

Статусы draft protocol: `complete`, `partial`, `missing`, `unknown`, `not_applicable`. Missing — ожидаемый результат отсутствует; unknown — источник не может доказать покрытие; not_applicable требует положительного основания неприменимости и не подставляет ноль. Revoked — отдельный статус witness/session, не вариант complete. Suppression — отдельная политика: скрытая клетка имеет null и suppression reason, но не становится missing. Полностью захваченный пустой **применимый** dataset может дать нулевые counts и complete; статистика без наблюдений сохраняет null по формуле.

Coverage формы — пересечение coverage обязательных datasets. Для annual необходим весь `[academic_year_start, snapshot_date]`, включая GIA, документы, staff и structure. Запуск посреди учебного года не сертифицирует этот год; первый complete annual возможен лишь после достаточного baseline и целиком захваченного нужного интервала. Для daily первый полный день — закрытый локальный день после baseline; первый неполный день остаётся partial. Часы и `computed_at` показывают freshness, но не повышают coverage.

Конкретный proposed closure port внутри School: `closeReportingPeriod(school_id, dataset, from, to, expected_cursor, request_key)`. Owning module проверяет school-scoped действующего уполномоченного сотрудника, отсутствие незакрытых validation/import errors и unknown обязательных effective dates/связей, сохранённый baseline и непрерывность capture registrations; сохраняет immutable witness с basis digest и local audit. Для Journal дополнительно требуется подтверждение ответственным заполнения применимых записей дня; для registry/structure проверяется полный scan своего authoritative набора. Утверждение сотрудника хранит actor/reason, но не восстанавливает время до baseline. Закрытие и его outbox marker атомарны с counter; неверный expected_cursor даёт retry/conflict. Последующая correction автоматически отзывает затронутые closure witnesses и делает период partial до повторного закрытия. Scheduler может предложить работу, но не подделать такое подтверждение. Это внутренняя proposed domain command, не добавленный в этом child публичный API.

Complete относится к полноте принятых системой записей по указанной форме и подтверждённому периоду; не доказывает полноту реальных событий вне Edufy или достоверность исходного ввода сотрудником. Предлагаемые правила closure и список обязательных полей должны войти в owner-approved capture manifest до реализации. Это конкретный проект проверки наличия данных, не утверждение о существующем школьном workflow закрытия периода. До его реализации все затронутые периоды честно partial/unknown. Любая новая обязательная колонка/формула требует новой algorithm/registration version, coverage которой не наследуется автоматически.

## 4. Полный исторический roster и Government scope

SchoolOrg хранит registry versions с inception, closure и tombstones независимо от текущего `is_active`. Для окна `[from,to]` при hwm School перечисляет **каждую** школу, у которой known existence interval пересекает окно, плюс школы с неизвестной границей, которые нельзя доказанно исключить. Архивирование сегодня не удаляет школу из прошлого окна. Исправление inception/closure — новый cursor, дающий catch-up invalidation. Удаление PII не должно превращать известное существование школы в отсутствие; при законном удалении самого proof coverage отзывается, а не объявляется пустым.

Roster row: `{school_id, valid_from, valid_to, timezone, state, coverage_status, witness_id, revision_cursor}`. State: `present | closed | tombstone`; граница `valid_to` исключительная. ID сортируются лексикографически; manifest включает count/hash и явный terminal page. Достоверный пустой roster имеет count `0` и hash пустого списка, отдельный complete registry witness. Текущий lifecycle acknowledgement Platform не участвует в этом доказательстве.

Government сохраняет свой dated jurisdiction scope на локальном authority cursor `J0`. Требуется предложенный локальный глобальный authority counter и history versions: transfer/correction/tombstone, audit и outbox изменяются атомарно с ним. Существующее `revision(school)` через count истории не заменяет глобальный cursor или исторический snapshot. Новые carriers остаются только у Government.

Scope generation — пересечение полного School roster с Government dated jurisdiction **по дню** (annual — по snapshot date), после проверки согласованности двух полных списков. Полный Government список проверяется также против School roster: school в jurisdiction без registry row — явный `roster_mismatch`, а не незаметное исключение. Школа без jurisdiction учитывается в exclusion manifest с причиной и не получает выдуманный ministry. School registry не содержит authority `ministry_id`.

Global report означает все применимые школы этого заданного Government reporting scope, а не все школы страны. Scoped rebuild одной школы задаёт `school_id` и заменяет её окно по всем dated ministries, не трогая остальных. Для ministry-scoped запроса выбирается union всех schools, бывших под его jurisdiction в окне; current rights на выдачу проверяются отдельно. В этом проекте не появляется новый публичный admission API или grant.

## 5. Предлагаемый точный wire protocol

**Все имена и формы §5 — draft, не существующие операции.** Producer schemas предлагаются в `contracts/school/http/v2/government-reporting-source.*`, producer — School; Government создаёт свой DTO/adapter. Шесть операций `school.government_reporting_source.open`, `.status`, `.page`, `.seal`, `.reconcile`, `.release` имеют явную версию 2 в operation catalog. Это новая additive family; старые `government_school_facts.*` v1 и Platform `school_ids` сохраняют прежний format и смысл. Frozen v1 с `additionalProperties:false` не дополняется полями snapshot/fence.

Используется существующий command envelope (`contracts/_shared/command.schema.json`): `operation_id`, `correlation_id`, `causation_id`, `actor_credential`, typed `scope`, `payload`. Caller service устанавливает transport authentication, не JSON field. Новый global metadata purpose — `government.reporting.capture`, platform scope owner `school`, id null, с явным producer allowlist **только Government reporting process**. School-scoped pages требуют scope school/id равный school страницы. Нынешний `SchoolWireScope::assertSchool` не ослабляется: global roster/control операции получают отдельный проверяемый handler; агрегаты разных школ не смешиваются на странице.

### 5.1. Типы и операции

`Cursor` — десятичная строка неотрицательного uint64; сравнение числовое, не лексикографическое. `Digest` — `sha256:` и 64 lowercase hex. Все ID session/generation/epoch/cut — UUID. Время — UTC RFC3339; dates — ISO date. Null явно разрешён только в полях, названных nullable; неизвестные поля/enum/version отклоняются. Никаких ORM/PHP job objects в payload.

| Операция | Payload (все поля обязательны, кроме помеченных `?`) | Ответ `data.result` и правила |
|---|---|---|
| `open` | `request_key`, `generation_id`, `selection:{kind,from,to,school_id,form_version,algorithm_version,min_cell}` | `session_id, status, source_epoch, initial_cursor, capture_started_at, selection_hash, registration_hash`. Kind daily/annual; school_id nullable; annual from/year start проверяется по historical calendar, to=snapshot date; min_cell nullable для statutory form. В одной короткой транзакции фиксируются H0 и pin истории; тяжёлой работы нет |
| `status` | `session_id` | `status, initial_cut, final_cut, receipt_status, checked_at, last_error, retry_after_ms`; cuts nullable до готовности. Cut описан ниже. Status preparing/ready/sealing/sealed/revoked/released; receipt_status valid/revoked/unknown. Ошибка не исчезает при повторе запроса |
| `page` | `session_id,cut_id,stream,school_id,cursor,limit` | `cut_id,stream,school_id,cursor,next_cursor,rows,page_hash`; cursor nullable только в начале, next_cursor=null только после terminal page. Limit 1..128, максимум 512 KiB. Global roster/control pages не содержат aggregates; facts stream строго одной школы. Больше лимита — следующая страница; одна слишком большая запись — explicit unavailable, без обрезания |
| `seal` | `session_id,request_key` | `status,final_cut_id` (nullable пока sealing). Однажды сохраняет H1≥H0 под source lock, pin и final_cut_id. Повтор возвращает тот же H1. Source worker строит final manifest и catch-up из `(H0,H1]`, а не движущейся «последней» версии |
| `reconcile` | `session_id,cut_id,consumer_roster_digest,consumer_aggregate_digest,consumer_coverage_digest,consumer_counts` | `verdict,receipt,reason_codes`; receipt nullable при mismatch/not_ready/revoked. При match возвращается producer-bound immutable receipt. Caller сохраняет его перед finalize |
| `release` | `session_id,request_key,receipt_digest` | `status:released`; nullable receipt_digest разрешён для явно отменённой неопубликованной session. Освобождает pin после durable Government publication/abort. Повтор идемпотентен; потеря release не теряет данные, только удерживает storage |

Idempotency `open`: ключ `(authenticated_consumer, request_key)`, hash полного payload; одинаковый payload возвращает ту же session, другой — conflict. Seal/release: `(session_id,operation,request_key)` с тем же правилом. Конкурентные duplicates разрешаются unique key в producer transaction; не создают два HWM. Идентичность и payload hash использованных ключей сохраняются не меньше жизни ссылающихся generation/receipt, даже после очистки страниц. Повтор после timeout сначала читает status/тот же ключ; не создаёт новый request.

Streams: `roster`, `coverage`, `aggregates`, `changes`. Первые три доступны у initial/final cut; changes — только final, с охватом `(H0,H1]`. Пагинация по неизменяемому ordinal внутри `(session,cut,stream,school_id)`; opaque cursor привязан к caller, selection hash и этим четырём значениям, имеет integrity check. Чужой cursor/session/school даёт forbidden/invalid, никогда пустой успех. Страницы с теми же параметрами побайтово воспроизводимы; их computed_at зафиксирован при materialization. Повтор page — read, без побочного продвижения чужого cursor.

Cut: `{cut_id,source_epoch,hwm,selection_hash,registration_hash,roster_digest,aggregate_digest,coverage_digest,counts:{schools,aggregate_keys,coverage_rows,change_rows},scan_through_cursor}`. До готовности всего cut статус не ready/sealed. Initial scan_through_cursor=H0; final=H1. Сканы и root вычисляются bounded worker, не open/seal транзакцией.

Aggregate key: `(school_id,form,form_version,period.from,period.to)`. Daily — отдельный day; annual — один bundle school/year-start/snapshot-date с contingent, academic_year, report и GIA. Aggregate row имеет следующий **предлагаемый** format:

```json
{
  "key": {"school_id":"01920000-0000-7000-8000-000000000001","form":"daily_dashboard","form_version":"daily/1","period":{"from":"2027-01-15","to":"2027-01-15"}},
  "operation":"upsert",
  "facts":{"attendance_rate":null,"avg_mark":null,"students_active_count":0,"students_active_by_class":{},"classes_count":0,"staff_active_count":0},
  "meta":{
    "source_id":"school.government_reporting_source","source_version":1,
    "source_epoch":"01920000-0000-7000-8000-000000000002","source_cursor":"42",
    "cut_id":"01920000-0000-7000-8000-000000000003","algorithm_version":"daily/1",
    "source_as_of":"2027-01-16T00:00:00Z","computed_at":"2027-01-16T00:00:01Z",
    "completeness":"complete","reason_codes":[],"coverage_witness_ids":["01920000-0000-7000-8000-000000000004"],
    "suppression":{"policy_version":"daily/1","min_cell":5,"cells":[]},
    "revision_cursor":"42","content_hash":"sha256:0000000000000000000000000000000000000000000000000000000000000000"
  }
}
```

Пример показывает структуру, нулевой hash — placeholder, а не receipt/evidence реальных чисел. Annual facts bundle сохраняет существующие числовые поля/формулы и form requisites, добавляет единый coverage proof для academic_year/contingent/report/GIA. Их точные типы берутся из соответствующих текущих v1 schemas и Government form schema при реализации, без добавления персональных данных. `operation:tombstone` требует тот же key, facts=null, meta с reason/proof удаления; исчезновение из ответа само по себе удалением не считается.

`revision_cursor` монотонен для key; `source_cursor` обозначает весь pinned prefix, на котором вычислен результат. Content hash относится к canonical `{key,facts,completeness,reason_codes,coverage_witness_ids,suppression,algorithm_version}`; source/computed timestamps не входят в него. Замена coverage/suppression может изменить hash даже при прежних числах. Полностью неизменившийся content не обязан получать новый revision_cursor. Duplicate старого cursor с тем же hash — no-op; меньший cursor игнорируется с trace; одинаковый cursor и другой hash — contract violation/quarantine. Смена source_epoch никогда не сравнивается численно с прежним epoch.

Canonicalization v1: UTF-8 JSON, object keys сортируются рекурсивно; maps остаются objects, ordered arrays не переставляются; decimal metrics — строки в существующем формате, integers без floats; timestamps нормализованы. Digest списка — SHA-256 конкатенации canonical row bytes с LF после каждой строки; порядок key лексикографический. Empty list — SHA-256 пустой строки. Page hash — по её rows; root digest — по полному логическому ordered stream, не по page boundaries. Для aggregate digest используются `{key,operation,content_hash,revision_cursor}`, чтобы Government воспроизвёл root без School raw rows. Receipt связывает все roots/counts/selection, H0/H1, epoch и registration hash; не является новым bearer credential.

Точная форма immutable receipt: `{protocol:"government_reporting_source/1",receipt_id,session_id,generation_id,consumer:"government",purpose:"government.reporting.capture",source_epoch,initial_cursor,final_cursor,cut_id,selection_hash,registration_hash,roster_digest,aggregate_digest,coverage_digest,counts,issued_at,receipt_digest}`. Counts совпадают с final cut. Receipt_digest вычисляется по canonical object без собственного поля. Current revocation хранится отдельно по witness revision/session/receipt_id, не переписывает receipt bytes; status возвращает актуальный receipt_status и checked_at. После release страницы могут быть удалены по утверждённой retention policy, но receipt, roots, dependency на witnesses и revocation lookup сохраняются не меньше жизни опубликованного report. Released сам по себе не означает revoked или valid; потерянный lookup даёт unknown и запрет export.

### 5.2. Events, catch-up и ошибки

Новая producer-owned event schema предлагается как `contracts/school/events/analytics.government_source.advanced/v1.schema.json`: существующий envelope, producer=school, aggregate_id=school_id, revision=commit cursor, typed school scope/purpose `government.reporting.capture`; payload **только** `{source_epoch,commit_cursor,school_id}`. Она пишется transactional outbox вместе с capture marker, не содержит raw student/staff facts. Consumer declaration и handler принадлежат Government. Это дополнительная подписка, не утверждение о нынешнем `consumes.events`.

Событие — wake-up/invalidation; отсутствие event delivery не доказывает тишину. В короткой delivery transaction Government проверяет fence, пишет unique inbox и durable report intent/dirty scope; HTTP/пересчёт выполняет отдельный report worker. Повторы/reorder не меняют принятый pointer. Unknown schema version — recoverable quarantine без потери payload; не ACK/drop. Poll source/status обеспечивает продвижение даже без wake-up.

Поскольку wake-up не несёт дат, dirty-school intent не ограничивается последними сутками: предлагаемый dispatcher выбирает все уже опубликованные daily окна этой школы плюс текущее закрытое окно, сохраняет их конечный список и пересчитывает bounded school/day work items. Так backdated correction не теряется за пределами nightly overlap. Пустой список не сертифицирует неизвестное прошлое. Для уже поданного annual dirty marker инвалидирует basis/выдачу и выявляет `official_basis_conflict`, но не запускает скрытую amendment. Потерянные wake-up покрываются периодическим source session/cursor scan для опубликованных scopes; polling cursor/dirty intent сохраняются атомарно и никогда не продвигаются лишь по максимальному доставленному событию.

Changes stream даёт полный упорядоченный scan capture markers `(H0,H1]`, включая markers, не затрагивающие selection: `{commit_cursor,ordinal,school_id,affects_selection,kind,keys_cursor}`. Кinds `facts_changed | roster_changed | coverage_changed`; keys_cursor nullable для неприменимого marker. Применимые изменения перечисляют полные replacements/tombstones по aggregate keys через bounded aggregates pages final cut. Консервативное правило invalidation: любой захваченный change школы пересчитывает все её keys в выбранном окне; исправление roster обновляет также membership. Это больше вычислений, зато не требует недоказанной точности dependency mapper. Нет markers для транзакций без reporting changes; `scan_through_cursor=H1` удостоверяет полный scan до конца, а не максимальный встреченный event.

Ошибки используют существующий wire error envelope/codes; machine reason codes proposal: `capture_not_started`, `coverage_gap`, `period_not_closed`, `history_unknown`, `source_epoch_changed`, `session_revoked`, `history_pin_lost`, `cursor_scope_mismatch`, `payload_conflict`, `roster_mismatch`, `digest_mismatch`, `row_too_large`, `unsupported_version`. Неготовая операция возвращает pending status/retry hint; отказ транспорта — unavailable с сохранением локального checkpoint. Forbidden не маскируется missing; invalid/version/conflict не повторяются бесконечно без исправления. History pin потерян — новый intent/новая session, прежнее поколение не публикуется.

## 6. Durable source sessions и Government generation

### 6.1. Предлагаемые сохраняемые данные

Это модель ответственности, **не выполненные SQL/schema изменения**. Все foreign IDs между сервисами — значения, не cross-owner FK.

| Owner | Proposed carrier | Идентичность и существенные данные |
|---|---|---|
| SchoolOrg | ReportingCaptureEpoch / Counter / RegistryVersion | epoch, manifest/hash, committed cursor, boundary; registry effective/recorded intervals и tombstones |
| Contingent / Journal / SchoolOrg | ReportingSourceVersion / CoverageWitness | school, dataset, local entity key, cursor/ordinal, минимальные before/after, valid dates; witness revision/revocation |
| Analytics | ReportingSourceSession / Cut / Page / CaptureMarker index | consumer/key/hash, generation, selection, H0/H1, pins; state/token/lease/error/checkpoint; immutable pages, roots, terminal markers |
| Government | ReportingAuthorityEpoch / Version | локальные cursor, dated jurisdiction versions/changes и scope witness |
| Government | GenerationSourceSession / WorkItem / Reconciliation | generation, School session/cuts, J0/J1, policy/form versions; bounded membership pages, page/key/checkpoint, dirty keys, receipt, errors |
| Government | AnnualPublication / GenerationAnnualMember | publication key=form/year/date/scope, head generation; immutable references school/date → official row ID, manifest roots/exclusions |

Большой roster не хранится заново одной растущей JSON-колонкой. Новые membership/work-item carriers разбивают его по страницам/ключам; существующие snapshot поля сохраняются как custody прежнего протокола. Новому generation нельзя интерпретировать legacy checkpoint без source session как готовый proof.

School source worker использует тот же принцип, что Government: persisted pending session; отдельный process; bounded materialization (до одной школы/дня либо ограниченной страницы за шаг), claim token/lease, atomic output+checkpoint, повтор после kill. Каждая запись/ошибка/finalize требует живого token и правильного state; после takeover stale worker не меняет successor. Pins сохраняются дольше процесса/lease, не освобождаются при kill. Тяжёлая source materialization не выполняется под outbox/delivery lock.

### 6.2. Переходы и cutoff fence

Government generation proposal: `pending → source_opening → base_building → sealing → catching_up → reconciling → ready_to_publish → complete`; retry хранит фазу/cursor, а не начинает всё заново. Lost source/coverage — `blocked_source` с custody; отмена — explicit cancelled без публикации. Claim/lease не равны этим business states. Существующие accepted generation/publication rows не переписываются для присвоения нового статуса.

1. **Admit.** Сохранить request key, kind/window/scope, form/algorithm/suppression settings и их hash, base publication head. HTTP admission/event handler не строят report. Настройки закрепляются для воспроизводимости; актуальное ужесточение policy отдельно может запретить выдачу.
2. **Capture H0/J0.** Открыть School session с идемпотентным ключом generation; сохранить ответ под Government fence. Локально закрепить Government authority snapshot J0 и полную membership/exclusion базу. School и Government cursors образуют **вектор `(SchoolEpoch,H0; GovernmentEpoch,J0)`**, не общую глобальную транзакцию или wall-clock snapshot. Dated attribution считается по J, School facts по H. Это точная предлагаемая граница согласованности.
3. **Base.** School worker материализует initial cut; Government ограниченно читает и проверяет manifests/pages/hashes, пишет собственные rows и checkpoints одной транзакцией. Network IO до lock. Страницы разных cuts/epochs никогда не смешиваются. School/day work item уникален внутри generation.
4. **Seal/catch-up.** После base запросить неизменяемый H1; локально закрепить J1 и полный набор authority changes `(J0,J1]`. Дочитать School markers `(H0,H1]`, включая новые/исчезнувшие школы и late corrections старых дат. Обновить work items по final roster и пересчитать изменённые keys на **H1/J1**. Изменения J порождают пересчёт всех затронутых school/day независимо от наличия School events. Базовые unchanged keys принимаются только после сравнения с final source manifest. Для H1=H0 допустим удостоверенный пустой catch-up.
5. **Reconcile.** Сравнить полные counts/digests roster/coverage/School aggregate stream с final cut, проверить все applicable school/day и исключения по J1, отсутствие orphan/extra rows, gaps и pending keys. School reconcile receipt относится к source aggregates **до** Government attribution; Government отдельно вычисляет derived output digest. Новые школы вне окна исключаются с доказанным reason; в окне до H1 включаются, даже если их ID меньше сохранённого cursor. Cursor одного начального отсортированного списка для этого недостаточен.
6. **Finalize.** Одна короткая Government transaction проверяет живой generation lease/fence и phase, base pointer CAS, immutable receipt/digests, все checkpoints, полный coverage и актуальность локального authority cursor **J1**. Изменился J — finalize не происходит, generation возвращается на новый bounded authority cut/reconcile (School H1 может оставаться pinned). Complete и publication pointer меняются атомарно; metadata/rows после публикации неизменяемы. Контроль lease повторяется в конце writes/ожидания locks, как в принятом worker.
7. **After.** Послать idempotent release после durable commit. School changes `>H1` создают следующий intent/dirty window; не меняют уже опубликованные rows. Generation честно показывает `source_as_of=H1`, не обещает содержать будущие corrections. Очередь событий обрабатывается отдельно и не задерживается на report IO.

School seal — **read fence**, не остановка School writes. Операция фиксирует committed prefix и retention pin; более поздний change не попадает в него и идёт в следующий rebuild. Reconcile receipt не обещает вечную актуальность источника. Revocation coverage, записанная в School после H1, требует invalidation и запрета дальнейшей выдачи по правилам §8; она не делает distributed atomic commit из двух независимых сервисов. Требование синхронной глобальной атомарности отсутствует в G1 и здесь не заявляется.

## 7. Daily и annual публикация

Daily переиспользует принятый `GovProjectionPublication` head и immutable `base_generation_id` lineage [S09]. `replace_window` заменяет полное окно всех школ scope; `replace_school_window` — окно одной школы по всем ministries; вне окна сохраняет lineage с собственной provenance. Отсутствующие в final membership строки внутри replacement окна не наследуются: явные tombstones/exclusion manifest запрещают «воскресить» old rows. Первая publication удостоверяет только её окно. Reader один раз pin head, не выбирает произвольный complete generation. История с неизвестным coverage остаётся unknown даже при наличии lineage.

Annual сохраняет первое official school/date значение и submission time; draft/partial результат не создаёт official row. Предлагается **additive annual publication manifest/head**, которого сейчас нет: отдельный generation фиксирует полный applicable scope и ссылки на official rows, а pointer меняется только после полного manifest/reconcile. До этого случайно появившиеся отдельные official rows не считаются опубликованным полным annual report. Это изменение видимости существующего annual pipeline, требующее owner approval.

Для сохранения first-row immutability подготовленные annual значения и source provenance сначала записываются в private generation staging. Reconcile source/scope завершается до вставки official rows. Затем bounded fenced шаги идемпотентно создают official rows school/date и `GenerationAnnualMember`; ранее вставленная identical complete row может быть использована, если совпадают school/date/form, content и доказанное coverage. Повтор после kill не меняет её. Старый immutable row с другим content/form/неполным proof — `official_basis_conflict`, generation blocked; автоматический overwrite или молчаливая замена новым source receipt запрещены. Правило не требует менять первичную идентичность official school/date. Для исправления уже поданного annual отчёта нужна отдельная утверждённая amendment semantics; этот проект её не вводит.

Если J изменился после части official inserts, эти rows сохраняются как custody, но pointer не переключается до нового reconcile; несовместимое ministry/content ведёт к тому же explicit conflict. Fresh install уменьшает legacy migration стоимость, но не устраняет будущие corrections. Annual и daily сохраняют разные intent namespaces, worker claims и publication keys. Официальный календарь annual подачи не придумывается: текущий явный snapshot date admission сохраняется [S10:10].

## 8. Отказы, revocation и tenant authority

| Ситуация | Предлагаемое наблюдаемое поведение |
|---|---|
| Два workers / lease expiry / stale worker после takeover | Только live token может писать page, roster, rows, checkpoint, error, receipt и finalize; stale write откатывается. Unique work item исключает повтор эффекта |
| SIGKILL до/после chunk commit или после последнего checkpoint | До commit — повтор chunk, после — следующий cursor; после последнего — только finalize/reconcile. Source session и pins живут; процесс не пересоздаёт roster |
| Timeout open/seal/reconcile/release | Повтор того же ключа/status даёт прежний исход. Нельзя считать timeout пустым snapshot или открыть другой moving cutoff |
| Source unavailable / pending / incomplete / unknown | Сохранить фазу/error/retry; head прежний; export требуемой формы закрыт с причиной. Positive doubles не обходят source proof |
| Duplicate/reordered event / delivery replay | Inbox+intent атомарно; monotonic cursor policy; report worker отдельно. Не переписывает published generation |
| Рoster/archive/delete/correction до H1 | Catch-up включает новую membership/tombstone и удаляет inherited rows нужного окна. Не теряет школы после checkpoint |
| Изменение после H1 | Новый durable dirty intent; текущий report показывает старый source_as_of. Freshness lag виден отдельно от completeness |
| Coverage witness отозван / capture gap / erasure proof утрачен | School сохраняет revoked state и reason, отказывает session/reconcile; Government сохраняет invalidation и блокирует новую выдачу зависимого report до нового proof. Сами исторические rows не переписываются в complete |
| Смена ведомства / отозванный grant | Government current authority проверяется для каждой защищённой read/download и повторно перед выдачей долгого export. Snapshot J1/School ministry copy не сохраняют старые права |
| Unsupported version / digest mismatch / epoch change | Сохраняемый error/quarantine, отсутствие публикации. Новый epoch требует новой session/generation и явного coverage boundary; cursor не сбрасывается внутри старой |
| Storage pressure / истёкший retention / lost pin | Не удалять pinned history/pages автоматически; admission backpressure. При доказанной потере pin — blocked_source, новый источник нужен для resumption, старый receipt не переиспользовать |
| Restore / rollback релиза | Общая согласованная recovery процедура; проверить epoch/counter/outbox/inbox/pins/heads до resume. Старый decoder удерживается для pending; rollback кода не удаляет custody |

Service identity, generation/session ownership и purpose проверяет School; владелец ministry/user прав — Government. Global reporting process получает только необходимую служебную capability чтения минимальных агрегатов; это **proposed capability**, а не разрешение любого platform caller. У ministry user нет доступа к global source sessions или raw roster. Page cursor и receipt не дают права сами по себе. Payload school обязан совпадать с typed scope; tenant context очищается после каждого шага/исключения, включая reused connection. LOG не содержит credentials, student IDs, исходные row versions или report bytes.

Current jurisdiction/grant revoke должен действовать на следующей защищённой операции независимо от асинхронного source feed. Для **School coverage/policy revocation после publication** предлагается отдельная online проверка status всех source receipt sessions при создании/выдаче export, с bounded pagination и fail-closed при unavailable; current stricter suppression применяется до выдачи, при невозможности безопасного повторного suppression — deny/rebuild. Local projection read сохраняет boot/read без School HTTP, но показывает pinned as-of и локально известную invalidation; не является обещанием мгновенно знать School revocation. Экспорт уже имеет сетевые authority зависимости и не получает такой offline гарантии. Revocation, committed до online проверки, запрещает выдачу; revoke после неё может оставить уже переданные bytes, distributed atomic release не заявляется. Это предложенное расширение export preflight, не реализованное изменение Files/Government authorization.

Никакого нового юридического срока retention документ не назначает. Source history с локальными персональными ключами требует owner-approved retention/erasure policy. До такого решения автоматическое уничтожение pinned proof выключено; неприемлемость хранения должна вести к revoked/incomplete и запрету формы, а не к fabricating history. Это эксплуатационный вопрос перед go-live, не blocker подготовки проекта.

## 9. Fresh install, rollout и откат

Границы реализации принятого проекта источника отчётов (документ не запускает работы):

1. Реализовать принятые решения §10 и конкретизировать полный capture manifest без потери его критериев. Зафиксировать producer schemas/version/catalog и consumer subscriptions отдельной реализацией; проверить actual N/N+1 decoder policy. V1 semantics не менять; существующие checked fixtures сохранить, новые проверки добавить адресно.
2. На одноразовой fresh-install БД owning migrations создают School epoch/counter/capture registrations, history/witness/session carriers, Government authority/source/work-item/annual publication carriers. Grants/ownership registry/catalog меняет owning implementation; runtime без DDL и foreign SELECT. Ни очистки текущих dev данных, ни переноса WIP автоматически нет.
3. До любых business writes включить полный capture, удостоверить пустой registry. При наличии dev fixtures импортировать адресно: текущее состояние имеет boundary импорта, прежняя история unknown. Crash между migration и activation оставляет reporting capability unavailable; продукт не допускает незахваченные reporting writes как будто capture включён.
4. Запустить School materializer и Government daily/annual workers отдельно. Verify pending intent discovery после остановки dispatcher. Запросы до boundary остаются blocked/incomplete; не устанавливать `complete` всем rows миграцией и не подменять source rollout датой настройки Government.
5. После source/worker/authority acceptance включить публикацию нового protocol generation; local readers используют один pointer и собственные данные. Сначала shadow computation без выдачи, затем проверенный manifest switch. Parent acceptance выполняется реальными owners/connections/processes, не только doubles.
6. Retain old complete heads/decoders, official rows, pending intents, keys и pins. При отказе остановить новый admission, вернуть читателей к предыдущему complete head с актуальными checks доступа; unfinished work сохранить. После появления production данных только additive evolution, без destructive down/перегенерации epoch ради «зелёного» отчёта.

Принятые worker/fence/pointer механизмы не переписываются без нужды. Parked WIP из S05 сначала сравнивается с итоговым утверждённым протоколом; не cherry-pick целиком и не переносить его unavailable barrier как завершённый источник отчётов.

## 10. Принятые решения проекта

Владелец принял вариант B и решения D1–D6. Это разрешение на ограниченную реализацию изменений поверхности; сам документ не устанавливает схемы, операции или producer и не подтверждает их приёмку.

| ID | Принятое решение | Что остаётся неизменным |
|---|---|---|
| D1 | School-owned continuous capture с go-live, единый committed cursor и historical registry; scoped closure witnesses | Government не читает raw School данные; прошлое до boundary не восстанавливается |
| D2 | Новая v2 operation family §5, новый минимальный event, producer/consumer registrations и purpose capability | Старые School/Platform v1 formats/semantics и service isolation |
| D3 | Формальное complete только при доказанных dataset coverage/closure; GIA включён в annual proof; suppression version закреплена | Текущие формулы/реквизиты форм, PII не передаются; null не превращается в zero |
| D4 | Source-cut vector H/J, seal/catch-up/reconcile receipts, bounded work items и local authority fence | Current access определяется Government authority, не historical snapshot |
| D5 | Additive annual manifest/head и staging-before-official; запрет auto-amendment first official row | Existing first school/date values/submission time/custody неизменяемы |
| D6 | Export preflight current receipt status и stricter suppression; owner retention/pin policy | Local projection boot/read без School HTTP; Files delivery и текущая Government authorization сохраняются |

D1–D6 приняты 2026-10-17 для реализации и последующего доказательства. Отдельные неизвестные: нагрузочный budget serial counter, объём history/pins/lineage, допустимые stale/freshness границы, точный школьный closure workflow, retention/erasure правила и amendment уже поданных annual форм. Предложенные defaults: bounded pages/steps как в §5–6, keep pins до explicit release, отсутствие closure → partial, конфликт official row → blocked. Load/retention неизвестность не маскируется придуманными SLA или календарём подачи. Изменение принятых defaults требует отдельного решения; отсутствующие runtime-доказательства нельзя заменить приёмкой документа.

## 11. Исполнимые сценарии будущей приёмки и граница V2 child

Ни один сценарий A01–A12 **не запускался** в этом design-only child. Это спецификация будущих fixture/process/wire проверок, с конкретными стимулами и наблюдаемыми outcomes. Proposed source operations/SQL carriers ещё не существуют; запускать их сейчас или объявлять test PASS нельзя. Тестовые harness helpers не создавались.

В будущей реализации runtime запускается штатным host runner: `php tools/bin/test school '<точный класс source acceptance>'`, затем последовательно `php tools/bin/test government '<точный класс integration acceptance>'`. Новые имена классов назначит owning реализация. Для existing worker regression уже существуют `DailyGenerationTest`, `DailyDurableWorkerTest`, `DirectorySnapshotOwnerTest`, `AnnualDurableWorkerTest`, а в School — `GovernmentHistoricalFactsTest`, `GovernmentSchoolFactsWireTest`, `AttestationCountsWireTest`; это discovery leads, не выполненные команды. После изменения fixture/helper обязательны affected full owner suites по CHECKS, не broad gate этого child.

| Сценарий | Fixture / точные действия будущей проверки | Наблюдаемый acceptance |
|---|---|---|
| A01: boundary и честное unknown | Activate epoch cursor=0 при пустой БД; создать школу и baseline 2027-01-15, закрыть полный день 16-го; открыть daily для 14-го, 15-го, 16-го, annual с year_start=2026-09-01 | До baseline unknown, неполный первый день partial, закрытый 16-й complete только с полными witnesses; annual incomplete/export denied; ни одного выдуманного historical count |
| A02: capture атомарность | Две реальные school connections: T1 меняет enrollment, удерживает capture lock; T2 меняет staff; open до commit T1; rollback T1; commit T2. Повторить с commit T1, bulk SQL, cascade delete, GIA и category correction | Cut видит committed prefix целиком; rollback не оставляет marker/facts/event; T2 не обгоняет незавершённый T1; каждый SQL path captured, запрет runtime disable/TRUNCATE |
| A03: полный roster | School A создана до окна и archived после него, B в окне, C после окна; authority содержит также неизвестную D. Open/page до terminal; отдельно проверенный empty registry | A/B включены, C доказанно исключена; D даёт roster_mismatch и запрет switch. Empty complete только с witness/count/root; Platform empty acknowledgement не заменяет proof |
| A04: new school до/после cutoff | Open H0 с A, commit B с меньшим ID после base checkpoint, seal H1; commit C после H1. Повторить изменение dated jurisdiction до J1 и перед finalize | B догоняется и входит в window при применимости; C создаёт следующий intent, текущий manifest не меняет. Jurisdiction changes ловятся собственным cursor; старый J1 не проходит finalize |
| A05: late facts, tombstone, coverage revoke | После base изменить mark/enrollment effective date внутри старого окна, удалить класс/школу и отозвать witness; seal, обработать changes, reconcile | Полные replacements/тombstones, no inherited resurrected row, новый hash при изменении coverage; unknown/revoked не complete и не export; old publication immutable |
| A06: два реальных Government workers и SIGKILL | Допустить generation штатной daily/annual dispatch; запустить два `government:*:work --once` процесса; SIGKILL одного до commit, после commit, после последнего checkpoint; дождаться реального lease expiry и takeover; освободить stale worker barrier | Один эффект и checkpoint на key, продолжение с сохранённого cut/roster; stale worker не пишет ни rows, ни error/finalize. Pointer прежний до полного ready; не ручная подмена expiry вместо process proof |
| A07: source kill/resume и timeout | Убить School materializer между page write/checkpoint и на последнем chunk; повторить open/seal с теми же keys, потерять HTTP response и release | Только bounded persisted progress; один H0/H1, прежние hashes/pages, pins сохранены. Повтор payload с другим окном conflict. Потерянный release удерживает pin, не меняет pointer |
| A08: duplicates/reorder/gap/version | Доставить advanced события дважды и в обратном порядке, временно не доставить одно; pull весь changes до scan_through=H1. Подать неверный hash, unknown event version, чужой page cursor | Unique inbox/intent; отсутствие event не пропускает capture scan. Digest mismatch/gap/quarantine запрещают switch; forbidden cursor не возвращает пустой успех |
| A09: atomic pointer/replace semantics | Удержать два finalize на разных generations с одним base; читать параллельно pinned head; завершить window и school-window replacements, включая исчезнувший ministry pair | Только один CAS, readers видят целиком старый либо целиком новый result; outside window lineage сохранена, внутри удалённые rows не наследуются; building/old unrelated complete rows не видны |
| A10: annual official custody | Полный annual staged/reconciled; kill после первой official insert; resume; конкурентно создать identical row, затем отдельно conflicting/partial existing row | Identical first official row не меняется, manifest завершается после всех школ. Conflict блокирует generation с reason, не overwrite/promote. Annual head не показывает частичный набор; daily intent namespace независим |
| A11: authority и role negatives | Перевести школу в другое ведомство, отозвать user grant между export build и download; подать forged platform caller, mismatch school, reused connection и прямой foreign SELECT | Старое ведомство не получает новую выдачу; purpose/caller/session/school checks deny; tenant context очищен. School suppression до передачи; raw IDs/credentials отсутствуют в wire/logs. Owner roles не имеют foreign SQL |
| A12: revoke/restore/локальное чтение | После complete отозвать School receipt, проверить export online preflight и недоступный School; перезапустить Government HTTP без School HTTP для local projection read; восстановить согласованный backup с pending session | Export deny/unavailable после известного revoke; local read стартует и показывает as-of без выдачи нового export. Restore не смешивает epochs/pins/heads; потерянный proof блокирует resume, предыдущая custody сохранена |

Историческая формулировка C2.2 сохранена дословно отдельно от design coverage; это исходные критерии восстановления отчётов:

| Исходный критерий [S02:127–141] | Применимая часть child и где доказана документационно | Только родитель, **OPEN** |
|---|---|---|
| #1 «Builders читают school aggregates, не персональные school ORM. Сохрани Gov read models/exporters, generation/freshness/completeness в результате.» | Разделение владения §2–3; точная provenance §5; reuse §7; проверены реальные readers §1 | Реальные source capture/builders/read models и end-to-end completeness, A01/A02/A11 |
| #2 «Rebuild: new generation ID, high-water mark, checkpoints/catch-up, reconcile; atomic generation pointer switch только после полного результата.» | Точные H0/H1/J0/J1, immutable manifests/receipts, takeover/checkpoints и pointer CAS §4–7 | Реализация и real-owner races/kill/switch, A03–A10 |
| #3 «Unknown historical period отмечай incomplete; нужная форма export закрыта, не реконструируй недостающие данные предположениями.» | Capture boundary/coverage/unknown §3; export failure/revoke §8; fresh install §9 | Исполнение unknown/export denied и реальное полное покрытие после boundary, A01/A05/A12 |
| #4 «Job name недостаточен: persisted intent/job, отдельный worker, bounded chunk/checkpoint/idempotency, повтор после kill. Нет отчёта внутри delivery lock.» | Persisted ownership/state/lease и source+Government steps §5–6; события/intent §5.2; crash table §8 | Запуск двух real workers и recovery, no delivery-lock IO, A06–A08 |
| #5 «Export bytes через Files с актуальной Government authorization при download.» | Существующая граница учтена §8, без изменения Files/auth code | Files/export implementation acceptance полностью вне child; не новое доказательство полноты источника |
| Проверки: duplicate/reordered aggregate, backfill/resume/switch race, incomplete export denied, worker kill/restart, withdrawn jurisdiction, owner DB role; готовность pipeline/boot, rollback | Конкретные стимулы/наблюдения A01–A12, ограничения rollback §9 | Все runtime/DB/process/boot проверки **не выполнялись**; прежние verified результаты не сброшены и не объявлены новым GREEN |

Исторический documentation-only V2 child считался доказанным только при наличии проверенного оригинала F09/C2.2/G1/ADR-006 и S05, проверенных actual readers, конкретного draft protocol и capture boundary, сравнения вариантов, coverage/roster/fences/annual/recovery/authority/rollout, явных approvals/unknowns, сценариев A01–A12 и точных source/doc checks с hash/exit/log. Эти проверки — в `storage/hybrid/f09-history-source-design/verification.json` и `v2-coverage.json`; они не выполняют A01–A12. Невыполненный in-scope design criterion был бы V2 FAIL, а не переносом в parent. Здесь parent OPEN относится только к реализации/приёмке продукта вне явного child.

## 12. Историческое evidence и воспроизводимость чтений

| Ref | Источник (путь от корня) | SHA-256 |
|---|---|---|
| S01 | `plans/2026.10.08-№2-EDUFY-HYBRID/orch/runtime/F09--history-source-design-source.md` | `ea4c518728807b201854830aa83194d3c7f6e3422162eba7f14f9273bece8955` |
| S02 | `plans/2026.10.08-№2-EDUFY-HYBRID/grok/03-C.md`, строки 122–141 | `819791fa1da4fd78325e2fcc745fc71653a8de6b956665dc93d8c399bf6c904d` |
| S03 | `plans/2026.10.08-№2-EDUFY-HYBRID/contracts.md`, G1, строки 106–114 | `981e5518a3f781908c30878e4dfbedc20ab4098a80ec932896a535c7d90c5d23` |
| S04 | `docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md` | `9d203a7b4bb33b3fcbd7e88a5ce502c0d9ca3e70da255c76280b1a6afc424142` |
| S05 | `plans/2026.10.08-№2-EDUFY-HYBRID/orch/results/F09--source-consistency.json` | `c93be4ea1237491d8d59b1cabe39b8ab77309b484838048f131f53123c31bc17` |
| S06 | `modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsFeedReader.php` | `83140bced781609376cdf4558b50d55028ebef0a94cf7ca555e7b35d1e078c8a` |
| S07 | `modules/platform/Platform/src/Infrastructure/Lifecycle/LocalLifecycleSchoolDirectory.php` | `43d03fac7a2ab590b0d7a286427952ca33319e1046a84c092ea55c53db6c579a` |
| S08 | `apps/government/service.json` | `07f76056392af0186ce965bc96009faa21fa9c667611607587b74b8a8f3beaec` |
| S09 | `modules/government/Government/docs/daily-stats-worker.md` | `3ccdf00d73d685caadce80a337e71f3bcdbae0803d65fef7cf7c35b6f606dc71` |
| S10 | `modules/government/Government/docs/annual-contingent-worker.md` | `e265714060df9125c69994d7cfbab6a7b9d45db133a8bf21873b0fbf21d42e45` |
| S11 | `modules/school/Journal/src/Presentation/Internal/AttestationCountsWireHandlers.php` | `f9f005b81f35fc5afe89335a235df5383b1ef3c1ebf10b0cda7bcc37caade57a` |
| S12 | `modules/school/Journal/src/Infrastructure/SchoolJournalAnalyticsEloquentReader.php` | `dd07079d7a7a855f1ecd694383722300176e5458875c7e62f4d46e40af3f6427` |

Полные hashes прочитанных файлов, включая mandatory README/CHECKS/AGENTS и использованные skills, — `inputs.json`; файлы плана только читались по явным ссылкам задания. Source checks проверяют неизменность прочитанного и hash указанного prior RED log; это не аудит всей истории. `documentation-check.log` проверяет ссылки/структуру/examples и область diff, `v2-coverage.json` сопоставляет применимые design критерии и parent OPEN. `diff-check.log` — точный `git diff --check`; команды и exits — `verification.json`. Все новые evidence находятся только в ignored `storage/hybrid/f09-history-source-design/`.

В исходной design-only работе DB, service tests, gates, plan lifecycle, review, commit/push/deploy не запускались. Нижеуказанные hashes и временные пути — замороженный audit, не текущие обязательные входы. Решение D1–D6 затем принято; реализация School source и A01–A12 остаются OPEN. Постоянные текущие опоры: [Government](../../modules/government/Government/CONTEXT.md), [стандарт](Service_Monorepo_Standard.md), [будущие обязанности](Product_Followup_Brief.md).
