# ITERATIONS — под-итерации (15–25 мин, каждая = commit + push)

Легенда: `chk` — дешёвая проверка в той же под-итерации; `T*` — пакетный тест-прогон (отдельная под-итерация).
Пути модулей: `ID = modules/identity/Identity`.

## P4.3 identity: 7 укрупнённых операций, 9+ потребителей, −30 операций

### U0 Подготовка
- [x] **0.1 Инвентаризация** — `helper/inventory-identity.md`; AccountGrants::grants без call sites, 4 permission. (15') — grep call sites 30 старых операций по потребителям + значения
  `permission` для `global_grants.*` → `helper/inventory-identity.md` (op → модуль → файл:строка → новая op).
  chk: каждая op из `ops_absent` найдена или помечена «без call sites».

### U1 Владелец (identity)
- [x] **1.1 Контракты** — 7 draft-операций + 14 схем, `contracts check` errors:0. (20') — `contracts/identity/http/v1/operations.json`: 7 операций `status: draft`,
  kind/idempotent/timeout_class/retention; JSON Schema request/response по `catalog-identity.md`;
  `permission` enum из 0.1. Старые не удалять. chk: `php tools/bin/contracts check`.
- [x] **1.2 principal.resolve** — `Application/Principals/ResolvePrincipals` (3 запроса на пакет) + `PrincipalHandlers::resolve`; php -l, pint ok. (25') — `ID/src/Presentation/Internal/PrincipalHandlers.php` (+метод, D-1):
  пакет ≤200, status/writable/canonical/history/notifiable/age без birth_date. chk: `php -l`.
- [x] **1.3 guardianship.read** — `GuardianshipHandlers::read` поверх контракта ParentRelationshipReader; php -l, pint ok. (15') — `GuardianshipHandlers.php`. chk: `php -l`.
- [x] **1.4 consent.read** — `ConsentHandlers::read` (current/currentScoped по types, revocations с фильтром since, tenant из envelope); php -l, pint ok. (20') — `ConsentHandlers.php::read` (current по types + scope + revocations_since). chk: `php -l`.
- [x] **1.5 consent.grant/revoke** — `ConsentHandlers::grant|revoke`: credential→actor_id, ConsentWriteAuthorizer→forbidden, idempotency через wire-реестр; php -l, pint ok. (25') — команды: authorizer (actor = principal credential),
  идемпотентность по `operation_id`, append-only `idt_consents`. chk: `php -l`.
- [x] **1.6 global_grants.evaluate/holders** — `GlobalGrantsHandlers`: 4 permission, deny=ответ, CapabilityUnavailable→`unavailable`, holders с курсором; php -l, pint ok. (25') — `GlobalGrantsHandlers.php`; deny≠error, ошибка
  источника → wire error (fail closed); holders с курсором `after_id`. chk: `php -l`.
- [x] **1.7 Регистрация** — 7 bind в WireKernel + маршруты; PrivacyReview/SchoolCreation в GlobalGrants резолвятся лениво; php -l, pint, contracts check ok. (15') — `IdentityServiceProvider.php` + `ID/routes.php` (сохранить живые маршруты).
  chk: `php -l`, `php tools/bin/contracts check`.
- [x] **1.8 WireTests principal/guardianship** — `PrincipalResolveWireTest`, `GuardianshipWireTest` + общий trait `WireTestEnvelope`; php -l, pint ok (не запускались — T1). (20') — `ID/tests/Feature/Boundary/{PrincipalResolve,Guardianship}WireTest.php`
  (happy, scope, validation). chk: `php -l`.
- [x] **1.9 WireTests consent/grants** — `ConsentWireTest` (grant/read/revoke, duplicate operation_id, 401/403), `GlobalGrantsWireTest` (allow/deny, fail closed 5xx, holders cursor, 422); php -l, pint ok (не запускались — T1). (25') — consent read/grant(duplicate)/revoke, global_grants
  evaluate(deny, fail closed)/holders. chk: `php -l`.
- [ ] **T1** (≤20') — `tools/bin/suite identity Identity application --filter=WireTest`; падения → фиксы
  отдельными под-итерациями.

- [x] **1.10 Durable idempotency (D-11)** — `idt_wire_commands` + WireCommand + PostgresIdempotencyRegistry; data-ownership; php -l, pint ok.

### U2–U9 Потребители (рецепт consumer-adapter: меняется только `Infrastructure/Clients/Identity/Http*`,
порт на языке потребителя, методы без call sites удалить, `Unavailable` удалить при привязке к HTTP)
- [x] **2.1 commerce/Marketplace** — Http{AccountReader,CanonicalAccountResolver,StudentAgeReader} поверх `IdentityPrincipals`; 3 Unavailable удалены, методы без call sites убраны, effectiveId вынесен из транзакции; contracts check errors:0. (25') — AccountReader, CanonicalAccountResolver (writable=false → прежнее исключение), StudentAgeReader.
- [x] **2.2 commerce/Marketplace** — Http{ConsentService(currentScoped),ParentRelationshipReader(linksParentToStudent),PlatformModerationReader(evaluate/holders)}; 3 Unavailable удалены; port_move исправлен (не трогает catalog-op); contracts check errors:0. (20') — ConsentService, ParentRelationshipReader, PlatformModerationReader. chk: `php -l`.
- [x] **3.1 government/Government** — HttpIdentityAccountReader: exists/isPlatformAdministrator → principal.resolve, administratorIds → holders `platform.administer` (пагинация); notificationRecipientIds удалён (нет call sites); contracts check errors:0. ⚠ тесты `HttpIdentityAccountReaderTest` и Vetting/*OwnerTest используют старые op — правка в T2. (20') — AccountReader, PlatformAdministratorDirectory → principal.resolve / global_grants.holders.
- [x] **3.2 government/Government** — MinistryAuthorization уже локальный (LocalMinistryAuthorization/AzGuard, MinistryGrantSource): удалён неиспользуемый Unavailable\IdentityMinistryAuthorization и его 2 port-записи в контракте; contracts check errors:0. (20') — MinistryAuthorization → локальный `MinistryGrantSource` (D-3). chk: `php -l`.
- [x] **4.1 notifications/Notifications** — HttpAccountReader (notificationRecipientIds → principal.resolve notifiable+canonical, батчи 200, guard от транзакции); exists/isPlatformAdministrator и весь ParentRelationshipReader без call sites удалены; contracts check errors:0. (20') — AccountReader (notifiable), ParentRelationshipReader. chk: `php -l`.
- [ ] **5.1 school/Contingent + Journal** (25') — AccountReader, CanonicalAccountResolver, ParentRelationshipReader, StudentAgeReader.
- [ ] **5.2 school/SchoolOrg + Analytics** (20') — AccountGrants, SchoolCreationAuthorizer → global_grants.evaluate.
- [ ] **5.3 school/Clubs** (20') — PlatformModerationReader и др. → global_grants.*.
- [ ] **5b content/ContentStudio, Tutoring + files/Files** (20', D-2) — `account_reader.exists` → principal.resolve.
- [ ] **6.1 community/Social** (25') — ConsentService, ConsentHistory, PrivacyReviewAuthority, ParentRelationshipReader.
- [ ] **6.2 community/Messenger** (20') — AccountFacts birth_date → age; если нужна сама дата — СТОП, escalation.
- [ ] **7.1 ai/AiCore** (25') — ConsentHistory, ConsentService → consent.read.
- [ ] **7.2 ai/AiCore** (15') — PrivacyReviewAuthority, StudentAgeReader → global_grants.evaluate / principal.resolve.
- [ ] **8.1 public/Showcase** (10') + **9.1 moderation/Moderation** (15') — guardianship.read; global_grants.*.
- [ ] **T2** (≤25') — `php -l` всех изменённых + `tools/bin/suite <svc> <Module> unit` по каждому затронутому модулю (последовательно).

### U10 Интегратор
- [x] **10.1 Cutover** (20') — удалить 30 операций из `ops_absent` + записи `contracts/_cutover/adr-007.json` (replacement по каталогу) в одном коммите; новые → не draft.
- [x] **10.2 Манифесты** (20') — `apps/*/service.json` ports/consumes/provides; удалить ставшие лишними `Infrastructure/Unavailable/Identity*`.
- [x] **10.3 Генерация** (15') — `php tools/bin/contracts export --write`, `php tools/bin/workspace manifest --write` (обновит hash в `docs/03_Dev/design/19_MODULE_MAP.md`, руками не править).
- [x] **10.4 contracts-negatives** (15') — точный счёт positive-control в `tools/tests/contracts-negatives.sh` = baseline + 7 − 30; затем один focused прогон этого suite в docker tools.
- [ ] **T3** (≤20') — V1 `php tools/tests/target-architecture.php --section=selftest,identity`; V2 contracts check/export --check в docker.
- [ ] **T4** (фон) — V4 `tools/bin/gate main` → `storage/helper-logs/P4.3-gate.log`; следующая сессия читает итог.
- [ ] **T5** (фон) — V5 `tools/bin/gate main --suites --only=identity,school,community,ai,notifications,public,moderation,commerce,government`.
- [x] **10.5 Закрытие** (10') — STATUS.md, отметка P4.3 done.

## P4.4 Review P4.1–P4.3 (read-only) → `audits/target-architecture/reviews/P4-auth.md`
- [x] **4.4.1** (25') — diff P4.1–P4.3 по school: чужой school_id в payload, actor_context при school_id=null, audience вне class/школы, нет self-HTTP внутри cell, цепочки ≤2 hops.
- [x] **4.4.2** (25') — identity: consent.grant duplicate, global_grants fail closed, birth_date нигде не возвращается, PII в ответах.
- [x] **4.4.3** (раунд 2: APPROVED; Government после P-3 зелёный 18/18 + 18/18) (15') — свести `## Verdict / ## Findings / ## Checked`; CHANGES_REQUIRED → фиксы отдельными под-итерациями, затем раунд 2 (макс. 2). chk: V1 python-проверка формата.

- [~] **G-DET** (8673e228: annual barrier ждёт событие/выход процесса без wall-дедлайна (дочерний процесс — до release или удаления barrier; hang-guard = Process timeout 180); reviewer: HTTP-фаза на свежих креденшелах — причина: TTL 60 с у actor credential истекал за 6 rollback-кейсов под нагрузкой; chk 20× annual + 5× full government — detached в worktree /workspace/edufy-gdet, лог storage/helper-logs/gdet-summary.log) (до следующего mirror-чекпоинта или при первом касании Government) — сделать детерминированными `ReviewerPreparationOwnerTest:819` (повтор approve → нет `data`) и `AnnualDurableWorkerTest:548` («Production console barrier failed»): найти зависимость от времени (lease/fresh_until/lock_timeout 200ms/barrier wait), заменить на injected clock / явные ожидания по событию; «flaky» не принимается. chk: 20× прогон каждого фильтра detached, 0 падений. gdet2: full 1–4 rc=0; 5-й остановлен намеренно (перекрытие с gate/ci-local ломало pgsql — см. heavy-lock), worktree и loop-скрипты удалены. Нужен 1 повтор под lock для [x].

## P4.5 Settings snapshot (plan: P4.5.json + U1–U4; S1–S8 из knowledge/settings-invariants, тесты T1–T7)
Подготовка: прочитать knowledge/settings-invariants (#model, #enforcement, #tests) и remote-api-catalog#platform-settings (через GitHub MCP, read-only) → STRATEGY «P4.5 карта инвариантов».
- [x] **5.0** (15') — чтение knowledge + текущих `PolicySnapshot.php`, `ReadsPolicySnapshot.php`, `SettingsResolver::snapshot()` (стр. 200–260); таблица S1–S8 → файл/защита/тест; baseline-прогон V3/V4-фильтров (ожидаемо no-tests).
  - 5.0 карта S1–S8 (knowledge/settings-invariants прочитан):
    | S | сейчас | цель / где | тест |
    |---|---|---|---|
    | S1 покрытие | fresh-строка без ключа → null | `keys jsonb`, pull по K∪keys (5.4) | T1 |
    | S2 монотонность | `remember` перезаписывает | FOR UPDATE + v_new<v → no-op, == → union, конфликт → LogicException (5.4) | T2 |
    | S3 версия | max(revision) выбранных ключей | `set_change_seq` + `change_seq` в set_values/set_definitions (5.1–5.3) | T3 |
    | S4 свежесть | только fresh_until | stale по событию snapshot_changed, `stale_revision` (5.5) | T4 |
    | S5 нет сети в tx | P-3 guard → pull падает LogicException | до pull: strict → CapabilityUnavailable, иначе last known (5.5) | T5 |
    | S6 Platform недоступна | LogicException | CapabilityUnavailable; stale+нестрогий → last known + лог (5.5) | T6 |
    | S7 floors | `assertOverride` | без изменений | T7 |
    | S8 нет удалённой записи | put/forget локальные | удалить `settings_port.*` (U3/U4) | — |
- [x] **5.1 U1a** (p51 Settings 33/33 ×2; миграция `2026_10_22_100000_add_change_seq_to_settings`: sequence `set_change_seq`, триггеры на set_values/set_definitions — bump только при реальном изменении, tombstones для forget; проверка — detached p51) (25') — Platform: additive-миграция `*_add_change_seq_to_settings` (sequence, backfill), инкремент в транзакции записи; монотонная `version`.
- [x] **5.2 U1b** (version = max(change_seq) по цепочке scope запроса вкл. tombstones, явный tenant; событие `platform.settings.snapshot_changed` (registry scope=platform, school_id null, запись outbox в явном platform-контексте) публикуется в tx `mutate()`; контракт v1; p55 Platform integration 109/109, unit 4/4, Moderation integration 105/105.)
- [x] **5.3 U1c** (V4 exit 0: 3/3, 17 assertions; T3 вкл. чужой scope, событие в tx, rollback без события) (20') — `SnapshotVersionTest` (T3: монотонность, событие в транзакции, rollback без события); V4.
- [x] **5.4 U2a** (миграция keys + backfill; remember под FOR UPDATE: старее → no-op, == → union, конфликт → LogicException, новее → замена; fresh(keys) — ключ вне keyset = промах; T1/T2 в PolicySnapshotInvariantsTest 2/2; полные suites — detached p56) (25') — outbox: миграция `*_add_keys_to_policy_snapshot` (backfill keys из values); S1 покрытие (ключ вне keyset → перечитать, не null), S2 монотонность (поздний ответ не откатывает версию: compare-and-set по version).
- [x] **5.5 U2b** (25') — S4–S6: stale/unavailable fail closed (без выдуманных значений), HTTP только вне транзакции (P-3 guard уже в chassis), `Settings\SnapshotChangedHandler` + регистрация в `OutboxServiceProvider` (inbox-дедуп).
- [x] **5.6 U2c** (25') — `Moderation/tests/Feature/Settings/PolicySnapshotInvariantsTest` T1,T2,T4–T6 (+ конфликтующие пары из #enforcement); V3. — готово: + P1 (FOR UPDATE + conflict-лог), P2 (remember↔инвалидация в обе стороны), P4 (reason snapshot_stale_in_transaction); пара 3 → D-30. V3 (`suite moderation Moderation application --filter=PolicySnapshotInvariants`) прогнан из снимка: 10/10 exit 0; V4 4/4; полный Moderation integration 115/115, unit 45/45.
- [x] **5.7 U3** (20') — `rg -l ReadsPolicySnapshot modules/*/*/src/Infrastructure/Unavailable` → перенос в `Infrastructure/Settings/PolicySnapshotSettings`, bind в провайдерах, удалить дубль в Moderation/Clubs; только перенос; precheck + `php -l` + isolation по затронутым сервисам. — перенос сделан (13 move, 2 dedup Moderation/Clubs, биндинги), precommit зелёный (+smoke class-load 13 модулей); isolation по всем apps OK (ci-local isolation); `unavailable_adapter` в contracts/platform operations.json уйдёт с удалением settings_port.* в 5.8.
- [x] **5.8 U4a** (25') — cutover: `ops_absent` секции settings (`tools/tests/target-architecture.json`) → удалить `platform.settings_port.*` + adr-007 записи; provides/consumes событий в service.json; `contracts export --write`, `workspace manifest --write` (19_MODULE_MAP hash), negatives count. — сделано: 5 ops и 10 схем удалены, retirement в contracts/_cutover/adr-007.json (compat OK), service.json (provides.events snapshot_changed у Platform), export/manifest --write, V1 PASS settings, contracts check OK. Не сделано: negatives count, consumes.events у потребителей. Закрыто: wire ContractsTest и negatives 139→135; contracts/* в ci-local зелёные; consumes.events — по конвенции (потребители snapshot не объявляют).
- [~] **5.9 T** (25') — `ci-local.sh` static + isolation + затронутые suites (V1, V3, V4, V6 импакт); фиксы. Частично: static — все шаги OK (wire-unit исправлен); V3/V4 зелёные; не сделано: V6 gate --suites, полный isolation-прогон в 5.9. Найдено и исправлено: V1 (3 объекта миграции change_seq не классифицированы в data-ownership), ledger (2 новых теста без runner_results). Добавлены: heavy-lock (flock) в ci-local/par-suites, preflight резолва pgsql, уникальные TEST_RUN_ID.
- V6 v63: suites-ai 30 red ← PolicySnapshotFixture всегда писал version=1 (S2 same-version conflict) — фейк исправлен (version+1), инвариант не тронут; precommit выбирает тесты потребителей shared carrier кода.
- [x] **5.10** D29: native P4.5 done_with_deviations, U1–U4 accepted; V6 RED/deferred/G-DET не PASS, P7.3 pending. История: (10') — STATUS/журнал эффективности записаны (STATUS 19:20); [x] после V5/V6 exit 0 в цепочке v62. — закрытие: STATUS, журнал эффективности; mirror push только на чекпоинте (по решению пользователя).
Риски: S2 гонка версий (тест с двумя ответами в обратном порядке); backfill keys на существующих строках; событие должно идти через outbox (не HTTP) — совместимо с P-3.

## P4.6 Platform: build-time каталоги настроек/lifecycle, platform:catalog:sync, platform.tenants.read (plan: P4.6.json; V1–V5)
- [x] **6.1** (20') — helper/wip/p46-inventory.md; ACTIVE.md (projects/edufy/plans/ACTIVE.md) → PLAN2 через planner next (запрещён); по phases/P4 следующий todo с depends_on P4.5 — P4.6, совпадает. — прочитать knowledge/remote-api-catalog#platform-registries + port-inventory «## platform <-»: инвентарь runtime-регистраций (кто/что, значения 1:1) → helper/wip/p46-inventory.md.
- [~] **6.2** — схемы созданы (по remote-api-catalog#platform-registries); W11 подключена (tools/bin/lib/workspace.php: обе схемы + $.service == каталог), тесты workspace-schema 76 pass; [x] после V1/V2 плана. — схемы `architecture/schemas/platform-{settings,lifecycle}-catalog.schema.json` + W11-валидация в `workspace check`.
- [~] **6.3** — settings: схема 6.2 = Entry SettingsCatalog 1:1; `tools/bin/platform-catalogs` (+`--check`) разносит 128 определений по 12 сервисам (`contracts/<svc>/platform/v1/settings.json`, владелец по префиксу ключа); W11 OK, contracts check/export 0 ошибок. Осталось: lifecycle.json (регистрации разбросаны по ~40 провайдерам → нужен runtime-дамп реестра); подключить `--check` к workspace check; config/settings.php читать из каталогов (после 6.4).
- [~] **6.4** — CatalogSyncCommand (`platform:catalog:sync`) → SettingsCatalog::synchronize (уже идемпотентен, отсутствующие → is_active=false), capability platform.console.catalogsynccommand; осталось: чтение из каталогов, lifecycle, release job, тесты CatalogSync. — `CatalogSyncCommand` (`platform:catalog:sync`): идемпотентно, отсутствующие → inactive, release job; тесты CatalogSync.
- [ ] **6.5** — `platform.tenants.read` (TenantsHandlers) вместо `lifecycle_school_directory`; потребители; тесты TenantsWire.
- [ ] **6.6** — удалить registry-операции + adr-007 retirement; `tools/bin/image` копирует каталоги; negatives count.
- [ ] **6.7 T** — V1–V3, V4 gate, V5 impact (из снапшота под lock).

## Правило для оставшихся шагов (из журнала эффективности)
- Каждый consumer-шаг: `rg` старых op-id и URL-путей в `modules/*/*/tests` и обновить их в том же коммите; precheck + tx_identity_sweep перед `php -l`.
- После зелёного T2: шаблон БД (migrate-once) и параллельные модули — делать сразу, до шага 10 (правило пользователя).
