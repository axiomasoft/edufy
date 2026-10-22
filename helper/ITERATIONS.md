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
- [ ] **10.4 contracts-negatives** (15') — точный счёт positive-control в `tools/tests/contracts-negatives.sh` = baseline + 7 − 30; затем один focused прогон этого suite в docker tools.
- [ ] **T3** (≤20') — V1 `php tools/tests/target-architecture.php --section=selftest,identity`; V2 contracts check/export --check в docker.
- [ ] **T4** (фон) — V4 `tools/bin/gate main` → `storage/helper-logs/P4.3-gate.log`; следующая сессия читает итог.
- [ ] **T5** (фон) — V5 `tools/bin/gate main --suites --only=identity,school,community,ai,notifications,public,moderation,commerce,government`.
- [ ] **10.5 Закрытие** (10') — STATUS.md, отметка P4.3 done.

## P4.4 Review P4.1–P4.3 (read-only) → `audits/target-architecture/reviews/P4-auth.md`
- [ ] **4.4.1** (25') — diff P4.1–P4.3 по school: чужой school_id в payload, actor_context при school_id=null, audience вне class/школы, нет self-HTTP внутри cell, цепочки ≤2 hops.
- [ ] **4.4.2** (25') — identity: consent.grant duplicate, global_grants fail closed, birth_date нигде не возвращается, PII в ответах.
- [ ] **4.4.3** (15') — свести `## Verdict / ## Findings / ## Checked`; CHANGES_REQUIRED → фиксы отдельными под-итерациями, затем раунд 2 (макс. 2). chk: V1 python-проверка формата.

## P4.5 Settings snapshot (план; детализация после P4.4)
U1–U4 плана: инварианты S1–S8 + additive миграции `carrier_policy_snapshot.keys`; событие
`platform.settings.snapshot_changed` + инвалидация у потребителей; удаление `platform.settings_port.*`;
переименование `Infrastructure/Unavailable/PlatformSettingsPort` → `Infrastructure/Settings/PolicySnapshotSettings`;
тесты T1–T7. Будет разбито на ~8–10 под-итераций в начале P4.5.


## Правило для оставшихся шагов (из журнала эффективности)
- Каждый consumer-шаг: `rg` старых op-id и URL-путей в `modules/*/*/tests` и обновить их в том же коммите; precheck + tx_identity_sweep перед `php -l`.
- После зелёного T2: шаблон БД (migrate-once) и параллельные модули — делать сразу, до шага 10 (правило пользователя).
