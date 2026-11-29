# Спецификация 10 — BFF/Порталы, готовность школьной CRM, матрицы верификации (`E2E-01..24`, `S1..26`) и релизные гейты

Эта спецификация описывает финальный интеграционный слой (`apps/admin`, `apps/student`, `apps/public`), пакет готовности школьной CRM (включая связку 5 репозиториев Vaulter), полную матрицу приёмки (`E2E-01..24` и `S1..26`) и единый исполняемый скрипт финальной приёмки **`tools/tests/packs-int-acceptance.sh`**.

---

## 1. Активация `apps/admin` BFF (`P9.1`, `Audit A2 #12; B2 #37, #38, #39`)

### 1.1 Единая схема загрузки: `App\ → src/`, `App\Providers\AdminBffServiceProvider` и `edufy/wire` в `require` (`Audit B2 #37`)
Во всех спецификациях, карточках и манифестах (`Spec 10` и `P9.1`) принята **ЕДИНАЯ схема загрузки `apps/admin`**, совместимая со сканером `tools/bin/isolation`:
1. **`apps/admin/composer.json` + `apps/admin/composer.lock` (`Audit B3 #28`):**
   - Production PSR-4: **`"autoload": {"psr-4": {"App\\": "src/"}}`** (НЕ `app/`!).
   - Перенести **`"edufy/wire": "dev-main"`** из `require-dev` в production **`require`** (вместе с `edufy/kernel`, `edufy/runtime`, `axiomasoft/packman-panels` и транзитивно требуемым **`axiomasoft/packman-schema`**, A2 #12).
   - Обновить `composer.lock` явным целевым обновлением новых пакетов (**НИКОГДА `composer update --lock`**!):
     ```bash
     COMPOSER_MIRROR_PATH_REPOS=1 composer --working-dir=apps/admin update \
       edufy/wire axiomasoft/packman-panels axiomasoft/packman-schema \
       --with-all-dependencies --no-interaction
     composer --working-dir=apps/admin install --no-interaction --no-dev
     ```
2. **`apps/admin/service.json` и `bootstrap/providers.php`:**
   - Остаётся schema-less BFF (`kind: "bff"`, `db.schema: null`, `modules: []`).
   - Единый провайдер: **`"app_providers": ["App\\Providers\\AdminBffServiceProvider"]`** (файл `apps/admin/src/Providers/AdminBffServiceProvider.php`), синхронизированный в `apps/admin/bootstrap/providers.php` штатным генератором `tools/bin/new-service`.
   - Заполнить полный список `consumes.http` всеми owner-операциями из §1.3.
3. **Гейт `P9.1`:** boot `apps/admin` под `composer install --no-dev` + `php tools/bin/isolation admin --out=...` с проверкой:
   ```bash
   jq -e '.phpstan != null and .phpstan.scanned_php_files > 0 and .phpstan.errors == 0' "${OUT_DIR}/isolation/admin.json"
   ```

### 1.2 Per-Owner Single-Audience Staff Exchange (`identity.principals.exchange`, `Audit B2 #39; Audit B3 #22; Audit B4 #13, #14`)
`Identity\Presentation\Internal\PrincipalHandlers::exchange()` (`PrincipalHandlers.php:37`) принимает **ОДНУ строковую аудиторию** `payload.audience` (а НЕ массив audiences!) и возвращает один audience-bound credential. По схеме `contracts/identity/http/v1/principals.exchange.request.schema.json:38` (`dependentRequired`) передача `school_id` **ОБЯЗАТЕЛЬНО требует непустой массив `permissions`** (12 канонических permissions семейства `app.admin.*` по паттерну `^app\.[a-z0-9_]+(?:\.[a-z0-9_]+)*$`, без литерального `*`, реально выданных в `modules/school/SchoolOrg/src/Infrastructure/Authorization/{DirectorRole,SchoolAdminRole,MethodistRole,SecretaryRole}.php` в `P9.1`: `app.admin.billing.read`, `app.admin.billing.manage`, `app.admin.tariffs.read`, `app.admin.tariffs.manage`, `app.admin.ai.read`, `app.admin.ai.reconcile`, `app.admin.documents.read`, `app.admin.documents.manage`, `app.admin.storefront.manage`, `app.admin.moderation.manage`, `app.admin.crm.read`, `app.admin.crm.manage`).
В `P9.1` (Write Set `modules/identity/Identity/` включает `ExchangeActorCredential.php`, `ValidateActorCredential.php`, `SchoolCredentialPolicy.php` + Write Set `modules/school/SchoolOrg/` включает `{DirectorRole,SchoolAdminRole,MethodistRole,SecretaryRole}.php` + тесты) реализуется явная политика делегирования школьных staff-прав для 6 allowlist-аудиторий (`'school'`, `'commerce'`, `'files'`, `'ai'`, `'moderation'`, `'community'`), сохраняющая строгую cross-audience `403` изоляцию и обратную совместимость `principals.validate.response.schema.json` (`credential_type: 'school_source'`).
Поэтому `apps/admin` (`StaffIdentityRelay`) реализует точный протокол:
1. `GET /identity/csrf` + `POST /identity/login` → получение защищённой cookie `identity_session` (`Secure`, `HttpOnly`, `SameSite=lax`, `Path=/`).
2. **Отдельный per-downstream-owner обмен:** для каждого целевого owner-сервиса (`'commerce'`, `'files'`, `'community'`, `'moderation'`, `'ai'`, `'school'`, `'government'`) выполняется отдельный вызов `identity.principals.exchange`:
   - при school-scoped вызове (`school_id !== null`): `payload: {audience: '<single_owner>', school_id: '<uuid>', permissions: ['app.admin.<domain_perm>']}` (обязательно с точными permissions из 12-элементного каталога `SchoolOrg`, удовлетворяющими `dependentRequired` и `^app\.[a-z0-9_]+(?:\.[a-z0-9_]+)*$`, при **`scope: {type: 'school', owner: 'identity', id: $schoolId, purpose: 'principals.exchange'}`** — обязательный `purpose` по `scope.schema.json:6` и `PrincipalHandlers.php:47-50`!);
   - при platform/ministry-scoped вызове (`school_id === null`): `payload: {audience: '<single_owner>'}` при `scope: {type: 'platform', owner: 'identity', id: null, purpose: 'principals.exchange'}`.
   - Полученный credential кэшируется в рамках короткого TTL с ключом `(session_id, audience, school_id, permissions)` и передаётся ТОЛЬКО соответствующему owner-сервису в `CallContext::$actorCredential`.
3. Каждый owner-сервис вызывает `identity.principals.validate` со своим именем сервиса в `payload.audience` и **независимо проверяет resource scope**:
   - `platform_admin`: `identity.global_grants.evaluate` (`platform.*`);
   - `ministry_official`: строго своя юрисдикция (`government.jurisdictions.read`, агрегаты без PII `S23`);
   - `school_director` / `school_admin`: строго свой `school_id` (`school.actor_context.resolve`).
4. **Обязательные негативные тесты `P9.1`:** (а) подстановка credential другого owner (например, токен с `audience='commerce'` отправленный в `files` или `ai`) → `403 Forbidden`; (б) запрос с `school_id` без `permissions` → отказ по схеме; (в) неразрешённый audience в delegated exchange → `403`; (г) директор школы А на данные школы Б → `403`; (д) чиновник министерства А на школу министерства Б → `403`; (е) повторный запрос сразу после отзыва полномочий → `403`!

### 1.3 Полная таблица Route → Owner → Operation ID → Scope → Permission → Producer Task (`Audit B2 #38`)
Ни один маршрут `/admin-api/v1/*` не существует без реального зарегистрированного производителя в `contracts/<owner>/http/v1/operations.json`:

| Маршрут `/admin-api/v1/*` | Владелец (owner) | Точный Operation ID (`contracts/<owner>/http/v1/`) | Scope (`type`) | Минимальная роль / permission | Задача-производитель | Форма ответа (`data.result`) |
|---|---|---|---|---|---|---|
| `GET/PUT /billing/profiles` | **`commerce`** | `commerce.billing_profiles.read`, `commerce.billing_profiles.upsert` | `school` / `ministry` / `platform` | `school_finance_admin`, `ministry_finance_officer`, `platform_finance_admin` | `P1.3` | `{profile, legal_entity, verification_status}` |
| `GET /billing/{invoices,acts}` | **`commerce`**, **`files`** | `commerce.documents.list`, `files.documents.issue_read_grant`, `files.documents.verify_integrity` | `school` / `ministry` / `platform` | `school_director`, `ministry_official`, `platform_admin` | `P6.1`, `P3.4` | `{items[], next_cursor}` / `{stream_url, expires_at}` |
| `GET/POST /billing/{payments,reconciliations}` | **`commerce`** | `commerce.ledger.read`, `commerce.payments.reconcile` | `school` / `ministry` / `platform` | `school_director` (read), `platform_finance_admin` (reconcile) | существующий + `P6.1` | `{entries[]}` / `{payment_operation_ref, outcome}` |
| `GET/POST /tariffs/{plans,assignments}` | **`commerce`** | `commerce.tariffs.manage`, `commerce.entitlements.check_many` | `platform` / `school` / `ministry` | `platform_admin` (write), staff (read) | `P6.1` | `{plan_version, assignment}` / `{features, wallets}` |
| `POST /tariffs/{delegations,sublimits}` | **`commerce`** | `commerce.quota.delegations.{assign,sublimit,transfer}` | `ministry` / `school` | `ministry_official` (свои школы), `school_director` (внутришкольные) | `P6.2` | `{binding_id, sublimit_minor, calendar_period}` |
| `GET/POST /tariffs/{overage-consents,credit-policies}` | **`commerce`** | `commerce.overage_consents.manage`, `commerce.credit_policies.manage` | `school` / `ministry` / `platform` | `school_director`, `ministry_official`, `platform_admin` | `P6.1` | `{consent_id, cap_minor, overage_ux_mode}` / `{binding_id}` |
| `GET/POST /controllm/rate-cards` | **`ai`** | **`ai.controllm.rate_cards.list`**, **`ai.controllm.rate_cards.upsert`** | `platform` | staff (list), `platform_admin` (upsert) | **`P6.3`** | `{items[], next_cursor}` / `{rate_card_slug, version, digest, signature}` |
| `GET /controllm/spend-analytics` | **`ai`** | `ai.controllm.spend.read` | `ministry` / `school` / `platform` | `ministry_official` (без PII `S23`), `school_director`, `platform_admin` | `P6.3` | `{aggregates[], total_credits_minor}` |
| `GET/POST /ai/reconciliations` *(и `/controllm/reconciliations`)* | **`ai`** | **`ai.controllm.reconciliations.list`**, **`ai.controllm.reconciliations.resolve`** *(НЕ `ai.runs.read`!, Audit B3 #21)* | `school` / `platform` | `school_director` (свои сверки), `platform_admin` (resolve) | **`P6.3`** | `{items[], next_cursor}` / `{record_id, state, resolved_at}` |
| `GET/POST /commerz/{stores,school-portal,catalog,orders}` | **`commerce`** | `commerce.storefront.{catalog,cart,checkout,orders}` | `school` / `platform` | `school_director` (свой портал `S15`), `platform_admin` | `P7.3` | `{items[]}` / `{order_id, action_url}` |
| `POST /commerz/b2b-quotes` | **`commerce`** | `commerce.b2b.quotes.{request,approve,convert}` | `school` / `ministry` | `school_director` (request), `ministry_official` (approve/convert) | `P7.3` | `{quote_id, status, invoice_ref?}` |
| `GET/POST /vault/{nodes,store,legal-holds,read-grant,verify,crm-folder}` | **`files`** | **Все 6 операций Files:** `files.drive.nodes.list`, `files.documents.store_immutable`, `files.documents.issue_read_grant`, `files.documents.apply_legal_hold`, `files.documents.verify_integrity`, `files.crm_vault.ensure_folder` | `school` / `ministry` / `platform` | `school_director` (свой `crm_school_vault` `S4`), `ministry_official`, `platform_admin` | **`P3.4`** | `{items[], next_cursor}` / `{node_id, revision_id, blob_ref}` / `{stream_url, expires_at}` / `{verified, sha256}` |
| `GET/POST /community/{posts,visibility}` + `/realtime/auth` | **`community`** | `community.public_posts.read`, `community.visibility.check`, `community.realtime.authorize_channel` | `school` / `platform` | `school_director`, `platform_admin` | существующий + `P8.2` | `{posts[]}` / `{auth, channel_data?}` |
| `GET/POST /community/moderation-queue` | **`moderation`** (НЕ `community`!) | **`moderation.queue.list`**, **`moderation.queue.resolve`**, `moderation.case_status.read`, `moderation.prescreen.status`, `moderation.prescreen_gate.resolve_held`, `moderation.verdicts.revoke` | `school` / `platform` | `school_director` (свои кейсы), `platform_admin` | **`P9.1`** (Write Set `Moderation`) + существующие | `{items[], next_cursor}` / `{case_id, verdict, resolved_at}` |

---

## 2. Активация `apps/student` и `apps/public` (`Showcase`) BFF (`P9.2`, `Audit B2 #40, #41`)

### 2.1 Production `edufy/wire` в `apps/student` и ЕДИНАЯ карта 4 relay-портов (`Audit B2 #40`)
- **Обязательное изменение зависимостей `apps/student` (`Audit B3 #28`):** в `apps/student/composer.json` перенести **`"edufy/wire": "dev-main"`** из `require-dev` в production **`require`**, обновить `apps/student/composer.lock` явным целевым обновлением (`COMPOSER_MIRROR_PATH_REPOS=1 composer --working-dir=apps/student update edufy/wire --with-all-dependencies --no-interaction && composer --working-dir=apps/student install --no-interaction --no-dev`, НИКОГДА `update --lock`!) и обновить шаблон `tools/bin/new-service`!
- **ЕДИНАЯ таблица «порт → метод → owner → точная Wire-операция → запрос/ответ»** (идентична в `Spec 10` и `P9.2`; **КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО** использовать `ai.runs.decide` [схема `{task_id, decision: confirm|reject|cancel, actor_id, reason}`] для playout/interrupt голоса или assisted-process действий!):

| Relay-порт (`App\Workspace\*`) | Точные методы PHP-интерфейса | Owner | Реальные Wire-операции (`contracts/<owner>/http/v1/`) | Audience / Scope | Семантика запроса / ответа |
|---|---|---|---|---|---|
| **`StudentWorkspaceRelayPort`** | `readContext` | `school`, `commerce` | `school.actor_context.resolve`, `school.structure.read`, `commerce.entitlements.check_many` | `school`, `commerce` · `school:{id}` | Активные школы/роли, структура и флаги/кошельки |
| | `discoverSessions`, `readSession`, `reconcile` | **`ai`** | `ai.learning_sessions.list`, `ai.learning_sessions.read`, `ai.learning_sessions.reconcile`, `ai.agents.read` | `ai` · `school:{id}` | Пагинированные сессии обучения и сверка статуса операции |
| | `startSession`, `updateContext`, `continueTerminalSession` | **`ai`** | `ai.learning_sessions.create`, `ai.learning_sessions.update_context`, `ai.learning_sessions.continue` | `ai` · `school:{id}` | Создание/обновление контекста (с `expected_revision`) и продолжение терминальной сессии |
| | `requestHandoff`, `readHandoffStatus` | **`ai`** | `ai.learning_sessions.handoff`, `ai.learning_sessions.handoff_status` | `ai` · `school:{id}` | Передача учителю/куратору и статус handoff по `operation_id` |
| **`StudentTextJourneyRelayPort`** | `submitTurn`, `continueRuntimeSession` | **`ai`** | `ai.runs.request` (с опциональным `service_context`!, Audit B3 #23; Audit B4 #15), `ai.turns.continue` | `ai` · `school:{id}` или `home_homework` | 100% валидный закрытый `AgentRunRequest` для зарегистрированного в `P6.3` `AgentCode::StudentTutorTurn`: `{request: {agent_code: 'student_tutor_turn', school_id: $schoolId, service_context: $serviceContext, external_session_id: $sessionId, initiated_by: $actorId, input: {session_id: $sessionId, message_text: $text, turn_sequence: $seq, selection_revision: $rev, body_digest: $digest}}}` / продолжение runtime |
| | `readTurnHistory`, `readTurnStatus` | **`ai`**, `community` | `ai.turns.list`, `ai.turns.status`, `ai.chat_transcript.authority`, `community.visibility.check` | `ai`, `community` · `school:{id}` | История ходов (`after_turn`), статус хода и видимость вложений |
| **`StudentVoiceContinuityRelayPort`** | `submitVoiceUtterance` | **`ai`** | `ai.voice.utterance` (вызывает `LoqumVoiceSessionDriver` + `InteractiveConsentGate` + `service_context`) | `ai` · `school:{id}` или `home_homework` | Подача реплики с привязкой к сессии, `operation_id` и биллингу `audio_input_ms`/`audio_output_ms` |
| | `reportPlayoutOrInterrupt` | **`ai`** | **`ai.voice.playout`** *(выделенная операция владельца `ai`, НЕ `ai.runs.decide`!)* | `ai` · `school:{id}` | Свидетельство проигрывания/прерывания (`played_ms`, `interrupted_at_ms`, `utterance_id`) |
| | `revokeVoiceContinuity` | `identity`, **`ai`** | `identity.consent.revoke`, **`ai.voice.revoke`** *(НЕ `ai.runs.decide`!)* | `identity`, `ai` · `student:{id}` | Отзыв голосового согласия и терминальная остановка голосовой сессии |
| | `readVoiceTranscriptProjection` | **`ai`** | **`ai.voice.transcript`**, `ai.artifacts.visibility` | `ai` · `school:{id}` | Консервативная проекция транскрипта с проверкой видимости артефактов |
| **`StudentAssistedProcessRelayPort`** | `readAssistedProcessView` | **`school`** | **`school.assisted_processes.read`**, `school.actor_context.resolve`, `school.parent_visibility.check` | `school` · `school:{id}` | Проекция процесса/предложений в пределах `process_kind` и `fact_revision` |
| | `confirmAssistedProcessAction`, `reconcileAssistedProcessAction` | **`school`** | **`school.assisted_processes.act`**, **`school.assisted_processes.action_status`** *(владелец `school`, НЕ `ai.runs.decide`!)* | `school` · `school:{id}` | Идемпотентное подтверждение действия по `operation_id` и сверка результата |

*(Новые owner-операции `ai.learning_sessions.*`, `ai.turns.*`, `ai.voice.*` входят в Write Set `AiCore`, а `school.assisted_processes.*` — в Write Set `SchoolOrg` в рамках `P9.2`, с контрактами в `contracts/{ai,school}/http/v1/operations.json` и отдельной single-audience проверкой через `identity.principals.exchange`!)*

### 2.2 Аддитивное расширение `ai.runs.request`, единая схема двух кошельков и WS-авторизация (`Audit B2 #41`)
1. **`contracts/ai/http/v1/runs.request.request.schema.json`:** аддитивно добавляется опциональное поле `payload.request.service_context` (`enum: ["school_lesson", "home_homework", "tutor_workspace"]`, дефолт `"school_lesson"`). `AiCore` на стороне владельца **обязательно проверяет право актора** выбрать `home_homework` (подтверждённая связь `identity.guardianship.read`) или `tutor_workspace` (активный профиль репетитора) — произвольная подмена `service_context` отвергается с `403` (`S22`)!
2. **`GET /student-api/v1/entitlements`:** вызывает `commerce.entitlements.check_many` (`include_wallets: true`, `service_contexts: ['school_lesson', 'home_homework']`) + `commerce.credit_accounts.resolve`, возвращая флаги, `evaluated_attributes` и **единую схему остатков двух кошельков** (`wallets.school_lesson` и `wallets.home_homework`, строго по [commerce_admin_and_entitlements_operations.json](../examples/contracts/commerce_admin_and_entitlements_operations.json)):
   - `unit: "credit"`, `scale: 4`,
   - `available_credits_minor`, `reserved_credits_minor`, `included_remaining_minor`, `topup_remaining_minor`, `overage_ux_mode`.
   Обязательный тест: одновременная проверка двух контекстов с открытой резервацией в `school_lesson` (`reserved_credits_minor > 0`) и `reserved_credits_minor === "0"` в `home_homework`!
3. **`GET/POST /student-api/v1/store/{catalog,cart,checkout,orders}`:** проксирует в `apps/commerce` (`Commerz` + `BilliumPaymentGateway` `actionUrl`).
4. **`POST /student-api/v1/realtime/auth`:** проксирует `socket_id` + `channel_name` в **`community.realtime.authorize_channel`** (подписание остаётся строго внутри `apps/community`!).

### 2.3 `apps/public` (`Showcase`) — точный путь и витрина школы
- Точный путь контроллера: **`modules/public/Showcase/src/Http/Controllers/PublicSiteController.php`**.
- `PublicSiteController::show(string $slug)`:
  1. Подтягивает публичные новости через `community.public_posts.read` (`PublicPostsHandlers` с пересечением `PostMeta` + `publicPostRefs` + `Posts::readMany()`).
  2. При активном `platform.school_portal` и записи `mkt_school_portals` отображает витрину `Commerz` (`commerce.storefront.catalog` строго по `channel_id` этой школы, с мягкой деградацией 200 при недоступности `commerce`).

---

## 3. Пакет готовности школьной CRM и 5-репозиторный контур Vaulter (`P9.3`, `Audit B2 #42`)

### 3.1 Единая durable-сага `ApproveRequest → ActivateRequest → Files (crm_school_vault) → SchoolOrg → Marketplace/Billium` (`Audit B2 #42`)
Устраняются ВСЕ противоречия между триггером, производителем события, уникальным ключом и именем профиля Vaulter:
1. **Единый триггер и durable-таблица саги в `public_portal` (`Showcase`):**
   - В транзакции фактического approval-перехода **`Showcase\Application\Enrollment\ApproveRequest`** (`pub_enrollment_requests.status → Approved`) атомарно создаётся запись в **`shw_enrollment_order_sagas`** `(enrollment_request_id UUID UNIQUE, activation_operation_id UUID NOT NULL, folder_operation_id UUID NOT NULL, order_operation_id UUID NOT NULL, invoice_operation_id UUID NOT NULL, vault_folder_node_id UUID NULL, status VARCHAR(24))` с предзаполненными детерминированными UUID для КАЖДОГО внешнего шага, после чего инициируется **`ActivateRequest`**!
2. **Шаг 1 — Идемпотентная папка CRM в профиле `crm_school_vault`:**
   - **ЕДИНОЕ имя профиля Vaulter во всех спецификациях, каталогах и тестах — `crm_school_vault`** (НИКОГДА `school_crm_vault`!).
   - `Showcase\Application\Crm\EnrollmentVaultSynchronizer` (через чистый application-порт `Showcase\Application\Ports\Files\CrmVaultPort` — 0 импортов `Infrastructure`, Deptrac чист!) вне SQL-транзакции вызывает `files.crm_vault.ensure_folder` с **`drive_profile: 'crm_school_vault'`** (НЕ `profile`!, Audit B3 #24, по `crm-vault.ensure-folder.request.schema.json:1496`), `owner_ref: 'school_crm:'.$schoolId`, `folder_path: '/leads/'.$requestId`, `properties: [...]` и сохранённым `folder_operation_id` (фиксирует `vault_folder_node_id` в `shw_enrollment_order_sagas`).
3. **Шаг 2 — Идемпотентная активация в `SchoolOrg`:**
   - `ActivateRequest` (вне TX) вызывает `school.enrollment.activate` со стабильным `activation_operation_id` из `shw_enrollment_order_sagas` (никогда не генерируя новый `CallContext::uuid()` на retry!).
   - `SchoolOrg` создаёт/привязывает `org_process_instances` к `/processes/{processInstanceId}` в `crm_school_vault` через `SchoolOrg\Application\Ports\Files\SchoolCrmVaultPort`.
4. **Шаг 3 — ЕДИНЫЙ производитель события **`Showcase`** → **`showcase.enrollment.activated`** (v1) → `Marketplace`:**
   - В транзакции `finalizeActivation` **`Showcase`** записывает в `carrier_outbox` каноническое событие **`showcase.enrollment.activated`** (v1, `contracts/public/events/showcase.enrollment.activated/v1.schema.json`: `enrollment_request_id`, `enrollment_id`, `school_id`, `student_id`, `vault_folder_node_id`, `order_operation_id`, `invoice_operation_id`, `paid_service_ref`).
   - **`Marketplace\Application\Crm\CreateDraftOrderFromEnrollment`** потребляет **`showcase.enrollment.activated`** и фиксирует заказ в **`mkt_crm_enrollment_orders`** с уникальным ограничением **`UNIQUE (enrollment_request_id)`**, передавая детерминированные `order_operation_id` (для `Commerz` draft-заказа) и `invoice_operation_id` (для счёта `Billium` через `CrmInvoicePort` / `Billing\Contracts\*`)!
   - **Обязательный тест сбоев `P9.3`:** помимо отказа каждого владельца (`files` 503, `school` 503, `commerce` 503) обязательно тестируется **падение ПОСЛЕ создания счёта в `Billium`, но ДО локальной отметки в `mkt_crm_enrollment_orders`** — повторная доставка по тем же `order_operation_id`/`invoice_operation_id` оставляет ровно **1** папку, **1** зачисление, **1** заказ и **1** счёт!
5. **Безопасность файлов и сохранение `files_k2`:** знание UUID папки `/leads/{request_id}` **не даёт права скачать вложенный файл** — вложенные школьные документы проходят штатный путь K2 (`files.commit_binding_v1` / `att_bindings`), `ClamAvContentScanner` (`clean`) и независимый file-level ACL (`files.documents.issue_read_grant` / `files.downloads.authorize`), проверяется живым тестом чтения вложения через K2!
6. **Контур 5 репозиториев Vaulter:** в **`P9.3` и `P9.4`** (после готовности `P6.1`/`P6.3` и всех 4 сателлитных процессов `P3.5`) выполняются сквозные live-сценарии `E2E-21..24` и `S25..26` в `crm_school_vault` (`vaulter-editor-pro`, `vaulter-sheets`, `vaulter-collaboration`, `vaulter-ai` через live `AiCore` + live `Commerce` `check_many`).

---

## 4. Сквозная матрица приёмки (`E2E-01 .. E2E-24`)

| ID | Сценарий | Проверяемая связка | Ожидаемый результат |
|---|---|---|---|
| **E2E-01** | Годовой бюджет Министерства → 12 месячных грантов → делегирование 2 госшколам с разными месячными сублимитами | `Government` + `Tariffler` | Школа 1 и Школа 2 сжигают общий пул в пределах сублимитов; министерство видит агрегаты без PII |
| **E2E-02** | Перевод госшколы в другое министерство (`gov.school.jurisdiction_changed`) + out-of-order событие | `Government` + `Tariffler` (`AuthorityHeads`) | Старая делегация отозвана (`authority_revoked`), устаревшая ревизия игнорируется |
| **E2E-03** | Госшкола (`delegated_plus_topup`): исчерпание сублимита министерства → spillover на `pool:school:topup` (`rank=2`) | `Commerz` + `Tariffler` (PR-3) + `ControLLM` + `AiCore` | Атомарное резервирование across `rank=1+2`; возврат остатка в обратном порядке по `trf_reservation_parts` |
| **E2E-04** | Госшкола (`delegated_plus_topup`): overage → подписанный `ai.usage.window_closed` → `BillableRelay` → Счёт + Акт (НДС 22% / 2026) → PDF в `Vaulter` (402-ФЗ ст. 29 hold до `(reportingYear+5+1)-01-01T00:00:00Z`) | `AiCore` + `ControLLM` + `Tariffler` + `Billium` + `Vaulter` | `UsageFactV2(unit='credit')` → `СЧ-`/`АКТ-` с КБК/ЕКС/Л/С; PDF в `billing_legal_docs`, защищён `NodeDeletionGuard` |
| **E2E-05** | Частная школа (`private + self_pay`): полная самооплата + каскадный сублимит Класс → Ученик (дневной, IANA TZ) | `SchoolOrg` + `Tariffler` (PR-4+PR-5) + `Billium` | `FundingMode::SelfPay` отсекает делегацию; сброс сублимита по IANA TZ школы |
| **E2E-06** | Родитель (`home_homework`) vs Школа (`school_lesson`): GPT + Gemini + Loqum voice → универсальные кредиты | `Identity` + `Tariffler` + `AiCore` (`LlmDriverManager`+`VoiceDriverManager`) + `ControLLM` | Полная изоляция пулов; все модальности конвертируются в `credit` scale 4 без `float` |
| **E2E-07** | Частный репетитор: инструментальный тариф + продажа курса (`edufy.listing`) и пакета занятий `edufy.tutor_pack` | `Commerz` + `Marketplace` + `Billium` + `Tariffler` (`tutor.seconds@v1`) | Чек 54-ФЗ, `commission + net === gross` в `mkt_author_ledger`, грант `tutor.seconds@v1` активен |
| **E2E-08** | Мульти-продавцовая корзина (пакет ИИ платформы + курс репетитора + мерч школы) | `Commerz` (`MultiOrderPlacementCoordinator` + `cart_placements`) + `Billium` | 1 платёж (`order_group`) → 1 `cmz_order_groups` + 3 `cmz_orders` + line-attributed налоги/скидки и durable allocations |
| **E2E-09** | Школьный портал (`Showcase` + `Commerz` + `SocKit` + `Vaulter`) | `Public` + `Commerz` + `SocKit` + `Vaulter` | `PublicPostsHandlers` (с пересечением `PostMeta` + `Posts::readMany`) + изолированная витрина школы |
| **E2E-10** | B2B/B2G закупка: `QuoteRequest` → `ApprovalFlow` → `BilliumB2bInvoiceGateway` → подтверждение выписки (`commerce.payments.reconcile`) | `Commerz B2b` + `Billium` (`BankTransferPaymentDriver`) + `Tariffler` | После подтверждения выписки заказ оплачен и активирует годовой `GrantSchedule` |
| **E2E-11** | Hard-stop + `budget_preview` + 11-модальный `OutputClampingCalculator::clamp()` (остаток `0.25` кредита, `overage = 0`) | `ControLLM` + `AiCore` + `Tariffler` | `budget_preview` → зажатый `upper_bounds` (с совместным output+reasoning cap) → успешный `reserve_v2`; при нехватке на input — отказ без egress |
| **E2E-12** | `authorize_dispatch` (`WireResult::$replayed` + локальный CAS) → падение воркера ИИ (`unknown`) → поздняя верифицированная квитанция с overdraft | `AiCore` + `ControLLM` + `Tariffler` (`DispatchReservation`) | Replay `authorize_dispatch` не запускает повторный egress (`$result->replayed === true` → reconciliation); поздняя квитанция закрывает `reconciled_overdraft` ровно 1 раз |
| **E2E-13** | `unknown` платёж в `YooKassaPaymentDriver` + восстановление через `CallbackCustody` / `inventory` / `AbsenceCertificate` (canonical JSON v1 HMAC) | `Billium::Execution` + `Commerz` (`BilliumPaymentGateway::find`) | Таймаут не освобождает capacity; 404/`canceled` не дают `AbsenceCertificate`; вебхук аллоцирует ровно 1 раз |
| **E2E-14** | Пред-PSP блокировка возврата пакета ИИ-кредитов (`RefundPreAuthorizationCoordinator` → `PaymentGateway::refund` → `sales.refund_succeeded`): (а) 0/500, (б) 100/500 (pro-rata 400/500), (в) активный hold, (г) PSP `unknown` удерживает заморозку | `Commerz` + `Billium` + `Tariffler` | Блокировка и заморозка 400/500 происходят ДО вызова PSP; конкурентный spend не уводит в минус; `unknown` сохраняет заморозку; `sales.refund_succeeded` финализирует `CreditNote` + 54-ФЗ + `voidGrant` ровно 1 раз |
| **E2E-15** | Чат `Chatom` + `laravel/reverb`: `edufy.file-ref`, `messenger.hide`, `platform.subject_erasure.authorize` + `ChatomSubjectErasureOrchestrator`, durable push `Notifications → Community` (`DefaultChannelNamer`) | `Platform` + `Messenger` + `Chatom` + `Reverb` + `Files`/`Vaulter` + `Notifications` + `Billing` | Бинарник в Vaulter; скрытие и стирание с hold (`held` / `ErasurePortResult`) работают; sweeper + pre-ACK multi-recipient publish intent доставляют push в WS даже после падения |
| **E2E-16** | `SocKit` пост → прескрининг `Moderation` → `posts.published` → `Messenger\Contracts\Bridge\BridgeEventIngestor::ingest()` (UUIDv7) + обсуждение в `chatom-forum` | `Social` + `SocKit` + `Moderation` + `Messenger` + `Chatom Forum` | Прескрининг держит/пропускает; 36-char UUIDv7 записан в `msg_bridge_events`; при отзыве видимости поста комментарии скрыты |
| **E2E-17** | CRM-сага: `ApproveRequest` → `shw_enrollment_order_sagas` → `crm_school_vault` → `ActivateRequest` → `showcase.enrollment.activated` → `mkt_crm_enrollment_orders (UNIQUE enrollment_request_id)` | `Public` + `Files`/`Vaulter` + `SchoolOrg` + `Commerz` + `Billium` | Повтор любого шага и падение после создания счёта до локальной отметки оставляют ровно 1 папку/заказ/счёт; вложения проверяют K2 + ACL |
| **E2E-18** | Совместимость `ControLLM` с `Agelto` на реальных фикстурах (`PricingSnapshot` с `units: microcurrency_per_million_tokens`, `ProviderUsage`, `AgentHubReceiptPolicy` `BilledError`) | `ControLLM` | 100% побитовое совпадение `upperBound`, `actualCost` (`NUMERIC(30,8)`), zero-usage confirmed receipt, `overdraft` и `unknown` |
| **E2E-19** | 8-волновой cutover `bil_credit_accounts` (default=`legacy`, `FOR UPDATE`, `×10000`, `reserved+expired`) → `Tariffler` + полный ledger rollback с атомарной заморозкой грантов | `Billing` + `Tariffler` | 0 расхождений в shadow, 0 потери баланса, N-1 in-flight резервации завершены по `bil_reservation_routing.financial_owner`, rollback учитывает покупки/истечения/списания/возвраты/переводы точно до `0.0001` |
| **E2E-20** | Сквозной прогон `Admin BFF` (`src/`, `AdminBffServiceProvider`, `--no-dev`, per-owner single-audience exchange) + `Student BFF` (все 4 релея, `edufy/wire` в `require`) + `Public BFF` | Все 14 сервисов | Staff per-owner exchange/validate + owner scope checks + WS auth через `community.realtime.authorize_channel` |
| **E2E-21** | **Vaulter Editor-Pro:** DOCX redline/comment на договоре в `crm_school_vault` (локальный CLI внутри `files` exchange worker) → новая ревизия Vaulter → экспорт PDF под 402-ФЗ legal hold | `vaulter` + `vaulter-editor-pro` + `Files` | Ревизии и tracked changes сохраняются в CAS; финальный PDF защищён `NodeDeletionGuard` (`423 Locked`) |
| **E2E-22** | **Vaulter Sheets:** расчёт школьного бюджета/квот с формулами (`@vaulter/sheets-runtime` + `@vaulter/sheets-realtime` `univer-sheets`) и защитой экспорта от CSV formula injection | `vaulter` + `vaulter-sheets` + `Files` | Серверный пересчёт совпадает с клиентом; ячейки `=CMD()`, `+1+1`, `-1+1`, `@SUM` безопасно экранируются в CSV |
| **E2E-23** | **Vaulter Collaboration (Hocuspocus):** совместное редактирование + мгновенный отзыв доступа (`contingent.school_enrollment.closed` / ACL revoke) посреди сессии | `vaulter` + `vaulter-collaboration` + `Files` + `SchoolOrg` | Активное WS-соединение немедленно разрывается при отзыве ACL; последующие Yjs-дельты отклонённого клиента отвергаются |
| **E2E-24** | **Vaulter AI (LIVE в `P9.3`/`P9.4`):** ассистент документов в `crm_school_vault` через live `AiCore` (`ControLLM`) + live `Commerce` (`check_many` + `reserve_v2` → `authorize_dispatch` → `capture_v2`) | `vaulter-ai` + `AiCore` + `ControLLM` + `Tariffler` + `Commerce` | Списание идёт строго с пула тенанта документа; при 0 кредитов/отключённом тарифе вызов блокируется до egress |

---

## 5. Матрица негативных тестов безопасности и инвариантов (`S1 .. S26`)

| ID | Угроза / Инвариант | Проверяемое поведение (ОБЯЗАТЕЛЬНЫЙ тест) |
|---|---|---|
| **S1** | Использование `tenant-postgres` или `laravel-pg-database` | `axiomasoft/tenant-postgres` отсутствует во всех `composer.json`/`composer.lock` и `config('tenant.facilities.database') === false` |
| **S2** | Poison-on-restore-failure в `TenantRuntime` | Исключение в `restore()` переводит `SafeTenantRuntime` в `RuntimePoisoned` и блокирует следующий запрос в процессе |
| **S3** | K1/K2 и общая декларация `RuntimeGrants` ACL на PG 19 | `db-clean-install.sh` C1–C15 + `db grants all` + двукратный `db grants commerce` + `db matrix` (0 промахов) + PG19 RLS/catalog probes на `edufy_clean_${TEST_RUN_ID}` И нативные `k1-canonical-reference.sh` + `k2-binding.sh` на `edufy_${TEST_RUN_ID}_test` (`TestResourceGuard::databaseName()`) сохраняют полный revoke на `billium_feed_bootstrap_pin_auth` и запрет прямого `UPDATE/DELETE` на `commerce.billium_*` под `commerce_runtime` |
| **S4** | Cross-tenant / cross-seller утечка (`TenantSqlGuard` / `Vaulter` / `Commerz` / `Billium RLS`) | Чтение `v_*`, `cmz_*`, `commerce.billium_*` (как таблиц с `installation_ref`, так и `billium_usage_*` без `installation_ref`) без активного контекста или с чужим `school_id`/`seller_ref` даёт `ScopeRequired` / `403` / `0 rows` |
| **S5** | Невалидные РФ-реквизиты (ИНН/БИК/ЕКС/казначейский/р/с/ОГРН/КБК/ИКЗ/`NULL account_kind`) | `RussianRequisitesValidator` и SQL `CHECK` отклоняют каждый битый вектор и `NULL account_kind`, и принимают ОБА реальных казначейских вектора: региональный БИК `017003983` + ЕКС `40102810445370000059` + счёт `03100643000000018500` И московский УФК БИК `004525988` |
| **S6** | Попытка `private` школы получить `ministry_delegated`, либо `public_*` школы получить `self_pay`, либо тратить до классификации | Отклоняется единой 15-ячеечной матрицей (PostgreSQL `CHECK` + доменный enum); `pending_classification` блокирует делегированные списания |
| **S7** | Подмена `RateCardSnapshot` / `digest` / `estimate` клиентом ИИ | Commerce проверяет реальную Ed25519-подпись доверенного издателя (`rate_card_signature`), `valid_until` и `allowed_models`; подменённый snapshot вместе с пересчитанным digest отвергается |
| **S8** | `float` / потеря точности / overflow в `ControLLM` / `Tariffler` / `Billium` | PHPStan + unit-тест на `10^12` токенов (`NUMERIC(38,0)` и `NUMERIC(30,8)`, pre-flight bound `<= 10^15` micros) — нулевая потеря точности |
| **S9** | Перерасход без проверенного `evidence_hash` + привязки к `(reservation, attempt, fence)` | Вымышленный 64-hex SHA или квитанция от другой попытки отклоняется (`usage_exceeds_reserved_bound`) |
| **S10** | Автоматическое освобождение `dispatching` холда по таймауту | `SweepReservations` переводит `dispatching` в `pending_reconciliation`, холд остаётся вычтенным; `held` без dispatch освобождается по отдельному правилу |
| **S11** | Удаление / `trash` / `purge` / `deleteDrive` / `purgeDriveFinish` документа (или родительской папки) под 402-ФЗ `legal_hold` + гонка hold vs purge | `NodeDeletionGuard` (`Vaulter\Drive\Contracts\Security\NodeDeletionGuard`) откатывает с `423 Locked` для всех 5 операций; при конкурентном запуске с 2 соединений в обоих порядках файл и `v_blobs` целы |
| **S12** | Выдача файла до прохождения `ClamAvContentScanner` / заражённый файл / прямой S3 URL на зашифрованный PDF | Заражённый и `pending` файлы отклоняются; защищённые документы выдаются только через расшифровывающий `stream_url` от `Files` |
| **S13** | Вызов Wire внутри открытой SQL-транзакции (**раздельная проверка, `Audit B2 #53`**) | **(a) Adapter pre-TX guard:** на всех хостовых адаптерах (`VaulterDocumentStorage`, `EdufyAuthorityVerifier`, `EdufySocKitMediaResolver`, `TariffGatedActionAuthorizer`, CRM) вызов внутри `DB::transaction()` бросает `LogicException` с **0 отправленных HTTP-запросов**; **(b) Прямой `WireClient::call()` inside TX:** прямой вызов `WireClient::call()` внутри `DB::transaction()` возвращает `WireResult(ErrorCode::Unavailable, Outcome::NotApplied, [['reason' => 'wire.in_transaction']])` с **0 отправленных HTTP-запросов**! |
| **S14** | Дедлок при конкурентных списаниях по иерархии (`Audit A2 #23; B #61`) | **20 параллельных PostgreSQL-соединений** с барьером одновременного старта на общем пуле Министерства и 2 общих уровнях сублимитов (единый глобальный D6 lock order `advisory -> sorted(trf_reservations.id) -> sorted(trf_pools.id/trf_pool_balances.pool_id) -> sorted(trf_grants.id) -> sorted(trf_pool_bindings.id/trf_binding_windows.id) -> sorted(ancestor_sublimit_id) -> sorted(trf_consent_windows.id) -> outbox`): **0 дедлоков, 0 отрицательных остатков, точная сверка конечного баланса** |
| **S15** | Кросс-школьный доступ в `Commerz` (`SchoolChannelIsolationGuard`) | Школа А не может прочитать/изменить товар, цену, заказ или `B2bQuote` школы Б при подмене UUID |
| **S16** | Несовершеннолетний без согласия родителя на `Marketplace`/`Commerz` | Общий `Marketplace\Contracts\Purchase\PurchaseAdmissionPort` отклоняет оформление как в `PurchaseListing`, так и в `Commerz` checkout |
| **S17** | Расширение `PrivacyFloor` несовершеннолетнего платным тарифом на любой из 7 поверхностей `SocKit` | Все 7 поверхностей (`modules/community/Social/config/social.php`, включая запрет `group` в `class_community`/`school_community` и `minor_default_scope`) жёстко соблюдаются независимо от `Tariffler` |
| **S18** | Блокировка кризисного обращения (`ai_crisis_events`) / жалобы / чтения при 0 балансе или выключенном `commerce` | Кризисные каналы, модерация и чтение работают на 100%; деградируют только платные add-on мутации (`groups.create`, `posts.create@school_public`) |
| **S19** | Публикация `SocKit` поста от `ai_agent` | `EdufySocKitActorResolver` жёстко отклоняет `ai_agent` |
| **S20** | `Fake` драйверы (`LlmDriverManager`, `VoiceDriverManager`, Payment, Scanner, Social) при `APP_ENV=production` | `FakeProviderGuard` / `FakeDriverGuard` блокируют запуск с `production_fake_forbidden` |
| **S21** | Автозагрузка миграций Packman-пакетов | Во всех 12 owner-сервисах проверяется `config('packman.schema.auto_load_migrations') === false` И реальный `app('migrator')->paths()` после boot — 0 путей из `vendor/axiomasoft/*`! |
| **S22** | Смешение `school_lesson`, `home_homework` и `tutor_workspace` (включая подмену `service_context` в `ai.runs.request`) | Запрос `home_homework` без опеки отклоняется; школьный урок никогда не списывает родителя, домашний — школу |
| **S23** | Выдача PII учеников в отчёте Министерства (`ExplainAccess` / `SpendAnalytics`) | Ответы для `ministry_official` гарантированно не содержат `student_id`, имён или текстов запросов |
| **S24** | Нарушение 14-сервисной изоляции, allowlist пакетов в `composer.lock` или Deptrac (`Application → Infrastructure`, `Marketplace → Billium/Tariffler`, `Social → Messenger\Application`) | `tools/bin/isolation <svc>` (14/14, включая `admin.phpstan.scanned_php_files > 0`) + `isolation-gate.php` + Deptrac = 0 новых нарушений |
| **S25** | **Vaulter Collaboration / Sheets (`Audit B2 #44` — ОБЕ части обязательны!):** (a) UUID host-key safety + room isolation И (b) CSV formula injection | **(a)** `vaulter-collaboration` и `vaulter-sheets` (включая `RunWorkbookCommand`/`RunWorkbookExchange`) работают со 100% UUID host keys (0 `bigint` cast ошибок, не-UUID / кросс-школьный room key отклонён fail-closed); **(b)** формульные инъекции (`=`, `+`, `-`, `@`) нейтрализуются в CSV-экспорте `vaulter-sheets`! |
| **S26** | **Vaulter AI:** обход `Tariffler` или кросс-тенантная утечка контекста документа | Вызов `vaulter-ai` при 0 кредитов/отключённой фиче/отозванном членстве отклоняется до LLM egress; документ чужой школы недоступен модели |

---

## 6. Единый исполняемый скрипт финальной приёмки `tools/tests/packs-int-acceptance.sh` (6 блоков + 3 доказательства Astra, `Audit B2 #7, #43–#47; Audit B3 #1, #25–#27, #31; Audit B4 #16–#19, #22; Audit B5 #14–#16, #18`)

В `P9.4` финальный гейт оформляется как **ЕДИНЫЙ исполняемый скрипт `tools/tests/packs-int-acceptance.sh`** (идентичный между `Spec 10` и `P9.4`), который:
- требует ОБЕ независимые обязательные переменные baseline SHA из preflight — **`EDUFY_BASE_SHA`** (коммит принятого базового плана `edufy`) И **`AGELTO_BASE_SHA`** (неизменный baseline SHA read-only репозитория `agelto`, зафиксированный в preflight — **ZERO silent fallback** и **ZERO самосравнения** `agelto.final_sha == agelto.base_sha` без привязки к независимому `$AGELTO_BASE_SHA`, `Audit B4 #22; Audit B5 #16`! НИКОГДА `PACKS_INT_BASELINE_SHA`!);
- принимает переопределяемый **`OUT_DIR="${OUT_DIR:-storage/hybrid/packs-int/P9.4}"`** и генерирует **уникальный per-run `TEST_RUN_ID`** по умолчанию (**`p94_$(date -u +%m%d%H%M%S)_$$`**, соответствующий `^[a-z][a-z0-9_]{0,31}$` и наследуемый всеми child `--run-block` процессами, вместо фиксированного `packs_int_p94`, `Audit B5 #15`!);
- **НИКОГДА не исполняет тело блока под `set +e` (`Audit B3 #1` P0):** поддерживает внутренний диспетчер **`--run-block <1..6>`**, а родительский процесс запускает каждый блок в отдельном subshell-процессе **`bash -euo pipefail "${SCRIPT_SELF}" --run-block "${idx}"`** и захватывает код возврата снаружи (`rc=0; bash ... || rc=$?`), записывая раздельные **`block-<1..6>.out`**, **`block-<1..6>.err`** и **`block-<1..6>.exit`** — любая ранняя ошибка внутри блока (`false; true`) гарантированно даёт ненулевой `block-<N>.exit`!
- проверяет чистую установку `.private` в изолированном временном каталоге;
- проверяет ОБЕ run-scoped БД PG 19 в Блоке 3 под единым свежим `TEST_RUN_ID` и `EDUFY_DB_DISPOSABLE=1` (`Audit B4 #16; Audit B5 #14, #15`):
  - **Pre-install freshness guard (`Audit B5 #15`):** СТРОГО ДО запуска `db-clean-install.sh` запрашивает `pg_database` и **немедленно падает (`exit 1`), если `edufy_clean_${TEST_RUN_ID}` уже существует** (гарантирует настоящую первичную чистую установку без переиспользования ранее мигрированной БД!);
  - **`db_clean_install_database="edufy_clean_${TEST_RUN_ID}"`** (`db-clean-install.sh`, `db catalog`/`verify`, `db grants all`, 2x `db grants commerce`, `db matrix`, PG19 RLS/catalog probes, `packs-int-vaulter-runtime-probe.php`);
  - **In-process K1/K2 DB receipts (`Audit B5 #14`):** передаёт **`K1_RECEIPT_OUT`** в `k1-canonical-reference.sh` и **`K2_RECEIPT_OUT`** в `k2-binding.sh` (пробрасывается в `docker compose ... run -e K2_RECEIPT_OUT` на строке 35 `k2-binding.sh` при переключении во внутренний Compose-проект!), так что **`k1-canonical-reference.php`** и **`k2-binding.php`** сами эмитируют `{database, server_version_num, comment, system_identifier}` **напрямую из того же PDO-соединения `$admin`**, на котором реально выполнились доказательства K1/K2 на **`db_proofs_database="edufy_${TEST_RUN_ID}_test"`** (`TestResourceGuard::databaseName()`) — **НИКОГДА** не читая квитанцию K2 отдельным соединением родителя!
- запускает ВСЕ **3 доказательства Astra** + ВСЕ **24 E2E** + ВСЕ **26 S** через валидированные JSON batch-манифесты (`examples/manifests/batch-p94-e2e.json` и `examples/manifests/batch-p94-stress.json`), захватывает stdout+stderr обоих прогонов, парсит точный путь `suite batch: passed; storage/hybrid/suite/<RUN>/batch.json`, копирует точные директории прогонов в `$OUT_DIR/junit/batch-1/` и `$OUT_DIR/junit/batch-2/` с сохранением `batch.json`, `tuple-*.json` и `tuple-*.json.raw/{junit.xml,receipt.json}` (**ZERO `find -mmin`/`-newer`, ZERO `cp --backup=numbered`**, `Audit B4 #17`!) и проверяет криптографическую квитанцию `receipt.json` КАЖДОГО tuple + все 50 уникальных сценариев через **`tools/tests/verify-packs-int-matrix.php --manifest=tools/tests/packs-int-scenario-manifest.json --junit-dir="$OUT_DIR/junit" --out="$OUT_DIR/matrix-report.json"`**!
- генерирует **`${OUT_DIR}/summary.json` динамически** из реальных файлов `block-<1..6>.exit`, `compat-meta.json`, `matrix-report.json`, `isolation/admin.json`, DB-квитанций (`clean-install-proof.json`, `db-proof-k1.json`, `db-proof-k2.json`) и 15-репозиторного `multi-repo-sha-manifest.json` со строгой привязкой **`edufy.base_sha == $EDUFY_BASE_SHA && edufy.final_sha == $CANDIDATE_SHA`**, **`agelto.base_sha == $AGELTO_BASE_SHA && agelto.final_sha == $AGELTO_BASE_SHA`**, строгим 40-hex предикатом `(type == "string") and (length == 40) and test("\\A[0-9a-f]{40}\\z")` (отклоняющим хвостовой `\n`!) и **`has("base_sha") and (.base_sha == null)`** для `controllm` (`Audit B4 #18, #19; Audit B5 #16, #18`) — **ZERO хардкода `0`**, 1:1 проходя `jq -e` предикат `P9.4`!

```bash
#!/usr/bin/env bash
set -euo pipefail

# Независимые baseline SHA (без silent fallback!), свежий per-run TEST_RUN_ID, CANDIDATE_SHA и OUT_DIR (Audit B2 #7, #45; B3 #1, #25-#27; B4 #16-#19, #22; B5 #14-#16, #18)
SCRIPT_SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded in preflight}"
: "${AGELTO_BASE_SHA:?AGELTO_BASE_SHA must be set to the immutable Agelto baseline SHA recorded in preflight}"
[[ "${EDUFY_BASE_SHA}" =~ ^[0-9a-f]{40}$ ]] || { echo "FAIL: EDUFY_BASE_SHA must be 40 lowercase hex chars" >&2; exit 2; }
[[ "${AGELTO_BASE_SHA}" =~ ^[0-9a-f]{40}$ ]] || { echo "FAIL: AGELTO_BASE_SHA must be 40 lowercase hex chars" >&2; exit 2; }
CANDIDATE_SHA="$(git rev-parse HEAD)"
OUT_DIR="${OUT_DIR:-storage/hybrid/packs-int/P9.4}"
export TEST_RUN_ID="${TEST_RUN_ID:-p94_$(date -u +%m%d%H%M%S)_$$}"
[[ "${TEST_RUN_ID}" =~ ^[a-z][a-z0-9_]{0,31}$ ]] || { echo "FAIL: invalid TEST_RUN_ID '${TEST_RUN_ID}'" >&2; exit 2; }
export EDUFY_DB_HOST="${EDUFY_DB_HOST:-pgsql}"
export EDUFY_DB_PORT="${EDUFY_DB_PORT:-5432}"
export EDUFY_DB_DATABASE="edufy_clean_${TEST_RUN_ID}"
export EDUFY_DB_DISPOSABLE=1
export DB_TEST_OUT="${OUT_DIR}/db"

mkdir -p "${OUT_DIR}"/{isolation,db,matrix,junit,contracts-base}

# --- БЛОК 1: Чистая установка пинов в изолированном temp-каталоге (Proof 1a), workspace check и 14 locks ---
block_1() {
  local clean_dir
  clean_dir="$(mktemp -d "${TMPDIR:-/tmp}/edufy-clean-private.XXXXXX")"
  trap 'rm -rf "${clean_dir}"' RETURN

  # Чистая установка .private в изолированный каталог (доказывает воспроизводимость с нуля, не только --check!)
  git archive HEAD | tar -x -C "${clean_dir}"
  (cd "${clean_dir}" && php tools/bin/fetch-private && php tools/bin/fetch-private --check)

  php tools/bin/fetch-private --check
  bash tools/tests/fetch-private-negatives.sh
  php tools/bin/workspace check
  php tools/bin/workspace manifest --check
  for app in apps/*; do
    (cd "${app}" && composer validate --strict --no-check-publish)
  done
}

# --- БЛОК 2: Контракты, реальный N-1 contracts compat (FROZEN jq), Deptrac и 14/14 isolation (admin > 0) ---
block_2() {
  php tools/bin/contracts check
  php tools/bin/contracts export --check
  php tools/bin/contracts doubles

  rm -rf "${OUT_DIR}/contracts-base" && mkdir -p "${OUT_DIR}/contracts-base"
  git archive "${EDUFY_BASE_SHA}" contracts | tar -x --strip-components=1 -C "${OUT_DIR}/contracts-base"
  test -d "${OUT_DIR}/contracts-base/_shared"
  php tools/bin/contracts compat --base-dir="${OUT_DIR}/contracts-base" --out="${OUT_DIR}/contracts-compat.json"
  jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "${OUT_DIR}/contracts-compat.json"
  jq -n --arg base_sha "${EDUFY_BASE_SHA}" --arg head_sha "${CANDIDATE_SHA}" \
    '{edufy_base_sha: $base_sha, edufy_head_sha: $head_sha}' > "${OUT_DIR}/compat-meta.json"

  (cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress)
  for s in admin ai commerce community content files government identity moderation notifications platform public school student; do
    php tools/bin/isolation "$s" --out="${OUT_DIR}/isolation"
    php tools/tests/isolation-gate.php "${OUT_DIR}/isolation/${s}.json"
  done
  # Точный JSON-путь isolation (Audit B2 #43): .phpstan.scanned_php_files > 0!
  jq -e '.phpstan != null and .phpstan.scanned_php_files > 0 and .phpstan.errors == 0' "${OUT_DIR}/isolation/admin.json"
}

# --- БЛОК 3: Pre-install freshness + PG19 Clean Install/grants/matrix на edufy_clean_${TEST_RUN_ID} И in-process K1/K2 receipts на edufy_${TEST_RUN_ID}_test (Proof 1b + 3, Audit B4 #16; Audit B5 #14, #15) ---
block_3() {
  : "${EDUFY_DB_ADMIN_USER:?EDUFY_DB_ADMIN_USER must be set for Block 3 PG19 checks}"
  : "${EDUFY_DB_ADMIN_PASSWORD:?EDUFY_DB_ADMIN_PASSWORD must be set for Block 3 PG19 checks}"
  local clean_db="edufy_clean_${TEST_RUN_ID}"
  local proofs_db="edufy_${TEST_RUN_ID}_test"

  # Экспортируем единые пароли LOGIN-ролей на весь Блок 3
  local roles role var
  roles="$(php tools/bin/db roles | php -r '$p=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";')"
  for role in ${roles}; do
    var="EDUFY_DB_PASSWORD_${role^^}"
    [[ -n "${!var:-}" ]] || export "${var}=$(php -r 'echo bin2hex(random_bytes(18));')"
  done

  # Pre-install freshness precondition (Audit B5 #15): edufy_clean_${TEST_RUN_ID} НЕ ДОЛЖНА существовать в pg_database ДО db-clean-install.sh!
  php -r '
    $cleanDb = $argv[1];
    $pdo = new PDO(
      "pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT") ?: 5432).";dbname=postgres",
      getenv("EDUFY_DB_ADMIN_USER"),
      getenv("EDUFY_DB_ADMIN_PASSWORD"),
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $stmt = $pdo->prepare("SELECT count(*) FROM pg_database WHERE datname = ?");
    $stmt->execute([$cleanDb]);
    if ((int) $stmt->fetchColumn() !== 0) {
      fwrite(STDERR, "FAIL pre-install freshness: database {$cleanDb} already exists; refusing to reuse an already-migrated DB\n");
      exit(1);
    }
  ' "${clean_db}"

  record_clean_install_db() {
    local proof_file="$1" expected_db="$2"
    php -r '
      $proofFile = $argv[1];
      $expectedDb = $argv[2];
      $runId = getenv("TEST_RUN_ID");
      $pdo = new PDO(
        "pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT") ?: 5432).";dbname=".$expectedDb,
        getenv("EDUFY_DB_ADMIN_USER"),
        getenv("EDUFY_DB_ADMIN_PASSWORD"),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
      );
      $row = $pdo->query("SELECT current_database() AS database, current_setting(\x27server_version_num\x27)::int AS server_version_num, coalesce(shobj_description(d.oid, \x27pg_database\x27), \x27\x27) AS comment, c.system_identifier::text AS system_identifier FROM pg_database d CROSS JOIN pg_control_system() c WHERE d.datname = current_database()")->fetch(PDO::FETCH_ASSOC);
      $db = (string) ($row["database"] ?? "");
      $versionNum = (int) ($row["server_version_num"] ?? 0);
      $comment = (string) ($row["comment"] ?? "");
      $sysId = (string) ($row["system_identifier"] ?? "");
      $expectedComment = "edufy-test-run:" . $runId;
      if ($db !== $expectedDb || $comment !== $expectedComment || $versionNum < 190000 || ! ctype_digit($sysId)) {
        fwrite(STDERR, "FAIL db-clean-install: db={$db} (expected {$expectedDb}), comment={$comment} (expected {$expectedComment}), server_version_num={$versionNum}, system_identifier={$sysId}\n");
        exit(1);
      }
      file_put_contents($proofFile, json_encode([
        "step" => "db-clean-install",
        "database" => $db,
        "server_version_num" => $versionNum,
        "comment" => $comment,
        "system_identifier" => $sysId,
        "test_run_id" => $runId,
        "pre_install_absent" => true,
        "ok" => true,
      ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    ' "${proof_file}" "${expected_db}"
  }

  # 1. Clean install (на гарантированно новой БД!), grants, matrix и PG19 RLS/catalog probes на edufy_clean_${TEST_RUN_ID}
  export EDUFY_DB_DATABASE="${clean_db}"
  bash tools/tests/db-clean-install.sh
  record_clean_install_db "${OUT_DIR}/db/clean-install-proof.json" "${clean_db}"

  php tools/bin/db catalog --out="${OUT_DIR}/db/catalog.json"
  php tools/bin/db verify --catalog="${OUT_DIR}/db/catalog.json" --out="${OUT_DIR}/db/verify.json"
  php tools/bin/db grants all
  php tools/bin/db grants commerce
  php tools/bin/db grants commerce
  php tools/bin/db matrix --out="${OUT_DIR}/db/matrix-after-2x-grants.json"
  jq -e '.ok == true and .counts.miss == 0' "${OUT_DIR}/db/matrix-after-2x-grants.json"

  # 2. K1 и K2 на своей нативной БД edufy_${TEST_RUN_ID}_test (TestResourceGuard::databaseName()):
  # квитанции db-proof-k1.json и db-proof-k2.json эмитируются СТРОГО ИЗНУТРИ k1-canonical-reference.php / k2-binding.php
  # с того же PDO-соединения $admin (включая проброс -e K2_RECEIPT_OUT во внутренний Compose в k2-binding.sh:35),
  # НИКОГДА отдельным родительским соединением! (Audit B4 #16; Audit B5 #14)
  local k1_receipt="${OUT_DIR}/db/db-proof-k1.json"
  local k2_receipt="${OUT_DIR}/db/db-proof-k2.json"
  local k2_stage="" k2_target="${k2_receipt}"
  rm -f "${k1_receipt}" "${k2_receipt}"

  (unset EDUFY_DB_DATABASE && K1_RECEIPT_OUT="${k1_receipt}" bash tools/tests/k1-canonical-reference.sh)
  jq -e --arg db "${proofs_db}" --arg comment "edufy-test-run:${TEST_RUN_ID}" --arg run "${TEST_RUN_ID}" '
    .ok == true
    and .step == "k1-canonical-reference"
    and .database == $db
    and .comment == $comment
    and .test_run_id == $run
    and (.server_version_num | type == "number" and . >= 190000)
    and (.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  ' "${k1_receipt}"

  if [[ "${k2_receipt}" == /* || "${k2_receipt}" == ../* || "${k2_receipt}" == *"/../"* ]]; then
    mkdir -p "storage/hybrid/packs-int/.k2-stage"
    k2_stage="storage/hybrid/packs-int/.k2-stage/db-proof-k2-${TEST_RUN_ID}.json"
    rm -f "${k2_stage}"
    k2_target="${k2_stage}"
  fi
  (unset EDUFY_DB_DATABASE && K2_RECEIPT_OUT="${k2_target}" bash tools/tests/k2-binding.sh)
  if [[ -n "${k2_stage}" ]]; then
    mv "${k2_stage}" "${k2_receipt}"
  fi
  jq -e --arg db "${proofs_db}" --arg comment "edufy-test-run:${TEST_RUN_ID}" --arg run "${TEST_RUN_ID}" '
    .ok == true
    and .step == "k2-binding"
    and .database == $db
    and .comment == $comment
    and .test_run_id == $run
    and (.server_version_num | type == "number" and . >= 190000)
    and (.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  ' "${k2_receipt}"

  # 3. Proof 3: зашифрованный lifecycle файла в Vaulter под реальной ролью files_runtime + 402-ФЗ legal hold на edufy_clean_${TEST_RUN_ID}
  export EDUFY_DB_DATABASE="${clean_db}"
  local probe_rc=0
  php tools/tests/packs-int-vaulter-runtime-probe.php --out="${OUT_DIR}/db/vaulter-probe.json" || probe_rc=$?
  printf '%s\n' "${probe_rc}" > "${OUT_DIR}/db/vaulter-probe.exit"
  [[ "${probe_rc}" -eq 0 ]]
  jq -e --arg db "${clean_db}" '.ok == true and .encrypted == true and .hold_blocked_delete == true and .database == $db' \
    "${OUT_DIR}/db/vaulter-probe.json"

  bash tools/tests/compose-prod-hardening.sh
}

# --- БЛОК 4: Финансовый Crash-Recovery Replay Drill (Proof 2: реальные Agelto + Tariffler + Billium) ---
block_4() {
  local drill_rc=0
  php tools/tests/packs-int-crash-recovery-drill.php --out="${OUT_DIR}/matrix/crash-recovery-drill.json" || drill_rc=$?
  printf '%s\n' "${drill_rc}" > "${OUT_DIR}/matrix/crash-recovery-drill.exit"
  [[ "${drill_rc}" -eq 0 ]]
  jq -e '.ok == true and .agelto_parity == true and .tariffler_replay_zero_double_debit == true and .billium_unknown_recovered == true' \
    "${OUT_DIR}/matrix/crash-recovery-drill.json"
}

# --- БЛОК 5: Полная матрица E2E-01..24 + S1..26 через точные директории batch-прогонов и криптографические квитанции receipt.json (Audit B4 #17) ---
block_5() {
  rm -rf "${OUT_DIR}/junit" && mkdir -p "${OUT_DIR}/junit"

  run_and_collect_batch() {
    local manifest="$1" target_dir="$2" log_file="$3"
    local rc=0
    tools/bin/suite --batch "${manifest}" >"${log_file}" 2>&1 || rc=$?
    if [[ "${rc}" -ne 0 ]]; then
      echo "FAIL: suite --batch ${manifest} exited ${rc} (see ${log_file})" >&2
      return "${rc}"
    fi
    local batch_json
    batch_json="$(sed -nE 's/^suite batch: passed; (storage\/hybrid\/suite\/[^[:space:]]+\/batch\.json)$/\1/p' "${log_file}" | tail -n 1)"
    if [[ -z "${batch_json}" || ! -f "${batch_json}" ]]; then
      echo "FAIL: could not parse passed batch.json path from ${log_file}" >&2
      return 1
    fi
    jq -e '.status == "passed" and .exit == 0 and (.tuples | length) > 0 and all(.tuples[]; .status == "passed")' "${batch_json}" >/dev/null
    local run_dir tuple_json
    run_dir="$(dirname "${batch_json}")"
    mkdir -p "${target_dir}"
    cp -a "${run_dir}/batch.json" "${target_dir}/batch.json"
    for tuple_json in "${run_dir}"/tuple-*.json; do
      if [[ ! -f "${tuple_json}" ]]; then
        echo "FAIL: no tuple-*.json found in ${run_dir}" >&2
        return 1
      fi
      cp -a "${tuple_json}" "${target_dir}/"
      if [[ ! -d "${tuple_json}.raw" || ! -f "${tuple_json}.raw/junit.xml" || ! -f "${tuple_json}.raw/receipt.json" ]]; then
        echo "FAIL: missing raw junit.xml or receipt.json for ${tuple_json}" >&2
        return 1
      fi
      cp -a "${tuple_json}.raw" "${target_dir}/"
    done
  }

  run_and_collect_batch \
    "plan/packs-int/examples/manifests/batch-p94-e2e.json" \
    "${OUT_DIR}/junit/batch-1" \
    "${OUT_DIR}/matrix/batch-1.log"
  run_and_collect_batch \
    "plan/packs-int/examples/manifests/batch-p94-stress.json" \
    "${OUT_DIR}/junit/batch-2" \
    "${OUT_DIR}/matrix/batch-2.log"

  php tools/bin/test service admin --suite component --out="${OUT_DIR}/junit/admin-component.json"
  php tools/bin/test service student --suite component --out="${OUT_DIR}/junit/student-component.json"

  # Верификация receipt.json КАЖДОГО tuple (run_id, status==='retained', child_exit===0, sha256===hash_file('sha256', junit.xml)) + всех 50 уникальных сценариев
  php tools/tests/verify-packs-int-matrix.php \
    --manifest=tools/tests/packs-int-scenario-manifest.json \
    --junit-dir="${OUT_DIR}/junit" \
    --out="${OUT_DIR}/matrix-report.json"

  jq -e '
    .total_scenarios == 50
    and .e2e_total == 24 and .e2e_passed == 24
    and .security_total == 26 and .security_passed == 26
    and .zero_test_scenarios == 0
    and .missing_scenarios == 0
    and .receipts_verified > 0
    and .receipt_failures == 0
    and all(.scenarios[]; .tests_executed > 0 and .passed == true)
  ' "${OUT_DIR}/matrix-report.json"
}

# --- БЛОК 6: tools/bin/gate --full, resource-budgets и 15-репозиторный multi-repo manifest с жёсткой привязкой edufy/agelto к reviewed SHA (Audit B4 #18, #19; Audit B5 #16, #18) ---
block_6() {
  tools/bin/gate --full
  php tools/tests/collect-multi-repo-sha-manifest.php \
    --base-sha="${EDUFY_BASE_SHA}" \
    --agelto-base-sha="${AGELTO_BASE_SHA}" \
    --out="${OUT_DIR}/multi-repo-sha-manifest.json"
  jq -e \
    --arg base_sha "${EDUFY_BASE_SHA}" \
    --arg candidate_sha "${CANDIDATE_SHA}" \
    --arg agelto_base_sha "${AGELTO_BASE_SHA}" '
    def is_sha: (type == "string") and (length == 40) and test("\\A[0-9a-f]{40}\\z");
    def expected_names: [
      "agelto",
      "billium",
      "chatom",
      "commerz",
      "controllm",
      "edufy",
      "packman",
      "sockit",
      "tariffler",
      "tenant",
      "vaulter",
      "vaulter-ai",
      "vaulter-collaboration",
      "vaulter-editor-pro",
      "vaulter-sheets"
    ];
    ($base_sha | is_sha)
    and ($candidate_sha | is_sha)
    and ($agelto_base_sha | is_sha)
    and (.repositories | type == "array")
    and (.repositories | length) == 15
    and (([.repositories[].name] | sort) == expected_names)
    and all(.repositories[];
      (.dirty == false)
      and (
        if .name == "controllm" then
          has("base_sha") and (.base_sha == null) and (.created_sha | is_sha) and (.final_sha | is_sha)
        elif .name == "edufy" then
          (.base_sha | is_sha) and (.final_sha | is_sha)
          and (.base_sha == $base_sha) and (.final_sha == $candidate_sha)
        elif .name == "agelto" then
          (.base_sha | is_sha) and (.final_sha | is_sha)
          and (.base_sha == $agelto_base_sha) and (.final_sha == $agelto_base_sha)
        else
          (.base_sha | is_sha) and (.final_sha | is_sha)
        end
      )
    )
  ' "${OUT_DIR}/multi-repo-sha-manifest.json"
}

# Режим выполнения одного блока в изолированном child bash -euo pipefail (Audit B3 #1 P0 — НИКАКОГО set +e вокруг тела блока!)
if [[ "${1:-}" == "--run-block" ]]; then
  block_num="${2:?Missing block number (1..6)}"
  case "${block_num}" in
    1|2|3|4|5|6) "block_${block_num}" ;;
    *) echo "FAIL: invalid block number '${block_num}'" >&2; exit 64 ;;
  esac
  exit 0
fi

run_block() {
  local idx="$1"
  local out_file="${OUT_DIR}/block-${idx}.out"
  local err_file="${OUT_DIR}/block-${idx}.err"
  local exit_file="${OUT_DIR}/block-${idx}.exit"
  local rc=0
  bash -euo pipefail "${SCRIPT_SELF}" --run-block "${idx}" >"${out_file}" 2>"${err_file}" || rc=$?
  printf '%s\n' "${rc}" > "${exit_file}"
  if [[ "${rc}" -ne 0 ]]; then
    echo "FAIL: Block ${idx} exited with code ${rc} (see ${err_file})" >&2
    exit "${rc}"
  fi
}

for n in 1 2 3 4 5 6; do
  run_block "${n}"
done

# Динамическая сборка summary.json из реальных block-<1..6>.exit, compat-meta.json, matrix-report.json, in-process K1/K2 receipts и строго привязанных 15 репо (ZERO хардкода 0!, Audit B3 #27; Audit B4 #16–#19; Audit B5 #14–#16, #18)
php -r '
  $outDir = $argv[1];
  $candidateSha = $argv[2];
  $testRunId = $argv[3];
  $edufyBaseSha = $argv[4];
  $ageltoBaseSha = $argv[5];

  $readExit = static function (string $path): int {
      if (! is_file($path)) {
          return 127;
      }
      $raw = trim((string) file_get_contents($path));
      return ctype_digit($raw) ? (int) $raw : 127;
  };
  $readJson = static function (string $path): array {
      return is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
  };
  $isSha = static fn (mixed $v): bool => is_string($v) && strlen($v) === 40 && preg_match("/\\A[0-9a-f]{40}\\z/", $v) === 1;
  $validDbReceipt = static function (array $receipt, string $expectedStep, string $expectedDb, string $runId): bool {
      $sysId = $receipt["system_identifier"] ?? null;
      return ($receipt["ok"] ?? false) === true
          && ($receipt["step"] ?? null) === $expectedStep
          && ($receipt["database"] ?? null) === $expectedDb
          && ($receipt["comment"] ?? null) === "edufy-test-run:{$runId}"
          && ($receipt["test_run_id"] ?? null) === $runId
          && is_int($receipt["server_version_num"] ?? null)
          && ($receipt["server_version_num"] >= 190000)
          && is_string($sysId) && $sysId !== "" && ctype_digit($sysId);
  };

  $blocks = [];
  for ($i = 1; $i <= 6; $i++) {
      $blocks[] = [
          "block" => $i,
          "exit_code" => $readExit("{$outDir}/block-{$i}.exit"),
          "stdout" => "block-{$i}.out",
          "stderr" => "block-{$i}.err",
      ];
  }

  $compatMeta = $readJson("{$outDir}/compat-meta.json");
  $adminIso = $readJson("{$outDir}/isolation/admin.json");
  $cleanProof = $readJson("{$outDir}/db/clean-install-proof.json");
  $k1Proof = $readJson("{$outDir}/db/db-proof-k1.json");
  $k2Proof = $readJson("{$outDir}/db/db-proof-k2.json");
  $drill = $readJson("{$outDir}/matrix/crash-recovery-drill.json");
  $vaulter = $readJson("{$outDir}/db/vaulter-probe.json");
  $matrix = $readJson("{$outDir}/matrix-report.json");
  $repos = $readJson("{$outDir}/multi-repo-sha-manifest.json");

  $expectedCleanDb = "edufy_clean_{$testRunId}";
  $expectedProofsDb = "edufy_{$testRunId}_test";
  $cleanReceiptOk = $validDbReceipt($cleanProof, "db-clean-install", $expectedCleanDb, $testRunId)
      && (($cleanProof["pre_install_absent"] ?? false) === true);
  $k1ReceiptOk = $validDbReceipt($k1Proof, "k1-canonical-reference", $expectedProofsDb, $testRunId);
  $k2ReceiptOk = $validDbReceipt($k2Proof, "k2-binding", $expectedProofsDb, $testRunId);
  $k1Db = $k1Proof["database"] ?? null;
  $k2Db = $k2Proof["database"] ?? null;
  $proofsDb = ($k1ReceiptOk && $k2ReceiptOk && $k1Db === $k2Db) ? $k1Db : null;

  $proof1Ok = ($blocks[0]["exit_code"] === 0)
      && ($blocks[1]["exit_code"] === 0)
      && ($blocks[2]["exit_code"] === 0)
      && ((int) ($adminIso["phpstan"]["scanned_php_files"] ?? 0) > 0)
      && $cleanReceiptOk
      && $k1ReceiptOk
      && $k2ReceiptOk
      && $isSha($compatMeta["edufy_base_sha"] ?? null)
      && (($compatMeta["edufy_base_sha"] ?? null) === $edufyBaseSha);

  $proof2Exit = $readExit("{$outDir}/matrix/crash-recovery-drill.exit");
  if ($proof2Exit === 0 && ($drill["ok"] ?? false) !== true) {
      $proof2Exit = 1;
  }

  $proof3Exit = $readExit("{$outDir}/db/vaulter-probe.exit");
  if ($proof3Exit === 0 && (($vaulter["ok"] ?? false) !== true || ($vaulter["database"] ?? null) !== $expectedCleanDb)) {
      $proof3Exit = 1;
  }

  $expectedRepos = [
      "agelto", "billium", "chatom", "commerz", "controllm", "edufy", "packman",
      "sockit", "tariffler", "tenant", "vaulter", "vaulter-ai",
      "vaulter-collaboration", "vaulter-editor-pro", "vaulter-sheets",
  ];
  $repoList = is_array($repos["repositories"] ?? null) ? $repos["repositories"] : [];
  $seenNames = [];
  $verifiedCount = 0;
  foreach ($repoList as $repo) {
      if (! is_array($repo) || ! is_string($repo["name"] ?? null) || ($repo["dirty"] ?? true) !== false) {
          continue;
      }
      $name = $repo["name"];
      $seenNames[] = $name;
      $valid = match ($name) {
          "controllm" => array_key_exists("base_sha", $repo)
              && $repo["base_sha"] === null
              && $isSha($repo["created_sha"] ?? null)
              && $isSha($repo["final_sha"] ?? null),
          "edufy" => $isSha($repo["base_sha"] ?? null)
              && $isSha($repo["final_sha"] ?? null)
              && $repo["base_sha"] === $edufyBaseSha
              && $repo["final_sha"] === $candidateSha,
          "agelto" => $isSha($repo["base_sha"] ?? null)
              && $isSha($repo["final_sha"] ?? null)
              && $repo["base_sha"] === $ageltoBaseSha
              && $repo["final_sha"] === $ageltoBaseSha,
          default => $isSha($repo["base_sha"] ?? null) && $isSha($repo["final_sha"] ?? null),
      };
      if ($valid) {
          $verifiedCount++;
      }
  }
  sort($seenNames);
  if ($seenNames !== $expectedRepos) {
      $verifiedCount = 0;
  }

  $summary = [
      "candidate_sha" => $candidateSha,
      "edufy_base_sha" => $compatMeta["edufy_base_sha"] ?? null,
      "edufy_head_sha" => $compatMeta["edufy_head_sha"] ?? $candidateSha,
      "agelto_base_sha" => $ageltoBaseSha,
      "test_run_id" => $testRunId,
      "db_clean_install_database" => $cleanReceiptOk ? ($cleanProof["database"] ?? null) : null,
      "db_clean_install_pre_install_absent" => $cleanReceiptOk && (($cleanProof["pre_install_absent"] ?? false) === true),
      "db_proofs_database" => $proofsDb,
      "blocks" => $blocks,
      "proofs" => [
          [
              "id" => "proof_1_clean_pin_and_db_ownership",
              "exit_code" => $proof1Ok ? 0 : 1,
              "phpstan" => [
                  "scanned_php_files" => (int) ($adminIso["phpstan"]["scanned_php_files"] ?? 0),
                  "errors" => (int) ($adminIso["phpstan"]["errors"] ?? 1),
              ],
              "contracts_compat" => [
                  "base_sha" => $compatMeta["edufy_base_sha"] ?? null,
              ],
              "db_clean_install" => [
                  "database" => $cleanProof["database"] ?? null,
                  "server_version_num" => $cleanProof["server_version_num"] ?? null,
                  "comment" => $cleanProof["comment"] ?? null,
                  "system_identifier" => $cleanProof["system_identifier"] ?? null,
                  "pre_install_absent" => (bool) ($cleanProof["pre_install_absent"] ?? false),
              ],
              "k1" => [
                  "database" => $k1Db,
                  "server_version_num" => $k1Proof["server_version_num"] ?? null,
                  "comment" => $k1Proof["comment"] ?? null,
                  "system_identifier" => $k1Proof["system_identifier"] ?? null,
              ],
              "k2" => [
                  "database" => $k2Db,
                  "server_version_num" => $k2Proof["server_version_num"] ?? null,
                  "comment" => $k2Proof["comment"] ?? null,
                  "system_identifier" => $k2Proof["system_identifier"] ?? null,
              ],
          ],
          [
              "id" => "proof_2_crash_recovery_drill",
              "exit_code" => $proof2Exit,
              "artifact" => "matrix/crash-recovery-drill.json",
              "ok" => (bool) ($drill["ok"] ?? false),
          ],
          [
              "id" => "proof_3_vaulter_runtime_probe",
              "exit_code" => $proof3Exit,
              "artifact" => "db/vaulter-probe.json",
              "database" => $vaulter["database"] ?? null,
              "ok" => (bool) ($vaulter["ok"] ?? false),
          ],
      ],
      "matrix" => [
          "total_scenarios" => (int) ($matrix["total_scenarios"] ?? 0),
          "e2e_passed" => (int) ($matrix["e2e_passed"] ?? 0),
          "e2e_total" => (int) ($matrix["e2e_total"] ?? 0),
          "security_passed" => (int) ($matrix["security_passed"] ?? 0),
          "security_total" => (int) ($matrix["security_total"] ?? 0),
          "zero_test_scenarios" => (int) ($matrix["zero_test_scenarios"] ?? -1),
          "missing_scenarios" => (int) ($matrix["missing_scenarios"] ?? -1),
          "receipts_verified" => (int) ($matrix["receipts_verified"] ?? 0),
          "receipt_failures" => (int) ($matrix["receipt_failures"] ?? -1),
      ],
      "repositories_verified" => $verifiedCount,
      "repositories" => $repoList,
  ];

  file_put_contents(
      "{$outDir}/summary.json",
      json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
  );
' "${OUT_DIR}" "${CANDIDATE_SHA}" "${TEST_RUN_ID}" "${EDUFY_BASE_SHA}" "${AGELTO_BASE_SHA}"
```

### Обязательные 3 сквозных доказательства приёмки (Astra Gate, привязаны к Блокам 1, 3, 4)
1. **Доказательство 1 (Блок 1 + Блок 3 — Clean Pin Install + DB Ownership):** чистая установка `.private/*` в изолированном временном каталоге + `W1–W11`, pre-install проверка отсутствия `edufy_clean_${TEST_RUN_ID}` ДО `db-clean-install.sh`, `db verify` (V1–V6), `0` объектов `public.billium_*`, 51 роль, `db grants all` + 2x `db grants commerce` + `db matrix` на `edufy_clean_${TEST_RUN_ID}`, in-process K1/K2 DB receipts (`K1_RECEIPT_OUT`/`K2_RECEIPT_OUT` из `$admin` PDO-соединения внутри `k1-canonical-reference.php`/`k2-binding.php`) на PG 19 (`edufy_${TEST_RUN_ID}_test` = `TestResourceGuard::databaseName()`), и `S21`.
2. **Доказательство 2 (Блок 4 — `packs-int-crash-recovery-drill.php`):** реальные форматы `Agelto` (`PricingSnapshot` с `units`, `ProviderUsage`, `AgentHubReceiptPolicy`) + `Tariffler` (`ReserveUsage`/`DispatchReservation`/`SettleUsage` через `WireKernel` с проверкой `WireResult::$replayed`) + `Billium` (`Execution`/`CallbackCustody`) с инъекцией падения процесса между внешним эффектом и локальным commit → точное восстановление и 0 двойных списаний.
3. **Доказательство 3 (Блок 3 — `packs-int-vaulter-runtime-probe.php`):** полный цикл `files.documents.store_immutable` (зашифрованные байты с `wrapped_dek`) → `files.documents.issue_read_grant` (`stream_url`, точное совпадение SHA-256) → `apply_legal_hold` (402-ФЗ ст. 29) → конкурентный `delete`/`purge`/`deleteDrive` (`423 Locked`) под реальными ролями `files_runtime` и `files_k2`.

### Протокол коммита `CANDIDATE_SHA`, независимых подписей и read-only изоляции ревьюера (`Audit B2 #46, #47; Audit B3 #30, #31; Audit B4 #18, #19; Audit B5 #16, #18`)
1. **Устранение парадокса коммита и подписей (`Audit B2 #46; Audit B3 #30, #31; Audit B4 #18, #19; Audit B5 #16, #18`):**
   - Все предварительные задачи `P0.1`–`P9.3` (и 14 предсуществующих репозиториев — включая `edufy` [`base_sha == $EDUFY_BASE_SHA && final_sha == $CANDIDATE_SHA`], read-only `agelto` по пути `/home/vostrikov/projects/agelto/agelto` [`base_sha == $AGELTO_BASE_SHA && final_sha == $AGELTO_BASE_SHA`] и `packman` — плюс созданный в `P2.1` `controllm` с `has("base_sha") and (.base_sha == null)`, `created_sha` из `P2.1` и `final_sha` в `P9.4`, итого **15 репозиториев**) закрываются и коммитятся первыми.
   - `P9.4` создаёт **окончательный кандидатный коммит `CANDIDATE_SHA`** (на кандидатной ветке/ref) и прогоняет `tools/tests/packs-int-acceptance.sh` именно на `CANDIDATE_SHA` (подтверждая `summary.json.candidate_sha === git rev-parse HEAD`). **НИКАКОГО `git commit --amend` или новых коммитов после начала ревью!**
   - **ОБА независимых ревьюера** (в штатном потоке `Gemini 4 Neon` И `GPT-6.2-Astra`; при эскалации `P9.4` на `gpt-6.2-astra` — `Gemini 4 Neon` И второй независимый не-авторский ревьюер/подпись пользователя; автор правок никогда не может быть ревьюером!) проверяют и подписывают **ТОТ ЖЕ `CANDIDATE_SHA`**.
   - После получения обеих подписей `APPROVED` целевая ветка продвигается **fast-forward на этот же неизменённый объект `CANDIDATE_SHA`**, а внешняя квитанция подписей, multi-repo `base..head` SHA-манифест и проверка `git status --short` записываются в gitignored `storage/hybrid/packs-int/PROGRESS.md` (не изменяя подписанный SHA!).
2. **Честная OS read-only изоляция для `Gemini 4 Neon` (`Audit B2 #47`):**
   - **ЗАПРЕЩЕНО** заявлять, что временный commit или `chmod a-w` создают границу OS read-only!
   - `Gemini 4 Neon` (и любой read-only ревьюер) получает изолированный **read-only bind mount / container mount (`:ro`) или read-only snapshot каталог всех затронутых репозиториев с НУЛЕВЫМ writable-доступом к живым рабочим деревьям и общему `.git`** + `changed_files.json` и логи, жёстко привязанные к точным `CANDIDATE_SHA`!
