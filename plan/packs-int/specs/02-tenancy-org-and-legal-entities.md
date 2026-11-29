# Спецификация 02 — Мультитенантность (`Tenant` `laravel-scoped`), оргструктура и реквизиты юрлиц

Эта спецификация описывает:
1. Интеграцию `axiomasoft/tenant` + `axiomasoft/tenant-laravel` в Edufy по точному upstream SPI (`Facility`, `ExtensionDecoder`, `FacilitiesValidator`, `ContextRequestBoundary`, `QueueContextBoundary`) **без нарушения 12-схемной БД, `TenantSqlGuard` и K1/K2**.
2. Классификацию школ (`ownership_kind` × `billing_mode`, полная 15-ячеечная матрица, подтверждённый backfill, `OwnerAdmission`, узкий контракт `school.billing_profile.read` и ревизионное событие `school.billing_profile.changed`) в `school/SchoolOrg`.
3. Реестр юридических лиц и платёжных профилей РФ (`bil_legal_entities`, `bil_billing_profiles`) в `commerce/Billing` с типизированной валидацией банковских и казначейских счетов, RBAC-матрицей, оптимистической блокировкой `expected_version` и проекцией в `Billium\Documents\Data\DocumentProfile`.
4. Единую каноническую таблицу субъектов, плательщиков и scopes во всех пакетах без расширения `TenantKey::TYPES`.

---

## 1. Интеграция `axiomasoft/tenant` в профиле `laravel-scoped`

### 1.1 Почему `tenant-postgres` и `laravel-pg-database` запрещены
- `axiomasoft/tenant-postgres` создаёт отдельные физические базы PostgreSQL на каждого тенанта (`CREATE DATABASE ... TEMPLATE ...`) и принудительно удаляет `search_path`/`schema` (`DatabaseFacility::STRIPPED_ROUTING`).
- В Edufy 12 owner-схем (`platform`, `identity`, `files`, `school`, `government`, `commerce`, `community`, `ai`, `content`, `moderation`, `notifications`, `public_portal`) обязаны находиться в **одной базе PostgreSQL 19**, так как SQL-контракты **K1** (`identity.assert_canonical_reference_v1(uuid)`) и **K2** (`files.commit_binding_v1(uuid, int)`) работают внутри одной транзакции PostgreSQL.
- Edufy устанавливает **только `axiomasoft/tenant` + `axiomasoft/tenant-laravel`** через шасси `edufy/runtime` (все 14 сервисов); `axiomasoft/tenant-postgres` **запрещён** гейтом `tools/bin/isolation` во всех 14 приложениях.

### 1.2 Конфигурация `config/tenant.php` и разделение Cache/Session Stores (`FacilitiesValidator`)
Эталон: [examples/config/tenant.edufy.php](../examples/config/tenant.edufy.php).

`Tenant\Laravel\Internal\Facilities\FacilitiesValidator::assertValid()` при загрузке `LaravelRuntimeFactory::build()` проверяет жёсткие инварианты. Чтобы boot прошёл во всех 14 сервисах (как в `production` на Redis, так и в `testing` на `array`):
1. `tenant.runtime_profile = 'laravel-scoped'`, `tenant.facilities.database = false`, `tenant.facilities.cache = true`, `tenant.facilities.session = false`, `tenant.facilities.storage = false`.
2. Для каждого отключённого facility (`database`, `session`, `storage`) в `tenant.shared` указаны непустые `owner` и `purpose`.
3. **Обязательное разделение cache stores** (иначе `FacilitiesValidator` бросит `TenantFailure('facility_configuration')`):
   - `RuntimeServiceProvider::register()` гарантирует объявление двух **раздельных** cache stores в `config('cache.stores')`:
     - **`tenant`** (`driver`: `'redis'` с `connection: 'cache'` в prod, `'array'` в `testing`) — используется для tenant-scoped кэша и выставляется как **`cache.default = 'tenant'`** (`cache.default ∈ tenant.cache_stores`).
     - **`central`** (`driver`: `'redis'` с `connection: 'cache'` в prod, `'array'` в `testing`, с отдельным префиксом) — указывается в **`tenant.central_cache_stores = ['central']`** (`'tenant' ∉ central_cache_stores`!).
   - **`session.store` (для BFF/HTTP-приложений с Redis-сессиями):** объявляется отдельный store **`edufy_session`** (`driver: 'redis'`, `connection: 'session'`), отличный от `tenant`, `central` и `cache.default`, чтобы даже при будущей активации `facilities.session` не возникал конфликт с `FacilitiesValidator`!

### 1.3 Мост `EdufyTenantContextFacility` и `EdufyHierarchyExtensionDecoder` (Точный upstream SPI)
Эталонная реализация: [examples/php/edufy_tenant_context_facility.php](../examples/php/edufy_tenant_context_facility.php).
Расположение: `packages/runtime/src/Tenancy/` (неймспейс `Edufy\Runtime\Tenancy\`, соблюдает `W3`: ноль упоминаний модулей и таблиц).

1. **Точная сигнатура `Tenant\Contracts\Runtime\Facility`:**
   ```php
   interface Facility {
       public function prepare(PhaseContext $context, FrameState $state): void;
       public function activate(PhaseContext $context, FrameState $state): void;
       public function restore(RestoreContext $context, FrameState $state): void;
       public function verify(RestoreContext $context, FrameState $state): void;
   }
   ```
   - `PhaseContext`, `RestoreContext`, `FrameState` находятся строго в **`Tenant\Contracts\Runtime`**!
   - `SafeTenantRuntime` отслеживает запущенные экземпляры через `WeakMap<Facility, bool> $usedParticipants`: `ParticipantFactory::create()` **обязан** возвращать **новый экземпляр** `EdufyTenantContextFacility` на каждый фрейм!
   - **Обработка всех 3 состояний `ContextState::$kind`:**
     - `missing` (`$context === null`): вне активного фрейма (`TenantContextResolver` пуст).
     - `central` (`$context === null`): платформенный/центральный контекст → `TenantKey::platform()`.
     - `active` (`$context instanceof IsolationContext`, где `$context->mode ∈ {'tenant', 'single'}`): `namespace ∈ {'school', 'ministry', 'club', 'person'}` + канонический UUIDv4/v7 → `new TenantKey($namespace, $id)`.
   - **Инвариант `SafeTenantRuntime` при сбое `prepare()` / частичной активации (`A2 #15`, `A3 #9`):**
     - `SafeTenantRuntime::enter()` добавляет `[$facility, $state]` в `$frame->started` **ДО** вызова `prepare()`. Следовательно, если `prepare()` или `activate()` бросили исключение, `cleanup()` всё равно вызовет `restore($restore, $state)` и `verify($restore, $state)`.
     - **`EdufyHierarchyContext` и `EdufyHierarchy` (`A3 #9`):** единый контракт держателя иерархии во всех файлах (`Spec 02`, `P1.1`, `edufy_tenant_context_facility.php`):
       - `currentOrNull(): ?EdufyHierarchy` *(основной метод, используемый `EdufyTenantContextFacility` в `prepare()`/`activate()`/`verify()`; строго различает `null` и пустой `EdufyHierarchy([])`!)*;
       - `current(): EdufyHierarchy` *(удобная обёртка — бросает `HierarchyContextMissingException`, если иерархия не установлена)*;
       - `set(?EdufyHierarchy $hierarchy): void`.
     - Поэтому `activate()` выставляет **пошаговые флаги отката немедленно после каждой мутации** (`$state->put('pushed_key', true)` сразу после `push()`, затем `$state->put('set_hierarchy', true)` сразу после `set()`) и сохраняет исходное значение иерархии строго в обёртке **`['has_prev' => bool, 'value' => ?EdufyHierarchy]`**, чтобы `null` восстанавливался строго в `null` (НИКОГДА в пустой `EdufyHierarchy([])`!).
     - `verify(RestoreContext $context, FrameState $state)` проверяет **три точных равенства после `restore()`**:
       1. точную глубину стека (`$this->edufyResolver->depth() === $prevDepth`),
       2. точное совпадение `TenantKey` с `$prevKey` и с `$context->previous()` (`missing` → `null`, `central` или `single/platform:installation` → `TenantKey::platform()`, `active` → `TenantKey($ns, $id)`),
       3. строгое равенство `EdufyHierarchyContext::currentOrNull()` с сохранённым `?EdufyHierarchy` (различающее `null` и `new EdufyHierarchy([])`!).
   - **Расширение `Edufy\Kernel\Tenancy\TenantContextResolver` (в P1.1):**
     - Сохраняя все существующие методы (`key()`, `isPlatform()`, `assertKey()`, `runFor()`, `clear()`), добавить LIFO-стек (`private array $stack = []`) и методы `currentOrNull(): ?TenantKey`, `push(TenantKey $key): void`, `pop(): ?TenantKey`, `depth(): int` (при этом `key()` возвращает верхний элемент стека или бросает `LogicException`, а `runFor()` делегирует в `push`/`pop` в `try/finally`).
   - **Статический `ConnectionHygiene::resetAll(DatabaseManager $db)` и открытые транзакции:**
     - `ConnectionHygiene::resetAll(DatabaseManager $db): array` — **статический метод**, который намеренно **пропускает** соединения с `$connection->transactionLevel() > 0`.
     - При выходе из корневого фрейма (`$context->previous()->kind === 'missing'`) `EdufyTenantContextFacility::restore()` сначала проверяет, нет ли среди активных `pgsql`-соединений открытой транзакции (`$conn->transactionLevel() > 0`). Если открытая транзакция осталась на границе фрейма — **fail-closed**: бросается `RuntimeException('edufy.tenant.open_transaction_on_restore')`! Это переводит `SafeTenantRuntime` в состояние **`RuntimePoisoned`** и останавливает `ProcessBoundary`, исключая утечку незакрытой транзакции чужого тенанта в следующий запрос/джоб. Если открытых транзакций нет — вызывается `ConnectionHygiene::resetAll($this->db)`.

2. **Точный `ExtensionRef` и `EdufyHierarchyExtensionDecoder` (единый словарь HTTP и Queue allowlist, `A2 #15`):**
   - В `Tenant`, `ExtensionRef::$type` валидируется через `Tenant\Data\Composition\CapabilityId` (`/^[a-z][a-z0-9._-]*:[a-z][a-z0-9._\/-]*$/D`), а ключи `ExtensionRef::$refs` — через `Tenant\Internal\Validation\Validate::refs()` (`/^[a-z][a-zA-Z0-9]*$/D`, camelCase, `<= 48` байт, `1..16` записей).
   - Поэтому канонический идентификатор расширения: **`type: 'edufy:hierarchy'`**, **`version: 1`**, **`required: true`**!
   - Декодер `EdufyHierarchyExtensionDecoder implements Tenant\Contracts\Context\ExtensionDecoder` регистрируется в `RuntimeServiceProvider::register()` через контейнерный биндинг **`'tenant.services'`** (слот **`'tenant:extension/edufy:hierarchy/1'`**, `spiVersion: 1`, `capabilities: ['edufy:hierarchy']`).
   - Фабрика `EdufyTenantContextFacility` регистрируется через контейнерный биндинг **`'tenant.compose'`** (`Closure(CompositionBuilder $builder, Container $app)`) с `ParticipantDeclaration(id: 'edufy:tenant-context', spiVersion: 1, stage: 'product', provides: [new CapabilityId('edufy:tenant-context')], ...)`.
   - **Идентичный allowlist в HTTP и Queue (`EdufyHierarchyExtensionDecoder::allowedCamelKeys()` — никакого `schoolNetworkId` и никаких пропусков `billingMode`!):**

| Ключ в `ExtensionRef::$refs` (camelCase, HTTP & Queue) | Ключ в Edufy Wire (snake_case) | Валидация (обязательна в `validate()`) |
|---|---|---|
| `schoolId` | `school_id` | Канонический UUIDv4/v7 (`/^[0-9a-f]{8}-[0-9a-f]{4}-[47][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD`; если `IsolationIdentity::$namespace === 'school'`, обязан совпадать с `$identity->id`!) |
| `ministryId` | `ministry_id` | Канонический UUIDv4/v7 (если `IsolationIdentity::$namespace === 'ministry'`, обязан совпадать с `$identity->id`!) |
| `regionId` | `region_id` | Канонический UUIDv4/v7 |
| `networkId` | `network_id` | Канонический UUIDv4/v7 *(строго `networkId`, НЕ `schoolNetworkId`!)* |
| `portalId` | `portal_id` | Строка `1..64` байт, `/^[a-z0-9][a-z0-9_-]{0,63}$/D` |
| `ownershipKind` | `ownership_kind` | Строгий allowlist: `public_municipal`, `public_regional`, `public_federal`, `autonomous`, `private` |
| `billingMode` | `billing_mode` | Строгий allowlist: `ministry_delegated`, `delegated_plus_topup`, `self_pay` |
| `serviceContext` | `service_context` | Строгий allowlist: `school_lesson`, `home_homework`, `tutor_workspace`, `portal_commerce`, `platform_admin` |

### 1.4 Реальные точки входа HTTP и Queue (без middleware-антипаттерна)
1. **HTTP-граница (`apps/<service>/public/index.php` и `HttpTestHarness`):**
   - `Tenant\Laravel\Http\ContextRequestBoundary` **оборачивает сам `Illuminate\Contracts\Http\Kernel`** — он **НЕ** вызывается как обычное Laravel middleware!
   - Для обычных JSON/HTML-сервисов вызывается `$boundary->handle($request, $kernel)` → отправка → `terminate()`; для сервисов со streaming/file download (`apps/files`, `apps/public`, `apps/admin`, `apps/student`) обязательно используется **`$boundary->send($request, $kernel)`** (`handle()` намеренно отклоняет `StreamedResponse`/`BinaryFileResponse` исключением `TenantFailure('unsupported_capability')`!).
   - **Порядок выполнения:** `ProcessBoundary::check()` → сброс резидентных `session` stores и `auth` guards → вызов доверенного `$select(Request): Selection` (извлекает контекст **ТОЛЬКО** из аутентифицированного Wire-scope/подписанного маршрута/admission-контекста, **НИКОГДА** из недоверенных клиентских заголовков!) → `$runtime->run($selection, new Purpose('tenant:http'), ...)` → `Kernel::handle` → отправка ответа → `Kernel::terminate` → сверка контекста до/после → `restore()` + `verify()` + `ConnectionHygiene::resetAll($db)`.
   - Повторный вход, исключение внутри контроллера и возврат `StreamedResponse` детерминированно закрывают фрейм и не допускают утечки в следующий запрос того же процесса.
2. **Queue-граница (`Tenant\Laravel\Internal\Queue\QueueEventRegistrar` + `QueueContextBoundary`):**
   - Регистрируется провайдером `tenant-laravel` на событиях `JobProcessing` и `JobAttempted`:
     1. При постановке задачи `ContextDispatcher` замораживает `Selection` + `edufy:hierarchy` через `JsonContextCodec` (`tenant.context/1`) в `ScalarPayload`.
     2. В воркере на `JobProcessing` (**ДО** десериализации/гидратации моделей!): `ConnectionHygiene::resetAll($db)` → `QueueContextBoundary::processing($job)` → проверка `ProcessBoundary` → декодирование `JsonContextCodec` → `TenantRuntime::enter($selection, $purpose)` (активация `EdufyTenantContextFacility` + `CacheFacility`) → fresh handler `admit()`.
     3. На `JobAttempted` (после успеха, релиза или `failed()`): `QueueContextBoundary::finished()` → `TenantRuntime::restore($token)` → `EdufyTenantContextFacility::verify()` → `ConnectionHygiene::resetAll($db)`.
   - **Обязательный тест:** 2 последовательных HTTP-запроса и 2 последовательных queue-джоба разных тенантов (`school:A` → `central` → `school:B`, включая падение первого джоба с исключением) в одном PHP-процессе; проверить отсутствие утечки ключей кэша, `TenantContextResolver::key()`, `EdufyHierarchyContext` и PG session GUC/advisory locks!

### 1.5 Проекция активного `TenantRuntime` в пакеты (Разделение Domain Ref vs Vaulter Host UUID, `A2 #16`)
> **Критично (`A2 #16`):** `Vaulter` в Edufy работает с `VAULTER_HOST_KEYS=uuid` (PostgreSQL `uuid`-колонки!). Поэтому строковый доменный идентификатор `school:<uuid>` / `platform:installation` **НИКОГДА** не записывается напрямую в `uuid`-колонки Vaulter — используются два строго раздельных метода в `EdufyTenantProjection`:
> - **`toDomainTenantRef(TenantKey $key): string`** → `'school:<uuid>'` | `'ministry:<uuid>'` | `'club:<uuid>'` | `'person:<uuid>'` | `'platform:installation'`.
> - **`toVaulterHostUuid(TenantKey $key, string $platformTenantUuid): string`** → строгий 36-символьный lowercase UUID (`$key->id` для `school`/`ministry`/`club`/`person`; детерминированный настроенный UUID установки из `config('files.vaulter.edufy_platform_tenant_uuid')` в `apps/files/config/files.php`, напр. **`00000000-0000-7000-8000-000000000001`**, для `platform`!).

- `Chatom`: читает `TenantRuntime::current()` через `toDomainTenantRef()` (`active` → `"{namespace}:{id}"`, `central` / `single(platform:installation)` → `'platform:installation'`, `missing` → `ScopeRequired`).
- `SocKit`: `EdufySocKitTenantResolver` проецирует через `toDomainTenantRef()` в `InstallationRef` (`school:<uuid>` / `platform:installation`).
- `Vaulter`: `EdufyVaulterTenantResolver` проецирует через **`toVaulterHostUuid()`** в строгий 36-символьный lowercase UUID (отклоняя `missing` с `ScopeRequired`).
- `Billium`: `EdufyCallerContext` + `RlsSessionContext` внутри финансовой транзакции `DatabaseOperationRunner::run()` проецируют `(installation_ref, seller_ref, environment)`.
- `Tariffler`: `space_id` — валидный канонический UUID из `env('TARIFFLER_SPACE_ID', '01920000-0000-7000-8000-000000000001')` (соответствует `trf_spaces.id UUID`, `B2 #20`!) и типизированный `Ref('edufy', <kind>, <uuid>)`.

---

## 2. Классификация школ (`ownership_kind` × `billing_mode`) в `school/SchoolOrg`

### 2.1 Миграция `org_schools`, `OwnerAdmission` и запрет молчаливого муниципального дефолта
Эталон: [examples/migrations/edufy_school_ownership_kind.php](../examples/migrations/edufy_school_ownership_kind.php).

1. **Admission для миграций `school` (устранение отсутствующего `Edufy\Kernel\Admission\OwnerAdmission`):**
   - В `P1.2` создать `modules/school/SchoolOrg/src/Infrastructure/Composition/OwnerAdmission.php` по точному образцу `Billing\Infrastructure\Composition\OwnerAdmission` (`ServiceCatalog::requireCapability($capability, 'school')`).
   - Зарегистрировать capability **`school.migrations.execute`** в `architecture/manifests/capabilities.json` (`available: true`, `owner: "school"`, `reason: "Owner schema installed by tools/bin/db migrate as school_migrator (search_path = own schema)"`).
2. **Колонки `school.org_schools` (без опасного silent default, `A2 #17`):**
   - `billing_classification_status varchar(24) NOT NULL DEFAULT 'pending_classification'` (`CHECK IN ('pending_classification', 'classified')`)
   - `billing_profile_classified_at timestamptz NULL`
   - `ownership_kind varchar(32) NULL` (`CHECK (ownership_kind IS NULL OR ownership_kind IN ('public_municipal', 'public_regional', 'public_federal', 'autonomous', 'private'))`)
   - `billing_mode varchar(32) NULL` (`CHECK (billing_mode IS NULL OR billing_mode IN ('ministry_delegated', 'delegated_plus_topup', 'self_pay'))`)
   - `billing_profile_revision bigint NOT NULL DEFAULT 1 CHECK (billing_profile_revision >= 1)`
   - **Кросс-колоночный `CHECK org_schools_ownership_billing_consistency`:**
     ```sql
     CHECK (
         (
             billing_classification_status = 'pending_classification'
             AND billing_profile_classified_at IS NULL
             AND ownership_kind IS NULL
             AND billing_mode IS NULL
         )
         OR (
             billing_classification_status = 'classified'
             AND billing_profile_classified_at IS NOT NULL
             AND ownership_kind IS NOT NULL
             AND billing_mode IS NOT NULL
             AND (ownership_kind <> 'private' OR billing_mode = 'self_pay')
             AND (ownership_kind NOT IN ('public_municipal', 'public_regional', 'public_federal') OR billing_mode <> 'self_pay')
         )
     )
     ```
   - **Правило backfill до биллинга:** существующие школы после миграции получают `billing_classification_status = 'pending_classification'` (`billing_profile_classified_at IS NULL`), а НЕ молчаливый статус `public_municipal + ministry_delegated`! До явной классификации (`status = 'classified'`, `billing_profile_classified_at IS NOT NULL`) **`Tariffler` / `Billing` ЗАПРЕЩАЮТ любой делегированный расход из бюджета министерства** (`error: school_billing_classification_pending`), не позволяя неклассифицированной частной школе потратить госбюджет!

### 2.2 Полная 15-ячеечная таблица истинности `(ownership_kind × billing_mode)` (`A2 #17`)
Экземплярные (НЕ `static`!) методы на enum (единая таблица истинности для `Spec 02`, `edufy_school_ownership_kind.php` и `P1.2`):
- `SchoolOwnershipKind::isPublic(): bool`, `SchoolOwnershipKind::isCompatibleWith(BillingMode $mode): bool` (используют `$this`!),
- `SchoolBillingMode::assertCompatibleWith(SchoolOwnershipKind $kind): void` — для запрещённых пар (`public_municipal`/`public_regional`/`public_federal` + `self_pay`, а также `private` + `ministry_delegated`/`delegated_plus_topup`) бросает **`IncompatibleSchoolBillingModeException`**! Госшколы, которым нужны дополнительные платные мощности сверх квоты министерства, **обязаны** использовать **`delegated_plus_topup`**!
- `SchoolBillingMode::allowsDelegatedMinistrySpend(SchoolOwnershipKind $kind): bool`, `SchoolBillingMode::requiresSchoolBillingProfile(): bool`.

| № | `ownership_kind` | `billing_mode` | Разрешено (SQL + Domain) | Плательщик базовой квоты | Поведение в `Tariffler` (`FundingMode`) | Требуется `bil_billing_profile` школы | Поведение в `Billium` / `Commerz` |
|---|---|---|---|---|---|---|---|
| 1 | `public_municipal` | `ministry_delegated` | **ДА** | Министерство / муниципалитет (`acct:ministry:<id>`) | Делегированная квота + сублимит школы; `overage = 0` | Нет (счета на министерство) | Школьный портал только для платных кружков родителям |
| 2 | `public_municipal` | `delegated_plus_topup` | **ДА** | База: министерство; сверх базы: школа (`acct:school:<id>`) | Primary: `ministry_pool`; Secondary: `school_topup_pool` (предоплата); опциональный capped overage школы | **ДА** (`state_budget_institution`, Л/С + КБК/ОКТМО) | Школа докупает пакеты кредитов через `Commerz B2B` |
| 3 | `public_municipal` | `self_pay` | **ЗАПРЕЩЕНО** (`CHECK` + Domain) | — | Отклоняется на записи и на расчёте | — | Недопустимо: муниципальная школа не может отключить ведомственную юрисдикцию без смены правовой формы |
| 4 | `public_regional` | `ministry_delegated` | **ДА** | Региональное министерство (`acct:ministry:<id>`) | Делегированная квота региона; `overage = 0` | Нет | Счета на регион/министерство |
| 5 | `public_regional` | `delegated_plus_topup` | **ДА** | База: регион/министерство; сверх базы: школа (`acct:school:<id>`) | Primary: `ministry_pool`; Secondary: `school_topup_pool` | **ДА** (`state_budget_institution`) | B2G/B2B докупки школы |
| 6 | `public_regional` | `self_pay` | **ЗАПРЕЩЕНО** (`CHECK` + Domain) | — | Отклоняется | — | Недопустимо |
| 7 | `public_federal` | `ministry_delegated` | **ДА** | Федеральное ведомство (`acct:ministry:<id>`) | Делегированная федеральная квота; `overage = 0` | Нет | Счета на ведомство |
| 8 | `public_federal` | `delegated_plus_topup` | **ДА** | База: ведомство; сверх базы: школа (`acct:school:<id>`) | Primary: `ministry_pool`; Secondary: `school_topup_pool` | **ДА** (`state_budget_institution`) | Докупки школы по внебюджетным средствам |
| 9 | `public_federal` | `self_pay` | **ЗАПРЕЩЕНО** (`CHECK` + Domain) | — | Отклоняется | — | Недопустимо |
| 10 | `autonomous` | `ministry_delegated` | **ДА** | Учредитель / министерство (`acct:ministry:<id>`) | Делегированная квота учредителя; `overage = 0` | Нет | Счета на учредителя |
| 11 | `autonomous` | `delegated_plus_topup` | **ДА** | База: учредитель; сверх базы: автономное учреждение (`acct:school:<id>`) | Primary: `ministry_pool`; Secondary: `school_topup_pool` | **ДА** (`state_budget_institution`) | Автономное учреждение (174-ФЗ) докупает пакеты самостоятельно |
| 12 | `autonomous` | `self_pay` | **ДА** | Автономное учреждение (`acct:school:<id>`) | `FundingMode::SelfPay` (нулевая делегация министерства!) | **ДА** (`state_budget_institution` / `nonprofit_edu`) | Полная самооплата по 223-ФЗ / внебюджетным средствам |
| 13 | `private` | `ministry_delegated` | **ЗАПРЕЩЕНО** (`CHECK` + Domain) | — | Отклоняется | — | Частная школа не имеет права на делегацию госбюджета |
| 14 | `private` | `delegated_plus_topup` | **ЗАПРЕЩЕНО** (`CHECK` + Domain) | — | Отклоняется | — | Частная школа не имеет права на делегацию госбюджета |
| 15 | `private` | `self_pay` | **ДА** | Частная школа (`acct:school:<id>`) | `FundingMode::SelfPay` (жёстко отсекает любую делегацию министерства в `ResolveCoverage`) | **ДА** (`llc_private` / `nonprofit_edu`) | Полная оплата через `Billium` и `Commerz B2B` |

*(Состояние `billing_classification_status = 'pending_classification'` трактуется отдельно как **блокировка делегированного расхода** до подтверждения одной из 10 разрешённых ячеек.)*

### 2.3 Узкие авторизованные Wire-контракты `School` (без `school.tenants.read`!)
> **Критичное ограничение из реального `SchoolOrg\Presentation\Internal\TenantDirectoryHandlers`:** операция `school.tenants.read` жёстко допускает только `caller->service === 'platform'`, machine grant и `platform` scope (вызов из `commerce` вернёт **`403 Forbidden`**!). `commerce` **НЕ** добавляет `school.tenants.read` в `consumes.http`!

Вместо этого вводятся и расширяются ровно 3 контракта:
1. **`school.structure.read`** (аддитивное N/N-1 расширение `structure.read.response.schema.json`): добавить опциональные поля `ownership_kind`, `billing_mode`, `billing_classification_status`, `billing_profile_classified_at`, `billing_profile_revision` в объект `data.result.school`.
2. **Новая узкая операция `school.billing_profile.read`** (`POST /internal/v1/billing-profile/read`, `kind: "query"`, consumers: `commerce`, `admin`):
   - Авторизация: допускает сервисы из allowlist `['commerce', 'admin']` со `scope.type === 'school'` (`scope.id === payload.school_id`) либо `scope.type === 'platform'` с `purpose === 'billing_profile.read'`.
   - Возвращает строго минимальную проекцию: `{school_id, ownership_kind, billing_mode, billing_classification_status ('pending_classification'|'classified'), billing_profile_classified_at, billing_profile_revision, ministry_id, region_id, network_id, is_active}` (0 PII учеников/учителей!).
3. **Каноническое outbox-событие `school.billing_profile.changed` (v1, producer: `school`):**
   - Единое имя события ВО ВСЕХ ДОКУМЕНТАХ (`00-MASTER-PLAN.md`, `Spec 02`, `Spec 07`, `P1.2`, `P6.1`, `commerce-service.target.json`) — **НИКОГДА `schoolorg.school.billing_profile_changed`!**
   - Публикуется в `SchoolOrg` при каждом изменении `billing_classification_status`, `ownership_kind` или `billing_mode`, атомарно инкрементируя **`billing_profile_revision = billing_profile_revision + 1`** в той же SQL-транзакции!
   - Payload (`additionalProperties: false`): `school_id`, `billing_classification_status`, `billing_profile_classified_at`, `ownership_kind`, `billing_mode`, **`billing_profile_revision`** (`int >= 1`), `changed_at`.
   - Потребитель в `commerce/Billing` (`SchoolBillingProfileChangedConsumer`) хранит `last_applied_billing_profile_revision` в проекции `bil_school_billing_projections` и **идемпотентно отбрасывает запоздалые/устаревшие события** (`$event->revision <= $current->revision`), гарантируя, что старая доставка никогда не вернёт прежнего плательщика!

### 2.4 Права ролей `SchoolOrg` для ИИ-уроков и Vaulter AI (`A4 #2`, `B4 #7`)
- `SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader::roleFor($actorId, $permission)` сохраняет строгую проверку `str_starts_with($permission, 'app.')` (без ослабления).
- В `P1.2` регистрируются разрешения на 6 ролях `modules/school/SchoolOrg/src/Infrastructure/Authorization/`:
  - **`'app.ai.lesson.use'`** — во всех 6 ролях (`StudentRole`, `TeacherRole`, `HomeroomTeacherRole`, `MethodistRole`, `DirectorRole`, `SchoolAdminRole`), чтобы `school.actor_context.resolve` с явным `school_id` возвращал валидную не-`null` роль для учеников и персонала школы при проверке `EdufySpendingAuthorityVerifier::verifySchoolRole()`.
  - **`'app.vaulter.ai.use'`** — в 5 ролях персонала (`TeacherRole`, `HomeroomTeacherRole`, `MethodistRole`, `DirectorRole`, `SchoolAdminRole`; НЕ в `StudentRole`, `ParentRole`, `SecretaryRole`) для делегации запусков Vaulter AI (`P3.5`/`P6.3`).

---

## 3. Реестр юридических лиц и реквизитов РФ (`bil_legal_entities`, `bil_billing_profiles`)

Владелец: **`commerce/Billing`** (PG схема `commerce`, `Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute')`).
Эталон миграции: [examples/migrations/edufy_bil_legal_entities_and_profiles.php](../examples/migrations/edufy_bil_legal_entities_and_profiles.php).

### 3.1 Типизированная валидация банковских и казначейских реквизитов РФ (`RussianRequisitesValidator`, `A2 #18`)
Реализуется в `Billing\Domain\Services\RussianRequisitesValidator`. Единый канонический SQL/Domain enum **`account_kind`** во всех файлах (`Spec 02`, `edufy_bil_legal_entities_and_profiles.php`, `P1.3`):
**`'bank_settlement' | 'treasury_eks' | 'treasury_account' | 'personal_treasury'`**.

> **Защита от SQL `UNKNOWN` bypass (`A2 #18`):** на `bil_billing_profiles` действует явное ограничение **`CHECK ((account_number IS NULL) = (account_kind IS NULL))`** (и `(bik IS NULL) = (account_kind IS NULL)`), поэтому заполненный счёт при `account_kind IS NULL` гарантированно отклоняется на уровне PostgreSQL!

| Поле / `account_kind` | Алгоритм проверки | Формат vs Контрольная сумма | Обязательные позитивные/негативные векторы |
|---|---|---|---|
| **ИНН 10 цифр** (`llc_private`, `nonprofit_edu`, `state_budget_institution`, `ministry_gbs`) | `d[9] = ((2*d[0]+4*d[1]+10*d[2]+3*d[3]+5*d[4]+9*d[5]+4*d[6]+6*d[7]+8*d[8]) % 11) % 10` | **Контрольная сумма** | Позитивный: `7707083893`; негативный: замена 1 цифры ломает ключ |
| **ИНН 12 цифр** (`ip`, `self_employed_npd`, опционально `individual`) | `d[10] = (sum([7,2,4,10,3,5,9,4,6,8]*d[0..9]) % 11) % 10`; `d[11] = (sum([3,7,2,4,10,3,5,9,4,6,8]*d[0..10]) % 11) % 10` | **Контрольная сумма** | Позитивный: `500100732259`; негативный: искажение `d[10]` или `d[11]` |
| **ОГРН (13) / ОГРНИП (15)** | ОГРН: `d[12] = (bcmod(substr(0,12), '11')) % 10`; ОГРНИП: `d[14] = (bcmod(substr(0,14), '13')) % 10` (через `bcmod`, без float!) | **Контрольная сумма** | Позитивные: `1027700132195` (ОГРН), `304500116000157` (ОГРНИП) |
| **`bank_settlement`** (коммерческий р/с + к/с `corr_account_number`) | БИК строго `^04[0-9]{7}$` (9 цифр); `account_number` (20 цифр): ключ ЦБ РФ `substr($bik, 6, 3) . $account_number` (веса 7-1-3, `sum % 10 === 0`); парный `corr_account_number` `^30101[0-9]{15}$`: ключ ЦБ РФ `'0' . substr($bik, 4, 2) . $corr` | **Контрольная сумма ЦБ РФ 7-1-3** | Позитивные: БИК `044525225` + р/с `40702810538000123456` + к/с `30101810400000000225`; негативный: БИК `017003983` с `bank_settlement`, изменение 1 цифры счёта |
| **`treasury_eks`** (Единый казначейский счёт `40102*`) | БИК ТОФК/ЦБ (строго 9 цифр!): `^(?:01[0-9]{7}\|0045[0-9]{5}\|04[0-9]{7})$` (принимает **И** региональный `01*`, **И** московский УФК `004525988`!); 20-цифровой ЕКС `^40102[0-9]{15}$` с ключом ЦБ РФ 7-1-3 по `'0' . substr($bik, 4, 2) . $eks` | **Контрольная сумма ЦБ РФ 7-1-3** | Позитивные (оба обязательны!): **БИК `017003983` + ЕКС `40102810445370000059`** (`'003'` → `0`) И **Москва БИК `004525988` + ЕКС `40102810545370000003`** (`'025'` → `0`)! |
| **`treasury_account`** (казначейский счёт `03*`, Приказ ФК № 21н) | БИК ТОФК (строго 9 цифр!): `^(?:01[0-9]{7}\|0045[0-9]{5})$`; 20-цифровой казначейский счёт **`^(?:03100\|0321[1-6]\|0322[1-6]\|0323[1-6]\|0326[1-6])[0-9]{15}$`** (ключ 7-1-3 к `03*` **не применяется**!) + обязательный парный `eks_account_number`, валидированный как `treasury_eks` для того же БИК! | **Структурный формат + парный ЕКС** | Позитивный: **БИК `017003983` + ЕКС `40102810445370000059` + казначейский `03100643000000018500`** и Москва `004525988` + `40102810545370000003` + `03100643000000018500`; негативные: запрещённый префикс `03999...`, `account_kind IS NULL` при непустом `account_number`, отсутствие `eks_account_number` |
| **`personal_treasury`** (лицевой счёт в ФК/финоргане) | `treasury_personal_account`: **`^[0-9A-Za-z]{11,20}$`**; обязательно в паре с валидными `account_number` (`treasury_account`) и `eks_account_number` (`treasury_eks`) и БИК ТОФК `^(?:01[0-9]{7}\|0045[0-9]{5})$` | **Формат + парные казначейский/ЕКС** | Позитивный: Л/С `20736U12345` + `treasury_account` + `treasury_eks`; негативный: пустой Л/С или длина `< 11` / `> 20` |
| **КПП, КБК, ОКТМО, ИКЗ** | КПП: `^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$`; КБК: `^[0-9]{20}$`; ОКТМО: `^([0-9]{8}\|[0-9]{11})$`; ИКЗ: `^[0-9]{36}$` | **Формат (без контрольного разряда)** | Негативные тесты проверяют нарушения длины, алфавита и обязательности по `entity_kind` |

### 3.2 Жизненный цикл, оптимистическая блокировка, запрет самоверификации и единая RBAC-матрица (`A2 #18`)
> **Важно:** K1 (`identity.assert_canonical_reference_v1`) гарантирует только каноничность UUID пользователя, но **НЕ авторизует** актора на чтение или изменение банковских реквизитов!

1. **Единая матрица авторизации (`BillingProfileAuthorizer`, идентична в `Spec 02` и `P1.3`; выполняется СТРОГО ДО idempotency replay и входит в `authorization_binding`):**

| Роль актора | Права `read` / `upsert` (`draft`) | Права `verify` (`draft → verified`) / `archive` | Жёсткие ограничения |
|---|---|---|---|
| **`platform_finance_admin`** | Read / write любой `bil_legal_entities` / `bil_billing_profiles` | Verify / suspend / archive любой сущности | Запрет самоверификации: **`verified_by !== updated_by && verified_by !== created_by`** |
| **`ministry_finance_officer`** | Read / write собственного `ministry`-юрлица + read подведомственных **госшкол** строго в пределах своего `ministry_id` (проверка через **`school.billing_profile.read`**!) | Verify подведомственных **госшкол** строго в пределах своего `ministry_id` | Нет доступа к частным школам, школам других министерств, репетиторам и физлицам; запрет самоверификации (`verified_by !== updated_by && verified_by !== created_by`) |
| **`school_finance_admin`** | Read / write `draft` строго для своего `school_id` | **Не имеет права** на `verify` (self-verify запрещён!) | Только свой `school_id`; `verified_by !== updated_by && verified_by !== created_by` |
| **`individual` (`parent` / `student` ТОЛЬКО!)** | Self-service создание и редактирование собственного профиля физлица (`actor_id === owner_id`) | Статус **`active_individual`** (освобождён от корпоративной B2B-верификации; **0 B2B закрывающих актов**!) | **НИКОГДА** не применяется к частному репетитору (`tutor`) или юридическим лицам! |
| **Частный репетитор (`tutor`: `self_employed_npd` / `ip` / `llc_private`)** | Read / write `draft` собственного профиля (`actor_id === owner_id`) | **ВСЕГДА** требует платформенной верификации **`platform_finance_admin`** (`verified_by !== actor_id && verified_by !== owner_id && verified_by !== updated_by`) | БД-чек `bil_legal_entities_tutor_cannot_be_individual_chk` запрещает репетитору `entity_kind = 'individual'` и статус `active_individual`! |

2. **Конечный автомат статусов `bil_legal_entities.status`:**
   - `active_individual`: исключительно для `entity_kind = 'individual'` у `parent`/`student` (B2C чеки 54-ФЗ, без B2B закрывающих актов).
   - `draft → verified`: только после прохождения `RussianRequisitesValidator` + полноты `DocumentProfile::$requiredFields` + запрета самоверификации (`verified_by !== created_by && verified_by !== updated_by && verified_by !== owner_id`).
   - `verified → suspended` (блокирует новые счета/выплаты, сохраняя существующие обязательства) ↔ `verified` (повторная верификация).
   - `draft | active_individual | verified | suspended → archived` (терминальное состояние; допустимо только при отсутствии незакрытых платежей/выплат в `draft`/`pending` статусе).
   - **Конкурентный `upsert` и `expected_version`:**
     - Каждое обновление требует `expected_version` (при несовпадении — `409 Conflict`, `error_code: 'billing.legal_entity_version_conflict'`), транзакционно инкрементирует `version = version + 1` и обновляет `updated_by`.
     - Конфликт по `UNIQUE (owner_type, owner_id) WHERE status IN ('draft', 'active_individual', 'verified', 'suspended')` разрешается внутри транзакции под `SELECT ... FOR UPDATE` (или возвратом `409` при одновременном создании разными `operation_id`).
   - **Архивация и повторное использование `billium_account_ref`:**
     - `billium_account_ref` (`acct:<owner_type>:<owner_id>`) уникален среди **активных** профилей: `UNIQUE (billium_account_ref) WHERE archived_at IS NULL`.
     - При архивации старого юрлица (например, реорганизация школы или смена ИП) старый `bil_billing_profiles` получает `archived_at = clock_timestamp(), is_default = false`, а новый профиль того же владельца в той же транзакции получает `acct:<owner_type>:<owner_id>`. Все ранее выпущенные документы Billium хранят замороженные `sellerSnapshot`/`buyerSnapshot` и не затрагиваются!

### 3.3 Маппинг в `Billium\Documents\Data\DocumentProfile::$requiredFields`
В `Billium` (`Billium\Documents\Data\DocumentProfile`) список обязательных полей задаётся на уровне зарегистрированного `DocumentProfile` (`$requiredFields`). `Billing` при сборке `sellerSnapshot` / `buyerSnapshot` из `bil_legal_entities` + `bil_billing_profiles` гарантирует покрытие всех ключей каждого зарегистрированного RU-профиля:

| Профиль `DocumentProfile::$profileRef` | `entity_kind` | `requiredFields` (гарантируемые ключи snapshot) |
|---|---|---|
| `ru_b2g_44fz` | `ministry_gbs`, `state_budget_institution` | `legal_name`, `inn`, `kpp`, `legal_address`, `bik`, `bank_name`, `account_number` (`treasury_account`), `eks_account_number` (`treasury_eks`), `treasury_personal_account`, `oktmo`, `tax_regime`, `signatory_name`, `signatory_title`, `signatory_basis` *(+ опционально `kbk`, `ikz`, `contract_number`, `contract_date`)* |
| `ru_b2b_org` | `llc_private`, `nonprofit_edu` | `legal_name`, `inn`, `kpp`, `ogrn`, `legal_address`, `bik`, `bank_name`, `account_number` (`bank_settlement`), `corr_account_number` (`30101*`), `tax_regime`, `signatory_name`, `signatory_title`, `signatory_basis` *(+ `edu_license_number`, `edu_license_issued_at` при `vat_exempt_edu_149`)* |
| `ru_ip_entrepreneur` | `ip` | `legal_name`, `inn`, `ogrn`, `legal_address`, `bik`, `bank_name`, `account_number` (`bank_settlement`), `corr_account_number` (`30101*`), `tax_regime` |
| `ru_npd_self_employed` | `self_employed_npd` | `legal_name`, `inn`, `tax_regime`, `contact_email` |
| `ru_b2c_individual` | `individual` | `legal_name`, `contact_email` |

---

## 4. Единая каноническая таблица субъектов, плательщиков и scopes (`A2 #16`)

> **Неизменные инварианты `TenantKey::TYPES` и `Selection` (`A2 #16`):**
> 1. `TenantKey::TYPES = ['school', 'ministry', 'club', 'person', 'platform']` — **НЕ расширяется!** Значения `region:`, `network:` и `tutor_workspace` **НИКОГДА** не передаются в `TenantKey` или `IsolationIdentity::$namespace`!
> 2. **`Tenant\Data\Context\Selection::central(ProfileRef $profile)` НЕ принимает `$extensions` (`Selection.php:36`)!** Поэтому `region` и `school_network` **НИКОГДА** не запускаются через `Selection::central()` с расширениями — для них используются исключительно:
>    - **`Selection::tenant(new IsolationIdentity('ministry', $ministryUuid), $profile, [$hierarchyExt])`** (под юрисдикцией министерства), либо
>    - **`Selection::single(new IsolationIdentity('platform', 'installation'), [$hierarchyExt])`** (для регионального/сетевого обзора `platform_admin`, проецируемого в `TenantKey::platform()` с сохранением `edufy:hierarchy`!).
> 3. `tutor_workspace` — это строго значение `serviceContext` (в `edufy:hierarchy` и `ai.runs.request`), работающее под `TenantKey('person', $tutorUserUuid)`.
> 4. Для PostgreSQL `uuid`-колонок Vaulter (`VAULTER_HOST_KEYS=uuid`) используется строго `EdufyTenantProjection::toVaulterHostUuid()` (36-char lowercase UUID), а НЕ `toDomainTenantRef()` (`school:<uuid>` / `platform:installation`)!

| Сущность Edufy | Источник истины | `TenantKey` (строго из 5 типов!) | `Selection` + `edufy:hierarchy` refs | `Tariffler\Core\Data\Ref` | `Billium` `billingAccountRef` / `sellerRef` | `Commerz` `CustomerRef` / `SellerRef` | `toDomainTenantRef()` / `toVaulterHostUuid()` |
|---|---|---|---|---|---|---|---|
| Платформа Edufy (продавец) | `platform` | `TenantKey::platform()` | `Selection::central($profile)` или `Selection::single('platform','installation', [serviceContext:'platform_admin'])` | `Ref('edufy', 'platform', 'installation')` | `sellerRef`: **`seller:edufy_platform`**; внутренний `billingAccountRef`: **`acct:platform_seller:<uuid>`** | **`seller:edufy_platform`** | `platform:installation` / `00000000-0000-7000-8000-000000000001` |
| Министерство образования | `government.org_ministries` | `new TenantKey('ministry', $uuid)` | `Selection::tenant(ministry,$uuid)` + `ministryId: $uuid` | `Ref('edufy', 'ministry', $uuid)` | `acct:ministry:<uuid>` | `b2b_unit:ministry:<uuid>` | `ministry:<uuid>` / `<uuid>` |
| Регион / Область | `government.org_regions` | `ministry:<ministry_uuid>` *(или `TenantKey::platform()` через `Selection::single`)* | `Selection::tenant(ministry,$mId,[regionId:$rId])` или `Selection::single('platform','installation',[regionId:$rId])` | `Ref('edufy', 'region', $uuid)` | `acct:region:<uuid>` | `b2b_unit:region:<uuid>` | `ministry:<mId>` или `platform:installation` / `<mId>` или `platform_uuid` |
| Школьная сеть | `school.org_school_networks` | `ministry:<ministry_uuid>` *(или `TenantKey::platform()` через `Selection::single`)* | `Selection::tenant(ministry,$mId,[networkId:$nId])` или `Selection::single('platform','installation',[networkId:$nId])` | `Ref('edufy', 'school_network', $uuid)` | `acct:school_network:<uuid>` | `b2b_unit:network:<uuid>` | `ministry:<mId>` или `platform:installation` / `<mId>` или `platform_uuid` |
| Школа (гос / авт. / частная) | `school.org_schools` | `new TenantKey('school', $uuid)` | `Selection::tenant(school,$uuid)` + `schoolId`, `ownershipKind`, `billingMode` | `Ref('edufy', 'school', $uuid)` | `acct:school:<uuid>` / `seller:school:<uuid>` | `b2b_unit:school:<uuid>` / `seller:school:<uuid>` | `school:<uuid>` / `<uuid>` |
| Класс | `school.org_classes` | `new TenantKey('school', $schoolUuid)` | `Selection::tenant(school,$schoolUuid)` + `schoolId` | `Ref('edufy', 'class', $uuid)` | *(наследует плательщика школы)* | — | `school:<school_uuid>` / `<school_uuid>` |
| Кружок / Клуб | `school.org_clubs` | `new TenantKey('club', $clubUuid)` *(или `school:<id>`)* | `Selection::tenant(club,$clubUuid)` + `schoolId` | `Ref('edufy', 'club', $clubUuid)` | *(наследует плательщика школы)* | — | `club:<club_uuid>` / `<club_uuid>` |
| Учитель / Школьный репетитор (`school_tutor`) | `school.idt_school_staff` + `identity.users` | `new TenantKey('school', $schoolUuid)` | `Selection::tenant(school,$schoolUuid)` + `schoolId`, `serviceContext: 'school_lesson'` | `Ref('edufy', 'school_staff', $userUuid)` | *(плательщик школы)* | `customer:user:<uuid>` | `school:<school_uuid>` / `<school_uuid>` |
| Частный репетитор (`private_tutor`) | `identity.users` + `Marketplace\Contracts\AuthorStanding` + `bil_legal_entities` | `new TenantKey('person', $userUuid)` | `Selection::tenant(person,$userUuid)` + `serviceContext: 'tutor_workspace'` | `Ref('edufy', 'tutor', $userUuid)` | `acct:tutor:<uuid>` / `seller:tutor:<uuid>` | `seller:tutor:<uuid>` / `customer:user:<uuid>` | `person:<uuid>` / `<uuid>` |
| Родитель | `identity.users` + `idt_parent_links` | `new TenantKey('person', $userUuid)` | `Selection::tenant(person,$userUuid)` + `serviceContext: 'home_homework'` | `Ref('edufy', 'parent', $userUuid)` | `acct:parent:<uuid>` | `customer:user:<uuid>` | `person:<uuid>` / `<uuid>` |
| Ученик | `identity.users` + `idt_school_enrollments` | `new TenantKey('school', $schoolUuid)` (`school_lesson`) **или** `new TenantKey('person', $studentUuid)` (`home_homework`) | `schoolId` (только в `school_lesson`), `serviceContext` | `Ref('edufy', 'student', $userUuid)` | *(школа в `school_lesson`; родитель в `home_homework`)* | `customer:user:<uuid>` | `school:<uuid>` / `<uuid>` или `person:<uuid>` / `<uuid>` |

### 4.1 Недвусмысленные правила квалификации сегментов (`ActorSegmentResolver`) и шов `Marketplace`
1. **Зависимость от `Marketplace` через явный порт владельца:** `Billing` **НЕ** обращается напрямую к таблице `mkt_author_profiles`! В `modules/commerce/Marketplace/src/Contracts/` расширяется/используется публичный контракт `Marketplace\Contracts\AuthorStanding` (добавляется метод `verifiedProfileForUser(string $userId): ?AuthorProfileStanding` или отдельный `AuthorStandingReader`), и `Billing` подключает `edufy/marketplace` только через `Contracts` (проходит Deptrac!).
2. **Строгое требование для `private_tutor` (И, а НЕ «и/или»!):**
   - Сегмент `private_tutor` присваивается **ТОЛЬКО** взрослому пользователю (`age >= adult_age_years` из `identity.principal.resolve`), у которого **ОДНОВРЕМЕННО** выполнены оба условия:
     1. Активный подтверждённый профиль автора (`AuthorStanding::verifiedProfileForUser($userId)` → `status === 'verified'`), **И**
     2. Подтверждённое юрлицо/статус в `bil_legal_entities` (`status === 'verified'` и `entity_kind IN ('self_employed_npd', 'ip', 'llc_private')`).
   - Если хотя бы одно из двух доказательств отсутствует или `suspended`/`draft` — квалификация `private_tutor` **отказывает fail-closed** (`segment_evidence_incomplete`), не допуская ни коммерческих продаж от имени репетитора, ни репетиторских тарифов!
3. **Приоритет ролей и частичное преобразование при двойных ролях:**
   - Пользователь, одновременно являющийся `school_staff` и `private_tutor` (или `parent`), **никогда** не смешивает контуры оплаты: выбор сегмента строго детерминирован явным `service_context` запроса:
     - `service_context = 'school_lesson'` → проверяется активная запись `school.actor_context.resolve` для указанного `school_id` → сегмент `school_staff` / `school_tutor` / `student_school`; при отсутствии членства в `school_id` — отказ `403` (без fallback в личный кошелёк!).
     - `service_context = 'tutor_workspace'` → проверяется полное доказательство `private_tutor` (verified author **AND** verified legal entity) → плательщик `acct:tutor:<user_id>`; при неполном доказательстве — отказ `403`.
     - `service_context = 'home_homework'` → проверяется `identity.guardianship.read` (для несовершеннолетнего) или совершеннолетие → плательщик `acct:parent:<guardian_id>` (или `acct:student:<user_id>` для взрослого).
     - `service_context = 'platform_admin'` → проверяется `identity.global_grants.evaluate` → `TenantKey::platform()`.
   - При недоступности любого обязательного источника доказательств (`identity`, `school`, `government`, `AuthorStanding`) резолвер **падает fail-closed** (`CapabilityUnavailable`), не подменяя сегмент на дефолтный.
