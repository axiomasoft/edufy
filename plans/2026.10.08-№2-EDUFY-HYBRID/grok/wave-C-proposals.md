# Волна C — глобальные проблемы и предложения

Живой список: каждая итерация C дописывает свой раздел. Здесь только наблюдения и
варианты; ничего из этого не реализовано вне плана итерации. Рекомендации помечены **→**.

## C5.1 (Moderation)

### P1. Синхронный вызов владельца внутри транзакции потребителя
`HeldMessageStoreRepository::createHeldWithReport` (Messenger) и `SanctionsProcessHandler` →
`PlatformBanStaffMembership` (School) вызывают чужого владельца внутри `DB::transaction`.
При откате локальной транзакции удалённый эффект остаётся. C5.1 смягчила Messenger: ключ held
message детерминирован (канал + client message id), повтор получит тот же report.
- A: оставить; идемпотентные ключи на всех таких командах.
- B: outbox intent → relay, как notifications intents (B5.1).
- C: saga с компенсацией.
**→ B** для эффектов «запиши у владельца» (ban membership, held report): тот же механизм, что уже есть
в B5.1. Сделать в итерации владельца потребителя (C5.2 community, C1.1 school).

### P2. Идемпотентность wire-сервера только в памяти процесса
`InMemoryIdempotencyRegistry` во всех WireKernel. После рестарта или на второй реплике повтор
operation_id исполнится заново. Moderation защищена бизнес-ключами (prescreen key, report source_key,
held request_id), но это не общая гарантия.
- A: таблица `carrier_idempotency` в `packages/outbox` + `DbIdempotencyRegistry` с retention из
  `idempotency_retention_days` контракта.
- B: Redis.
**→ A**: те же носители B4.1, без новой инфраструктуры. Отдельная итерация платформы (D2.x) или
пакетный шаг перед C6.2.

### P3. Credentials wire берутся только из `config/wire.php` (пусто)
Все сервисы: `credentials => []`, тесты подставляют config. Production-путь загрузки (env/secret
mount) не описан и не проверен.
**→** Общий loader в `packages/wire` (`EDUFY_WIRE_CREDENTIALS_FILE`, sha256 only), проверка в boot suite.
Решение владельца по формату секрета — в decisions_needed.

### P4. Identity readers модерации ещё Unavailable
Revoke и authority модератора (`SanctionsPolicy`) зависят от Identity readers, которые в moderation
по-прежнему `CapabilityUnavailable` (B2.1 закрыл только часть портов). В C5.1 работают только с
doubles; production revoke сейчас вернёт `unavailable` (fail closed, это корректно).
**→** Закрыть в C1.1/C1.2 (identity/school readers) и повторить boundary test с реальным Identity.

### P5. Контракты moderation остаются `draft`
12 операций реализованы и проверены doubles + producer test, но статус draft (waivers в
`breaking_changes`). **→** Перевести в `stable` после интеграции первого реального потребителя (C5.2);
до этого compat допускает изменения с waiver.

### P6. Расхождение age_band
ContentStudio шлёт `"10-14"`, контракт moderation — `child|teen|adult|unknown`. Сейчас такой запрос
отвергается схемой (422 → `CapabilityUnavailable`, контент удерживается — fail closed).
**→** Маппинг в адаптере ContentStudio (C4.x), не расширять enum moderation.

### P7. Port `PrescreenGate` в Messenger без production-вызова
`PrescreenGatePipe` (Chatom pipe) в hybrid не перенесён; адаптер готов, вызывающего нет.
**→** Подключить при переносе Chatom pipes (C5.2).

### P8. Кросс-тенантное чтение через exemption
`ActiveTeachingSanctionLookup`, `ModerationRetentionHoldReader`, `OrphanReferences` читают
`mod_*` вне scope через `ModerationTenantSqlExemption` (allowlist по классам backtrace).
- A: оставить allowlist (явный, проверяемый).
- B: platform-scoped read model (материализация «активные санкции по user_id» без school_id).
**→ A** сейчас; B — если появится второй такой reader.

### P9. Платформенные порты Settings/AuditFeed заменены owner-local адаптерами
Moderation больше не вызывает Platform для settings (читает `carrier_policy_snapshot`) и audit feed
(свой `carrier_audit`). Platform contract `operations.json` всё ещё перечисляет Unavailable-адаптеры
Moderation как consumer (устаревшие метаданные).
**→** Очистить метаданные контрактов Platform в итерации платформы; не трогать в C5.1 (чужой owner).

### P10. Точность времени в носителях
`carrier_audit.created_at` был `timestamp(0)` (Laravel default precision 0) — исторические проверки
`read_at == created_at` ломались. C5.1 расширила только `carrier_audit` до микросекунд. У
`carrier_outbox`/`carrier_inbox` тот же default.
**→** Расширить остальные timestamp носителей одной миграцией пакета (нужна только если порядок
событий в пределах секунды станет значимым).

### P11. `OwnerAdmission` в Application слое (baseline Deptrac 1658)
Старые Application классы вызывают `Infrastructure\Composition\OwnerAdmission` (require/resolve) —
это пропущенные (baseline) нарушения слоёв. Новые классы C5.1 используют обычную constructor injection,
без admission; Deptrac ratchet это удерживает.
- A: оставить baseline, сокращать по мере переноса модулей.
- B: перенести admission в Presentation/handlers (точка входа), Application — чистый DI.
**→ B** постепенно, в итерации каждого владельца (сокращать baseline, не расширять).

## Выравнивание с mirror main (2026-10-11, grok/main-alignment.md)

### P12. ContentStudio `EventOutboxReader` читать собственный outbox — **решено владельцем 2026-10-11: (a), сделано**
`ModuleStatusChanged` — собственное событие content, а detector IllegalModuleStatusTransition ходит в
порт Platform, который на feat всё ещё Unavailable (`pending:B1.1`), хотя ledger `a5_1` пишет kind api /
B1.1 / `platform.event_outbox_reader.payloads_by_name`. Main (9dc18af4) сделал `OwnEventOutboxReader` над
своим outbox. Предложение: адаптер над `carrier_outbox` content-схемы (name → payload), ledger api → local,
контракт platform op удалить; тест detector. Не перенесено в alignment: меняет классификацию ledger/контракта.

### P13. `tools/bin/new-service --all --force` не воспроизводит apps — **решено владельцем 2026-10-11: `--check` + исправить дрейф**
После переноса фикса main провайдер outbox генерируется, но остаётся дрейф: позиция `php` в require и
лишний `ext-pdo` (15 файлов). Ни одна проверка не сверяет генератор с деревом. Предложение: привести
генератор к фактическим apps и добавить `new-service --check` в workspace check.

### P14. Deptrac baseline `PublishDomainEvent → OutboxWriter`
Main убрал пару, переведя публикацию Platform в пакет outbox. На feat Platform держит свой outbox рядом с
carriers. Предложение: при консолидации Platform-outbox в carriers (B-line follow-up) удалить пару.

## decisions_needed (C5.1)

1. **Сироты K1 в moderation.** Reconcile сейчас только сообщает и пишет audit (DP-08: evidence
   хранится). Варианты: (a) только отчёт (текущее); (b) псевдонимизация account id в сиротских строках
   после retention; (c) удаление после retention. Рекомендация: (b) после срока retention.
2. **Отзыв verdict → withdraw у владельца.** Сделано событием `moderation.verdict.revoked`
   (у product owners пока нет команд withdraw). Подписчики появятся в их итерациях. Нужен ли
   синхронный withdraw-command в контракте владельцев (C4.x/C5.2)? Рекомендация: событие + idempotent
   consumer, без синхронной команды.
3. **reports.submit на `users`.** Guard ComplaintMachine принимает жалобу на пользователя только если
   цель — учитель школы. Через wire пользователи/ученики могут захотеть жаловаться на других
   учеников. Расширять ли guard? Рекомендация: не расширять в C5.1, решение продукта.
4. **Формат production wire credentials** (P3): файл секрета vs env JSON.
5. **P12: ContentStudio EventOutboxReader** — решено (a): свой outbox, ledger api→removed (a5_1) + overlay p12, контракт platform удалён.

### P15. Устойчивость isolation к пропавшему testbench cache
C1.1: isolation-ai упал на boot larastan (нет `bootstrap/cache/packages.php` в tools/vendor testbench-core), повтор OK.
Предложение: gate/isolation перед phpstan выполняет `testbench package:discover` (или создаёт cache) в tools контейнере.

## decisions_needed (C1.1)

1. **parent_relationship_reader** у Identity без owner handler — school тесты на scripted double. Закрыть в C1.2 (identity readers)?
   Рекомендация: да, вместе с P4.
2. **Lifecycle школы локальный** (решено исполнителем): platform больше не держит registry школьных данных; Platform
   получает только агрегированные события. Если нужен центральный реестр erasure — отдельная операция владельца Platform.

## Plan audit (2026-10-14, grok/plan-audit.md)

### PA1. Impact `architecture/**` → все 15 сервисов
Каждая новая таблица (`data-ownership.json`) или правка ledger тянет isolation ×15 локально и в CI.
- A: оставить (fail-safe).
- B: в `tools/bin/impact` атрибутировать `data-ownership.json`/`architecture/ledger/*` по полю owner записи, остальное — все.
**Решено владельцем (2026-10-14): B**; при неопределимом владельце — полный набор; CI остаётся авторитетом. Реализация в impact — отдельный шаг.

### PA2. Кто проводит review C6.2 и D4.1
review.md описывает Codex со свежим clone; A и B фактически принял владелец (GO). **Решено владельцем (2026-10-14):** Codex на локальном компьютере владельца по review.md; на гейтах C6.2/D4.1 подготовить пакет review и промпт Codex и остановиться.

### PA3. Размер входного контекста агента
`handoff.md` 615 строк, `status.json` с полной историей итераций читаются при каждом старте.
**Решено и сделано (2026-10-14):** история вынесена в `handoff-history.md`/`status-history.json`.

### C1.2 deferred (2026-10-14)
- `school.intervals.check`/`school.participants.read` → C3.1 вместе с потребителем Clubs.
- Факты publish/withdraw для Showcase → C6.1 (контракта нет).
- Межсервисные сценарии notifications/transfer/document download → `tests/System` в D2.1.
- Тип `education_document` в `school.visibility.check` → D2.1 вместе с DocumentDownloadAuthorizationTest.

### C2.1 deferred (2026-10-14)
- (исправлено) prescreen для vetting подключён к `moderation.prescreen.request` (C5.1 уже готов); settings — через локальный policy snapshot (B4.1); устаревшие флаги capabilities исправлены.
- Транспорт события `gov.school.jurisdiction_changed` и wire `government.jurisdictions.change` → D2.1.
- Legacy тесты отчётности/дашборда/экспорта (7) → C2.2; межсервисные (9) → `tests/System` в D2.1.

## C2.2 deferred
- Legacy tests → D2.1 (cross-service): Inv82NoPiiTest (platform lifecycle retain verdict; columns/suppression ported), ContingentSnapshotCountsTest (school-owned counting SQL needing Contingent/Journal/Identity fixtures), RegionResolutionLevelTest (KB cascade platform→school→class).
- Export request/download entry point for officials (gateway/panel) is a D-wave consumer of ContingentExportPublisher; downloads stay closed until the Files scan is clean.

## C3.1 deferred (2026-10-15)
- G1 identity: school_membership_reader, school_permission_reader, platform_moderation_reader handlers for Clubs (attendance admin fallback fails closed).
- G2 school: prescreen, sanction gate, teaching-sanction reader, approved-staff verification handlers → academy.vetting.* stay unavailable; ClubVettingProcessTest/ClubVettingConcurrencyTest pending:D2.1.
- G3 notifications: category_registry handler for academy.events.notifications_category; notifications ClubVettingRoutingTest pending:D2.1.
- G4 events: contingent.school_enrollment.closed delivery to academy (TransferClosureConsumerTest pending:D2.1); root tests/Arch ClubMembership/ClubVettingContracts + TableOwnershipRuleTest are cross-service (clubs+notifications+docs) → pending:D2.1.
- G5 files: K2 approval attachments, replacement and verification visibility for Clubs (academy.files.* unavailable).
- G6 deploy: COMMUNITY_ACADEMY_URL/_CREDENTIAL and academy.wire.credentials entry for caller community (production fails closed until set).

## C3.2 deferred (2026-10-15)
- Learning product (courses, tutoring sessions) is not built: behavior_status=skeleton_not_implemented. Course/session operations need contracts/learning ops before Marketplace course listings can publish (CourseReader port blocked).
- Tutoring consumer ports (identity.account_reader, commerce.entitlements, content library, ai tutor sessions) stay blocked until a learning use case exists.
- TutorSessionEconomyTest → tests/System in D2.1 (AiCore + Billing + Identity/Contingent chain).
- Tutor eval fixtures belong to AiCore (C4.2).

- C4.1-U6c (2026-10-15): SC-MARKET-002 cross-service walk (real school/Contingent TransferProcess, then commerce reads the paid purchase) has no home in module tests; commerce now proves only its side (no school-owned contract reaches mkt_*). Proposal: add it to the D-wave cross-service scenario suite.

- C4.1-U8 probe (2026-10-15): closing records postponed — 33 commerce tests still red (foreign SchoolOrg/AiCore seeders in Billing test support dominate). Split into U8a–U8d in units.md; C4.1 stays in_progress until they are moved or explicitly re-pointed with owner decision.

- C4.1-U8b-3: worker bootstrap is now copied 4× (SchoolOrg, Platform, Marketplace author-payout, Billing) — move one generic `ServiceWorker::boot()` into packages/testing (no owned names, W3-safe) and drop the copies; `base_path()` in module tests resolves to apps/<svc>, use `__DIR__`.
- C4.1-U8b-4: ChainReconciliation asserted class_exists(AiCore CreditSpendReport) — cross-service assertion dropped from Billing; the class is covered by its owner test modules/ai/AiCore/tests/Feature/Reconciliation/CreditSpendReportTest.php (verify at C4.2). Billing tests reuse Marketplace\Tests\Support\AuditTrail — move it to a commerce-shared tests/Support when a third module needs it.
- DONE (C4.1 tools unit): Edufy\Testing\ServiceWorker::boot() in packages/testing replaces the worker boot copies (Platform ×2, Identity, Marketplace, SchoolOrg/Billing worker-bootstrap).
- C4.1-U8c: Marketplace Inv97 case "marketplace models are in the government inv 80 list" moved to modules/government/Government/tests/Feature/Invariants/Inv80PerimeterTest.php (pending:D2.1, government-owned list; names as strings) — verify at D2.1. MarketplacePerimeterModelList (src) used base_path(modules/…) which breaks under apps/<svc>; now package-relative — scan other src for base_path("modules/…").
- C4.1 closed (U8d): open follow-ups — recheck CreditSpendReport coverage and the 7 commerce rows at C4.2; Inv80 marketplace case at D2.1; risky-test strictness may surface latent risky tests in other services at --full.
- C4.2-X1: AiPolicy::DEFAULTS copies platform catalog defaults (21 keys); drift guarded by tools/tests/static-arch/PolicyDefaultsDriftTest.php (owner decision 2026-10-15). Proposal kept: platform publishes a settings-defaults contract (contracts/platform/settings/defaults.json, generated from config/settings.php) so per-module *Policy fixtures read it instead of copies (drift risk; BillingPolicy too).

- C4.2-X2 gap: AiCore tests still hit `ai.commerce.entitlement_port.isAgentEnabled` marked pending:C4.1 although C4.1 is closed — the port's pending tag outlived its iteration. Proposal: the C-iteration close step fails if any capability reason still names the closed iteration (cheap grep in the close checklist).
- C4.2-X2b: ConsentExclusionReviewTest (pending:C4.2) and Social ConsentRevocationReviewTest (pending:C5.2) use Identity\Tests (another service) — exempt from ModuleTestDependencyTest only while pending; fix by a module-local privacy-review double when their rows are taken.
- C4.2-X2c: closed-iteration debt frozen at 244 consumer ports (B2.1 119 occ., B4.2 86, C4.1 32, B5.1 33, B3.1 10, B4.1 1, C3.1 1) that still throw pending:<closed iteration>. Proposal: re-point per consumer service to the open iteration that wires it (ai.commerce.* → C4.2, content.* → C4.3, moderation.* → C5.1, community.* → C5.2, school.* → owner decision since C1 consumers' iterations are closed), one batch per unit; the debt file only shrinks.
- C4.2-X2c: contracts-negatives "operation removed" cases array_pop'ed the last government op; C2.2 U4 appended government.visibility.check, so CI's contracts-negatives step has likely been red since 4f5fcfc3. Fixed (remove by id); gate negatives now run contracts-negatives.
- C4.2-X3: AiCoreServiceProvider extends ConsentService with ConsentCeilingRelay behind 'ai.identity.consent_ceiling', which is not in the ai service catalog, so every ConsentService resolution in the ai service fails closed (not_in_service_catalog). Proposal (C4.2 U-consent): replace the in-process relay with a listener on identity's consent-revoked event and drop the extend; tests bind InteractiveWorld via instance() meanwhile.
- C4.2-X3: AiCore TopicResolutionPort/SessionKnowledgePort/LibrarySegmentPort have no binding in the ai service (content adapters live only in content). Proposal: Unavailable adapters + a5_1 ports marked pending:C4.3 (content wiring), so they fail with a named capability instead of "not instantiable". DONE C4.2-PORTS (owner decision 2026-10-15).
- C4.2-U1: several AiCore migrations' down() still drop FKs that A3.1 removed (idt_knowledge_map.kb_topic_id fixed in U1; ai_task_payloads.student_id and others remain), so DatabaseMigrations tests and real rollbacks fail. Proposal: a db negative/check that runs `migrate:rollback` on a clean ai schema in the gate db step for changed modules, and fix the remaining down()s in one unit.
- C4.2-DB: done — C10 migrate:reset check in db-clean-install (verified red on content cnt_modules.age_rated_by and ai digest before fixes); AiCore down()s (ai_task_payloads.student_id, idt_knowledge_map.kb_topic_id) and ContentStudio cnt_modules.age_rated_by fixed.

## External inputs checked 2026-10-16 (continuation through C6.2)

- C5.2 U1: `git -c credential.interactive=false ls-remote https://github.com/axioma-studio/sockit.git HEAD` returned exit 128: `remote: Repository not found.` / `fatal: repository ... not found`. The private-packages manifest also records owner evidence from 2026-10-09 that SocKit does not yet exist; this conflicts with the later fetch/actual-API unit. Need the actual repository/package source and access, or an owner scope decision. No fake replacement, package implementation or acceptance is authorized by this finding. Independent C work continues.
- C4.2 live provider acceptance: LlmDriverManager registers only fake; a nonempty other driver throws `LLM driver [...] is not registered`. No concrete real LLM package/adapter or real Commerce/LLM sandbox input is pinned in the AI app. Need the intended existing provider/package API and sandbox/secret-store references. Local doubles remain consumer/isolation evidence only. No live call or sandbox PASS is claimed.

Owner response 2026-10-16: SocKit does not exist; real LLM/sandbox inputs do not exist either. Scope is complete migration to the new architecture, not implementation of absent products. These missing capabilities remain explicit unavailable/skeleton and unverified externally; they do not block independent architectural migration through C6.2 and do not become business PASS. No new provider/product is selected or built.

- C4.2 external CI prerequisite (2026-10-16): mirror run [38812964958](https://github.com/edufier/edufy/actions/runs/38812964958), HEAD f76b884e1f3238b3a2b3d83d8cbb715ae5234abd, failed before jobs ran (steps=[]). Annotation: recent account payments failed or spending limit must increase. Owner was asked to resolve Billing & plans; no workflow check was disabled, no run retried. C6.2 review still requires a green mirror ci-gate; independent C migration continues.

- C4.2 B2c-privacy-identity: native School-dependent privacy review now has a transport boundary. Identity has no implemented positive PlatformModerationReader (only an unused deny-by-default class existed). Its production binding stays named unavailable under the owner's migration-only scope; no platform role/provider or new service link is invented. This is missing platform behavior, not business acceptance; component fixtures cannot substitute for it.

- C4.2 legacy money recovery (owner question pending, 2026-10-16): `ReconcileCreditBijection` still performs `consume`/`adjustment` and can classify a captured run awaiting local finalization as an orphan because its task is not yet Completed. README §2 assigns money to Commerce; U4/U5 already persist reserve/capture/release recovery. For old tasks without durable intents, propose audit/operator disposition, or an explicitly authorized separate guarded Commerce repair command. No new automatic money-repair architecture is selected; this legacy path remains unavailable while independent migration proceeds.


## C4.2 — user principal across an existing owner-to-AI command (open, 2026-10-16)

Existing declared callers include School/Journal, Content and Moderation for
`ai.runs.request`; Journal also calls AI confirmation/rejection through consumer
ports. This is an existing service relationship, not a proposed new product.
`grok/wire.md` requires an owner-specific opaque actor credential (60s), fresh
Identity validation and owner object rights; a service bearer alone grants no
user/object permission. It also forbids forwarding the original Identity login
cookie to other owners.

Observed implementation: `Identity/Presentation/Internal/PrincipalHandlers.php`
`exchange` requires a current Identity session id/account supplied by the
Identity controller; `Application/Principals/ExchangeActorCredential.php` accepts
only an Identity-audience LoginSession. There is no implemented exchange from an
owner-audience actor credential to another owner audience. A School-owned command
therefore cannot obtain an AI-audience user credential from its incoming
School-audience credential through the existing contract. Forwarding the
Identity cookie, accepting payload actor_id as proof or accepting the wrong
audience would violate the fixed wire requirements.

Owner input needed: choose the approved principal propagation/delegation mechanism
for these already-declared nested owner commands (and deferred calls after the
60s credential expires). Candidate boundaries requiring explicit architecture
choice: a separately scoped owner credential supplied by the BFF, or a constrained
Identity delegation/exchange contract. Neither is selected or implemented here.
Native AI migration work continues independently. These user-principal HTTP paths
remain draft/unavailable until the decision; this is not a forward disposition
or a delivered API. README §2 requires recording architecture choices outside its
fixed list and continuing independent work, rather than inventing a protocol.

## Owner continuation decisions — 2026-10-16

- Full gate: `/workspace` was specific to the Grok bot. Owner authorizes a configurable host-local detached worktree; no privileged directory creation. Preserve copied `.private`, no live-worktree removal, serial checks and completed-result inspection. Config implementation follows the current transport unit.
- Mirror: owner will create it later. Exact-head external CI stays unverified; this is not independent review acceptance.
- Legacy credits: owner selected durable reserve/capture/release recovery; old no-intent discrepancies get audit and operator disposition only. No direct AI consume/adjustment repair. Scoped audit implemented f7fe4108; completion/release retirement verified by g0803382474728.
- Owner-to-AI user/deferred principal: owner explicitly leaves the question open. No delegation protocol or authorization shortcut is chosen. Continue independent wave C work.

## C4.2 — native crisis delivery receipt (owner approved, 2026-10-16)

Source inspection: notifications.intents.submit/status are ExternalIntentMachine;
SandboxExternalDeliveryProvider rejects submission and reports unknown status.
They do not prove native in-app delivery. RouteDomainEventListener has a crisis
route, but ResolveRecipients currently returns an empty list for that audience.
Notify does persist a native inbox Notification; InAppChannelDriver merely returns
the delivery key. There is no Notifications receipt event/API for AI in the current
contracts. These paths cannot justify parent_notified_at.

Owner-approved boundary (not implemented yet):
- Delivery means a committed native Notifications inbox row for each mandatory
  current parent recipient. It does not mean a parent read it, push/SMS/email
  arrived, or the external sandbox accepted anything.
- Notifications consumes the existing scoped aicore.crisis.detected E1 fact and
  resolves current authoritative Identity/School recipients; AI payload actor or
  recipient ids confer no authority. No transcript crosses this boundary.
- Notifications commits native inbox effects, durable deduplication and a new
  versioned E1 receipt in its own transaction. Receipt is bound to the original
  source event id, crisis id, school and confirmed parent recipient ids; channel
  is inapp, timestamp is the actual owner commit. Same event replay has one effect.
- AI consumes only that owner receipt, checks its own crisis/source binding and
  scope, and stamps parent_notified_at once. Queued/unknown/failed delivery,
  missing parent proof, unsupported scope, forged/mismatched or duplicate facts
  cannot advance the timestamp. Uncertainty remains durable; no false ACK.
- Native Identity/School recipient reads and existing Notifications inbox delivery
  are migrated by their owners. No new external notification provider is built.
- Owner choice: approve this native-inbox + E1 receipt meaning, or require an
  actual external-channel receipt (currently absent), or explicitly leave the
  new receipt protocol open. CONTINUE.md forbids choosing a new protocol outside
  fixed README section 2 without an owner decision. Independent C work continues.

Owner reply 2026-10-16: «Да: native inbox + E1 receipt (рекомендуется)». The boundary above is authorized. Implement it without treating native inbox persistence as human reading or external-channel delivery. The separate owner-to-AI user/deferred principal question remains open.
