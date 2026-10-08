# Проверка исходного аудита и основания нового плана

Дата: 2026-10-08. Проверен [исходный аудит](../../audits/2026-10-08-audit-1.md),
1621 строка / 27 разделов. Указанный в запросе путь `audits/audits/...` в текущем
дереве соответствует файлу `audits/2026-10-08-audit-1.md`.

## 1. Источники и достоверность

Исходный аудит использовал commit `a69607c45d16618da218849ffe493099756b7101`.
Текущее исследование: HEAD `857e98cd87aeae9934c95fb06c704a38102b34db` **плюс
незакоммиченные изменения**. Поэтому git SHA сам по себе не воспроизводит
рассмотренную реализацию. [Inventory](research/inventory.json) содержит хеши
1796 входных файлов и общий digest.

Методика:

- Прочитаны все 27 разделов исходного аудита; сопоставлены с текущими файлами.
- Прочитаны паспорта 21 модуля, canonical module registry, действующий ADR,
  статус/handoff и применимые контракты Foundation.
- Статически просканированы 1557 PHP-файлов `Modules/*/src` и 207 модульных миграций.
  Это текстовый inventory импортов/имён/регистраций, не исчерпывающий call graph.
- Вручную изучены Government reporting/jurisdiction/vetting/auth/provider paths,
  shared Identity/Files/Platform bindings, outbox/inbox/registry/tenancy,
  deployment/build и адресные тесты.
- Через Perplexity сделаны пять дополнительных адресных исследований; выбранные
  утверждения проверены в первичной документации. [Источники](research/sources.md).

Тесты и boot приложения Edufy, его новые DB-роли/миграции, нагрузка и deployment
**не запускались**. Наличие теста ниже означает найденную спецификацию,
не фактический GREEN на текущем дереве. Выводы о приложении ниже — статическое
чтение кода. Отдельно проведены 10 лабораторных проверок Laravel и 21 проверка
синтетических SQL-протоколов, включая конкуренцию и завершение backend:
[результаты, ограничения и открытые поправки](architecture-verification.md).

В рабочем дереве на снимке уже было более шестисот changed/untracked entries.
Они не сбрасывались. Изменения этой работы — новый каталог плана и его ссылка
в ACTIVE; application code не изменялся.

## 2. Что изменилось относительно Perplexity

### F01. Immutable application image уже существует

[compose.prod.yaml](../../compose.prod.yaml) требует `EDUFY_IMAGE`, не монтирует
source/vendor/frontend и отключает autorun migrations. В
[Dockerfile](../../docker/php/Dockerfile) есть application target с source revision
и dependency provenance; [build script](../../docker/build-application.py) экспортирует
committed inputs. «Сделать immutable deployment с нуля» — устаревшая работа.

Остаток: один app/queue/scheduler image/env, один `app_storage` на весь storage,
нет profile-specific release manifest/roles. **D3 расширяет существующее.**
Фактически развёрнутый production нами не исследовался.

### F02. Providers действительно регистрируются все

[bootstrap/providers.php](../../bootstrap/providers.php) возвращает явный список
21 module provider + App provider без выбора runtime. В
[bootstrap/app.php](../../bootstrap/app.php) общий root routing/commands.
Это более сильное локальное доказательство, чем найденные в аудите imports.

При этом нагрузка этих providers не измерена: делить ради самостоятельной эксплуатации
логических контуров обоснованно, обещать заранее экономию RAM/latency — нет.

### F03. У Government нет готового HTTP-приложения

В `Modules/Government` нет `routes.php` и HTTP controllers. Provider проверяет
наличие routes условно. Project-level `routes/api.php` пуст;
[web.php](../../routes/web.php) содержит welcome. Модульные route-файлы найдены
у Billing и Showcase. GovPanelProvider — каталог AzGuard, не готовая UI-админка.

Поэтому C2 создаёт presentation boundary над найденными use cases. Полный интерфейс
кабинета не объявляется уже существующим и не включается скрыто в рефакторинг.

### F04. Прямые зависимости Government шире перечисленных в аудите

[GovSourceRegistry](../../Modules/Government/src/Domain/Showcase/GovSourceRegistry.php),
[MinistryDashboardBuilder](../../Modules/Government/src/Domain/Showcase/Services/MinistryDashboardBuilder.php),
[ContingentSnapshotBuilder](../../Modules/Government/src/Domain/Reporting/Services/ContingentSnapshotBuilder.php)
ссылаются на SchoolOrg/Contingent/Analytics внутренние модели.
Annual builder дополнительно читает EducationDocument и Journal attestation contract.
[RebuildMinistryStatsDailyJob](../../Modules/Government/src/Domain/Showcase/Jobs/RebuildMinistryStatsDailyJob.php)
импортирует чужой `Analytics\Application\Daily\IncrementalWindow`.

Inventory нашёл у Government 25 строк foreign-internal imports, 15 разных symbols
в 11 файлах. Часть — согласованные Platform shared primitives; **это не 25
нарушений**. Полный список доступен в JSON для классификации A1/C1/C2.

### F05. Government уже использует свои read models при выдаче

[MinistrySchoolDashboardReader](../../Modules/Government/src/Application/Ministry/MinistrySchoolDashboardReader.php)
читает `GovMinistrySchoolStatsDaily`, проверяет текущую jurisdiction, permission
и audit. [ContingentSnapshotExporter](../../Modules/Government/src/Domain/Reporting/Services/ContingentSnapshotExporter.php)
читает готовые snapshots, исключает backfill, проверяет current access.

Заменять «все Government чтения на projections» повторно не нужно.
Нужно перенести **получение исходных фактов**, сохранить эти проверки и добавить
freshness/rebuild/complete-generation protocol.

### F06. Юрисдикция имеет действующий атомарный контракт

[ChangeSchoolJurisdiction](../../Modules/Government/src/Domain/Ministry/Actions/ChangeSchoolJurisdiction.php)
оборачивает service/history/denorm/event в транзакцию.
[SchoolJurisdictionService](../../Modules/Government/src/Domain/Ministry/Services/SchoolJurisdictionService.php)
вызывает SchoolOrg writer, а
[SchoolJurisdictionWriteGuard](../../Modules/Government/src/Application/Ministry/SchoolJurisdictionWriteGuard.php)
разрешает соответствующий SQL по call stack.
[SchoolJurisdictionTest](../../tests/Feature/Government/SchoolJurisdictionTest.php)
и [Inv83](../../tests/Feature/Government/Invariants/Inv83JurisdictionHistoryTest.php)
требуют history+denorm атомарность и запрещают прямую запись.

В редакции 2 эта транзакция признана свойством прежней реализации, а не автоматическим
требованием незапущенного продукта. G1/C2 делает Government единственным authority;
школьная копия становится асинхронной. История и немедленная проверка прав сохраняются.
Архитектурная часть INV-83 изменяется явно вместе с каноном и тестами; J1 не сохраняется.

### F07. Inbox уже атомарен в пределах одной connection

[InboxDeduplicator](../../Modules/Platform/src/Infrastructure/Outbox/InboxDeduplicator.php)
делает `insertOrIgnore` и handler внутри `DB::transaction`. Миграция inbox имеет
unique `(event_id, consumer_key)`.
[OutboxWriter](../../Modules/Platform/src/Infrastructure/Outbox/OutboxWriter.php)
проверяет transaction level, отклоняет Cancellable и пишет durable row.

Правильный вывод: эта база уже есть. Он не доказывает, что любой handler использует
ту же connection, не делает преждевременный external effect или выдерживает crash;
такие проверки нужны в B1/D2. «Добавить inbox атомарность с нуля» в план не включено.

### F08. `delivered` уже означает completion всех текущих subscribers

[OutboxRelay::acknowledge](../../Modules/Platform/src/Infrastructure/Outbox/OutboxRelay.php)
считает inbox rows для subscribers из runtime registry и только после равенства
ставит `delivered`. Claim/retry/attempts принадлежат **событию**, jobs всех subscribers
получают один token. Consumer failure меняет общий status; новый claim может сделать
старые queued jobs бесполезными. Subscriber set читается из текущего кода повторно.

Это не воспроизведённая потеря данных, а доказанная структура coupling:
в независимых runtime нужен stable catalog и per-consumer delivery state.
Нельзя просто переименовать `delivered` в `published` или менять subscriber list
по независимо выпущенному binary без протокола старых событий.

### F09. Event registry препятствует независимой композиции

[PlatformServiceProvider](../../Modules/Platform/src/PlatformServiceProvider.php)
читает event registries **всех модулей**. В
[EventRegistryReader](../../Modules/Platform/src/Application/Events/EventRegistryReader.php)
schema metadata требует producer DomainEvent class, handlers — `class_exists`,
а subscriber разрешается через DI container. Это ещё не wire schema transport.

A2/B1 отделяют compile-time schema/catalog от local executable handlers.
Одной проверки imports в Government для этого недостаточно.

### F10. Имя Job не означает очередь

В 21 модуле найдено 15 source-файлов с именем `*Job.php`, из них только 4 source-файла
вообще упоминают `ShouldQueue`: outbox delivery, ministry expiry, journal overdue,
timetable materialization. Текстовый scan не является доказательством всех dispatch
paths, но прямое чтение Government builders подтверждает проблему.

`BuildAnnualContingentSnapshotJob` и `RebuildMinistryStatsDailyJob` — обычные сервисы.
[RecalculateOnJurisdictionChange](../../Modules/Government/src/Domain/Showcase/Listeners/RecalculateOnJurisdictionChange.php)
не ставит job в очередь, а напрямую пересчитывает 30 дней. Его вызов из inbox
удерживает consumer transaction во время пересчёта. AI/content/notification worker
нельзя обещать работающим только после изменения Compose.

### F11. Identity/Files/vetting — существенная часть границы

[MinistryContextRunner](../../Modules/Government/src/Application/Ministry/MinistryContextRunner.php)
и readers/exporter загружают `Identity\Domain\Models\User`.
[MembershipPermissionLayer](../../Modules/Identity/src/Infrastructure/Authorization/MembershipPermissionLayer.php)
зависит от school membership resolver даже при наличии gov branch;
[config/az-guard.php](../../config/az-guard.php) глобально перечисляет все panels.
User реализует Chatom interface — ещё одна причина не считать ORM-модель wire DTO.

[MinistryVettingProcessHandler](../../Modules/Government/src/Application/Vetting/MinistryVettingProcessHandler.php)
использует Contingent PrescreenPort, Files ReplaceAttachments/ResolveDownload,
Identity administrator directory. Attachments меняются и проверяются внутри
approval transaction; prescreen уже имеет отдельную стадию/request_id и incomplete
не даёт approval. B2/B3/C2 сохраняют этот смысл через отдельные Identity/Files/Moderation и K2,
а не механической заменой каждого вызова HTTP-клиентом.

### F12. Настройки, lifecycle и ссылки направлены в обе стороны

Government регистрирует countries/regions ancestry и
`SchoolOrg\Contracts\TerritoryReader`. Core onboarding использует этот контракт.
SchoolOrg регистрирует school ancestry и LifecycleSchoolDirectory, которые нужны
Government. Module providers также регистрируют retention/erasure, morph map и FSM.

Просто выключить provider — значит потерять не только его HTTP. A2/B4 отделяют
reference capabilities и lifecycle ownership. Успешный bootstrap не доказывает
полноту erasure или корректность настроек.

### F13. Сейчас tenancy в PHP; реальные DB grants не исследованы

[TenantContextResolver](../../Modules/Platform/src/Infrastructure/Tenancy/TenantContextResolver.php)
имеет явный school/platform context и восстанавливает прежнее состояние в `finally`.
Это полезный уже существующий механизм; глобальной гарантии worker cleanup он не
доказывает. [TenantSqlGuard](../../Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php)
добавляет application SQL checks/исключения.

В project migrations/init scripts поиск RLS/CREATE POLICY/BYPASSRLS не нашёл
реализации PostgreSQL row policies. Deployed schema/roles не проверялись.
Compose использует одну переменную DB_USERNAME для приложения и PostgreSQL bootstrap.
В план включены отдельные non-owner runtime роли и negative SQL tests, без
недоказанного заявления об уже существующей уязвимости production.

### F14. Архитектурные проверки и ownership уже есть

[ModuleBoundaryGuardTest](../../tests/Unit/Arch/ModuleBoundaryGuardTest.php),
[legacy exceptions](../../tests/Fixtures/Arch/module-boundary-exceptions.php),
[Deptrac](../../deptrac.yaml), `tests/Arch/Rules/TableOwnership*` и
[module map](../../docs/03_Dev/design/19_MODULE_MAP.md) реализуют существенную основу.
Карта сама помечена `attribution_status: partial`. Некоторые новые Government imports
уже шире legacy списка; прохождение архитектурных проверок в этой сессии не заявлено.

Новый набор manifests должен расширить/согласовать этот механизм, а не жить рядом
в качестве второго независимого канона. Целевые DB privileges нельзя выводить
только из исторических table-name prefixes (`org_*`, `idt_*`).

### F15. Library/Tutoring и будущие University/Academy не равны готовым сервисам

У [Library](../../Modules/Library/src/LibraryServiceProvider.php) и
[Tutoring](../../Modules/Tutoring/src/TutoringServiceProvider.php) в `src/` по одному
provider с пустым register; основной реализованной предметной модели там пока нет.
University отсутствует. Clubs, наоборот, имеет реальные зависимости от школьной
структуры, контингента, Journal и Social. Поэтому предлагаемые имена будущих
контуров описывают целевую архитектуру, а не уже действующие приложения.
Редакция 2 создаёт их структуру сразу; для пустых модулей честно отделяет
structure_ready от отсутствующей бизнес-функциональности.

### F16. Ограничение DB-роли затрагивает canonical-account trigger

[Миграция Identity canonical resolution](../../Modules/Identity/database/migrations/2026_09_27_120000_add_canonical_account_resolution.php)
создаёт `idt_guard_canonical_reference()` без SECURITY DEFINER. Она выбирает
`users.merged_into_id FOR SHARE` на новых ссылках, в том числе на `sessions`.
PostgreSQL locking SELECT требует также UPDATE-привилегию хотя бы одной колонки
таблицы. Следовательно, выдача Government только SELECT principal view сломает
этот путь при введении ограниченной роли. Это статическое следствие определения
trigger и [правил PostgreSQL SELECT](https://www.postgresql.org/docs/16/sql-select.html),
не проведённый эксперимент на production.

B2/D2 включают Identity-owned narrow trigger capability K1 с сохранением merge race
protection. SQL внутри функций/триггеров входит в inventory. Этот пример показывает,
почему простое удаление чужих PHP imports недостаточно для разделения.

### F17. AI сейчас прямо связан с денежной транзакцией

[StartAgentRun](../../Modules/AiCore/src/Application/Run/StartAgentRun.php) импортирует
Billing Application ReserveCredits, резервирует деньги и создаёт задачу в общей
DB-транзакции, затем синхронно вызывает LLM. Одних отдельных workers в Compose
недостаточно. C4 вводит durable run/reservation workflow с одним владельцем ledger.

### F18. У клуба уже есть явные результаты проверки внешнего расписания

[LessonOverlapCheck](../../Modules/Clubs/src/Application/Overlap/LessonOverlapCheck.php)
использует Journal Contract и возвращает clear/conflict/unavailable/not_applicable;
для external club school overlap неприменим. Этот контракт полезен для academy,
но не доказывает глобальный запрет любых будущих изменений школьного расписания.
C3 сохраняет различие исходов, а не трактует недоступность как отсутствие конфликта.

### F19. Notifications разрешает аудиторию через несколько доменов

[ResolveRecipients](../../Modules/Notifications/src/Application/Routing/ResolveRecipients.php)
использует Journal audience/parent visibility, Clubs vetting audience и Identity
accounts/relationships/memberships. Самостоятельный worker без переработки этих
adapters всё ещё связан с общей композицией. B5 переносит доменное решение об
аудитории к владельцу факта, оставляя доставку Notifications.

### F20. Analytics — школьные проекции; Platform смешивает kernel и состояние

[Паспорт Analytics](../../Modules/Analytics/CONTEXT.md) закрепляет школьные/родительские
read models и отсутствие владения источниками. Поэтому он остаётся в school,
а внешние источники становятся contracts/facts. [Паспорт Platform](../../Modules/Platform/CONTEXT.md)
содержит одновременно TenantContext/FSM adapters и settings/audit/outbox/lifecycle
таблицы. В target это минимальная локальная библиотека и отдельный сервис состояния,
не общий provider всех доменов.

### F21. FOUNDATION требует перепланирования, а не завершения старой архитектуры

Canonical JSON содержит 25 done, 1 blocked, 7 todo. P5.5/SocKit нельзя объявить
решённым после подготовки Docker profile. Все 33 обязательства распределены в
[foundation-reconciliation.md](foundation-reconciliation.md). Старые результаты
не доказывают новые DB-роли, bootstrap и сетевые контракты.

## 3. Пересмотр всех 27 разделов исходного аудита

| Раздел | Вердикт и применение редакции 2 |
|---|---|
| 1. Фактическая база | Пересобрана локально; deployment вывод устарел; F01–F21 и inventory |
| 2. Название системы | Гибрид самостоятельных сервисов с общей БД; без обещания раздельного DB failure domain |
| 3. Модуль/продукт/tenant/runtime | Принять; добавить отдельно module-only test composition |
| 4. Runtime карта | Все реальные контуры сейчас; 14 owners + admin BFF, без постоянного core |
| 5. Shared kernel | Минимальный closed list; Identity/Files — сервисы, не общие ORM |
| 6. Репозиторий | Monorepo/Modules; один machine registry с генерируемыми docs, без копий приложения |
| 7. Bootstrap | Все 15 profiles; packages/events/FSM/lifecycle/settings/cache тоже ограничены |
| 8. PostgreSQL | Schema/role per service, table owner per module; K1/K2 и technical transport явно перечислены |
| 9. Government | Existing read models сохраняются; producer aggregates; Government authority и async school copy |
| 10. School/University/Academy | School не превращать в generic Organization; academy=Clubs; пустые модули структурно готовы сейчас |
| 11. Docker/сеть | Отдельные profiles/proxy/ресурсы; existing immutable build переиспользовать |
| 12. Взаимодействие | API/events между services, local Contracts внутри service; strict K1/K2 как hybrid exceptions |
| 13. Broker | RabbitMQ не обязателен; PostgreSQL per-consumer transport выбран для всей начальной топологии |
| 14. Outbox/inbox | Existing atomic inbox сохраняется; pinned catalogs/per-delivery retry/fencing обязательны |
| 15. Event contracts | Wire schema независима от PHP handlers; revision/scope/version и mixed-version verification |
| 16. Tenant/auth | Центральный Identity; owner memberships; typed scopes; SQL role не заменяет actor authorization |
| 17. Админка | Самостоятельный admin BFF сейчас, без чужих таблиц и all-provider bootstrap |
| 18. Workers/scheduler | Реальные dispatch/state machines, owner schedules и leases; имя Job недостаточно |
| 19. Нагрузка | Budget общей БД для всех profiles; улучшение latency/RAM без измерений не обещано |
| 20. Релизы | До первого выпуска clean baseline; затем совместимые независимые версии и coordinated DDL |
| 21. Общие возможности | Identity/Files/Notifications/AI самостоятельны в программе; явные резерв/commit/recovery contracts |
| 22. Разработка | Module ownership + SQL/runtime/package checks; не просто соглашение не трогать соседа |
| 23. CI | Module/service components, provider/consumer contracts, реальные grants/concurrency/integration |
| 24. AI-агенты | Task envelope, allowed paths, pinned contracts, собственные ресурсы; доказать репетицией D1 |
| 25. Этапы | Заменить на A/B/C/D для всей платформы; 20 срезов с dependencies/acceptance/rollback |
| 26. Готовность | Отдельные structure/behavior/release states; skeleton/fake не означает рабочий продукт |
| 27. Следующий проход | A1 превращает статические связи в полный ledger; runtime/DB/load результаты не выдуманы |

## 4. Изменения действующего канона

| Прежнее решение/механизм | Целевое изменение |
|---|---|
| ADR-001: единый deployment | A1/A2: все 15 profiles, module/service различены |
| Module map JSON в Markdown, partial ownership | A1: полный machine source, прежняя карта — generated view |
| INV-119/event-wide retry и mutable subscriber catalog | B1: один retry owner на delivery, pinned recipients/catalog; outbox/inbox гарантии сохраняются |
| Запрет LISTEN/NOTIFY как транспорта | Сохраняется |
| INV-83: history + school denorm одной транзакцией | C2: Government authority/history атомарны локально, school projection асинхронна и не авторизует |
| User и Files как shared in-process capabilities | B2/B3: отдельные сервисы; K1/K2 сохраняют только строгие необходимые invariants |
| Фильтр тестов одного модуля | A4: отдельный bootstrap/schema/resources, дополненный contract/integration suites |
| FOUNDATION sequential completion прежней архитектуры | Новая программа принимает незавершённые обязательства, не ждёт полного окончания старой |

Канон реализации меняется вместе с соответствующим кодом и проверками. Здесь
решение выбрано, но старый код не объявлен уже переписанным.

## 5. Приоритеты и ограничения

| Приоритет | Работа | Срезы |
|---|---|---|
| Блокирует независимую разработку | Полный ownership, bootstrap, migrations/resources, module runner и contracts | A1–A5 |
| Блокирует правильную интеграцию | Per-consumer delivery, Identity, Files, settings/lifecycle, notifications | B1–B5 |
| Блокирует автономные продукты | Все реальные foreign ORM/SQL/DI/business seams, routes и workers | C1–C6 |
| Блокирует утверждение о готовности | Agent rehearsal, реальные fault/grant/contract tests, build/release/restore | D1–D4 |

Принятые издержки: 15 runtime profiles, сеть между продуктами, общая БД и DDL,
два узких business SQL contracts, собственный durable transport. Это сознательная
архитектура для ранней изоляции по запросу владельца. Она не доказывает ускорения
разработки/производительности заранее; D1/D2 дают практическую проверку.

Полная атрибуция dynamic dependencies, таблиц packages и call paths — обязательный
исполнительный A1. Текущий static inventory имеет 99 declared module edges,
126 import edge groups и 311 foreign-internal import observations; это **не**
число нарушений. Полного ручного call graph всех 1557 файлов не заявляем.

## 6. Проверка документов

[research/validation.json](research/validation.json) описывает только проверку
артефактов: references, coverage модулей/профилей/старого аудита/FOUNDATION,
связность срезов и неизменность source hashes. Новые architectural/DB/PHP проверки
сейчас не исполнялись. Наличие планируемого test case не даёт runtime PASS.
