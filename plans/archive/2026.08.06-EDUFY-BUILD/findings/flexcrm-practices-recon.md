---
type: finding
plan: 2026.08.06-EDUFY-BUILD
created: 2026-08-06
source: flexcrm READ-ONLY
---

# Разведка практик FlexCRM для Edufy (READ-ONLY)

> Все пути абсолютные либо относительно корня соответствующей репы, обозначенной явно.
> Репы: `~/projects/flexcrm` (app-легаси/референс), `~/projects/packages/corex` (монорепо ядра),
> `~/Vaults/Brain/plans/archive/FLEX-CODE` (закрытая план-волна кодовой архитектуры).
> Правило отчёта: где источник не найден — написано «не найдено», без домысливания.

---

## 1. Анатомия модуля FlexCRM (факт)

### 1.1 Живой код — что реально на диске

`~/projects/flexcrm/modules/` содержит РОВНО три модуля, и они минимальны:

```
modules/Crm/src/CrmServiceProvider.php
modules/Crm/src/Models/{Company,Department,Employee,Project,ProjectParticipant}.php
modules/Documents/src/DocumentsServiceProvider.php
modules/Documents/src/Actions/{CreateDocumentVersionAction,MarkDocumentCollaboratorOfflineAction,StoreDocumentStateFromHocuspocusAction}.php
modules/Documents/src/Models/{Collaborator,Comment,Document,State,Version}.php
modules/Tasks/src/TasksServiceProvider.php
modules/Tasks/src/Models/{Process,ProcessStage,Task,TaskParticipant}.php
```

**Каталогов `Contracts/`, `Data/`, `Events/`, `Policies/`, `Repositories/`, `Http/` в живых модулях НЕТ** —
только `Models/` (все три) и `Actions/` (только `Documents`). То есть эталонное дерево из спек в app-репе
FlexCRM **не материализовано**; модули — это фактически «namespace-переезд моделей из `app/Models/*`»
(зафиксировано прямо в докблоках провайдеров, см. ниже).

### 1.2 Подключение в composer.json — точные строки

`~/projects/flexcrm/composer.json`, секция `autoload.psr-4`:

```json
"autoload": {
    "psr-4": {
        "App\\": "app/",
        "Crm\\": "modules/Crm/src/",
        "Documents\\": "modules/Documents/src/",
        "Tasks\\": "modules/Tasks/src/",
        "Database\\Factories\\": "database/factories/",
        "Database\\Seeders\\": "database/seeders/"
    }
}
```

### 1.3 Регистрация ServiceProvider

`~/projects/flexcrm/bootstrap/providers.php` — явный список, БЕЗ автодискавери:

```php
use Crm\CrmServiceProvider;
use Documents\DocumentsServiceProvider;
use Tasks\TasksServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    FortifyServiceProvider::class,
    TypeScriptTransformerServiceProvider::class,
    CrmServiceProvider::class,
    TasksServiceProvider::class,
    DocumentsServiceProvider::class,
];
```

### 1.4 Конвенция, зафиксированная в самом коде

`~/projects/flexcrm/modules/Crm/src/CrmServiceProvider.php` — докблок эталонного модуля (дословно):

> - корень: `modules/<Name>/`, namespace = имя модуля БЕЗ префикса (`App\`/`Modules\`) — здесь `Crm\`;
> - PSR-4 на модуль в корневом composer.json: `"Crm\\": "modules/Crm/src/"`;
> - структура: `modules/Crm/src/{Models,Actions,Data,Events,Policies,Repositories,Http}`;
> - провайдер `<Name>ServiceProvider` регистрируется в `bootstrap/providers.php`;
> - опционально: `modules/Crm/{routes.php, database/migrations}`;
> - доменные модели наследуют corex `BaseModel`/`TenantModel` (ULID/tenant), Money через `MoneyCast`.

Публичная поверхность модуля в живом коде = **регистрация сущностей в морф-карте**
(`EntityRegistry::register(Company::class, metadata: ['alias' => 'crm_company'])` и т.д. в `boot()`);
маршруты и миграции закомментированы («раскомментировать, когда появятся»).
`DocumentsServiceProvider` — пустые `register()`/`boot()`; в его докблоке прямо сказано:
«HTTP/Actions/Policies домена пока остаются в `app/`».

### 1.5 Эталонное дерево из спек (то, что ПРОЕКТИРОВАЛОСЬ)

Два уровня канона, оба в `~/projects/flexcrm/plans/flex/30_blueprints/`:

**C-01 §3 «Структура пакета — эталонное дерево»** (`C-01_code-conventions.md:85`) — для любого
`corex/*`/`flex/*` пакета:

```
packages/<name>/
├── src/
│   ├── <Name>ServiceProvider.php      # final class, единственная точка входа пакета
│   ├── Contracts/                     # ЕДИНСТВЕННОЕ место интерфейсов пакета, без суффикса
│   ├── Data/                          # typed DTO (spatie/laravel-data, суффикс *Data)
│   ├── Enums/  Events/  Actions/  Models/  Concerns/  Support/
├── config/<name>.php                  # config В КОРНЕ пакета (Sylius-принцип)
├── database/{factories,migrations}/
├── routes/{api.php,web.php}
├── tests/{TestCase.php,Pest.php,Unit/,Feature/}
├── composer.json · phpstan.neon · PACKAGE.md
```

**C-02 §2 «Дерево файлов — эталонный модуль»** (`C-02_module-anatomy.md:40`) — добавляет поверх C-01:

- `src/<Name>Manifest.php` — `final class extends CorexModule`, «module.json уровня»;
- `src/Lifecycle/` — реализации `EnableHook`/`DisableHook`/`PurgeHook`;
- `src/Extend/` — классы-РЕАЛИЗАЦИИ, на которые ссылаются extender-декларации из манифеста
  (сами декларации инлайн в манифесте, по файлам не разносятся);
- `src/Filament/{Resources,Pages,Widgets}` — свои ресурсы;
- `src/Http/{Controllers,Requests,Resources}` — `Resources/` = JsonResource, **не путать с `Data/`**;
- явное разведение **Actions vs Services**: `Actions/` = единственная публичная точка входа снаружи
  (одна операция, один verb-класс, **без суффикса `Action`**); `Services/` = внутренняя логика,
  разделяемая несколькими Actions/хуками, снаружи модуля не вызывается (`C-02_module-anatomy.md:112-123`).

`composer.json` модуля-пакета (`C-02_module-anatomy.md:188`):

```json
{
    "name": "corex/delivery",
    "type": "corex-module",
    "extra": {
        "corex": { "module": "Corex\\Delivery\\DeliveryManifest" },
        "laravel": { "providers": ["Corex\\Delivery\\DeliveryServiceProvider"] }
    },
    "autoload": { "psr-4": { "Corex\\Delivery\\": "src/" } }
}
```

**Что регистрирует ServiceProvider, что — Manifest** (`C-02_module-anatomy.md:220`, таблица):
провайдер — ТОЛЬКО DI-биндинги, publish конфига, artisan-команды, view-namespace;
манифест — extenders, lifecycle-хуки, settings-дефолты, feature-флаги, editions.
Миграции не регистрируются нигде — путь `database/migrations/` фиксирован конвенцией и
автообнаруживается `ModuleLifecycle::enable()`. Решение C-02 §4: собственный
`AddonServiceProvider`-базовый класс **не заводится** — `final class extends Illuminate\Support\ServiceProvider`.

### 1.6 Реальная реализация модульного слоя — в corex, не в flexcrm

Модульная система физически живёт в `~/projects/packages/corex/packages/modules/src/`
(78 файлов), и она РЕАЛИЗОВАНА, в отличие от app-модулей flexcrm:

- `CorexModule.php` (abstract, `manifest(): Manifest`), `Manifest.php` (fluent, валидирует
  composer-name регулярным выражением и `tablePrefix` паттерном `/^[a-z]{2,3}$/`);
- `Extend/` — ровно 8 extender'ов + маркер `Extender.php`: `Entity`, `EntityField`, `Permissions`,
  `Api`, `Filament`, `Menu`, `Routes`, `Workflow`;
- `Compiler/` — `RegistryCompiler`, `CompilationValidator`, `PipelineStages` (порядок стадий вынесен
  в одну константу `PipelineStages::ORDER`, чтобы компилятор и валидатор не разъезжались);
- `Lifecycle/DatabaseModuleLifecycle.php`, `Enums/ModuleState.php`, `Exceptions/InvalidStateTransitionException.php`;
- `Discovery/ModuleDiscovery.php` — читает `vendor/composer/installed.json` (`extra.corex.module`);
- `PHPStan/Rules/` — 11 собственных правил-guardrails (см. §5).

**Но:** ни один реальный пакет ещё не является модулем. `grep "extends CorexModule"` по
`~/projects/packages/corex/packages/` даёт **ноль** попаданий — только тестовые стабы
(`tests/Stubs/Lifecycle/Stub*Module.php`). Все шесть пакетов объявлены `"type": "library"`,
ни один — `"type": "corex-module"`. `flex/crm` регистрирует сущности императивно в
`CrmServiceProvider::register()` через `ArrayEntityRegistry` + `EntityDefinition`, а не через манифест.

---

## 2. Расхождение папка/namespace (вердикт-вход)

### 2.1 Факты стороны FlexCRM

| Факт | Значение | Источник |
|:--|:--|:--|
| Каталог модулей | `modules/` — **строчными** | `~/projects/flexcrm/modules/` |
| Имя модуля | `Crm`, `Documents`, `Tasks` — **PascalCase** | там же |
| Подкаталог кода | `src/` | `modules/Crm/src/` |
| PSR-4 (точная строка) | `"Crm\\": "modules/Crm/src/"` | `~/projects/flexcrm/composer.json`, `autoload.psr-4` |
| Namespace-корень | **голое имя модуля**, без префикса `App\`/`Modules\` | `namespace Crm;` в `CrmServiceProvider.php` |
| Явное правило | «namespace = имя модуля БЕЗ префикса (`App\`/`Modules\`)» | докблок `modules/Crm/src/CrmServiceProvider.php` |
| Регистрация провайдера | ручной список в `bootstrap/providers.php` | там же |
| В пакетах corex | `packages/<name>/src/` — **строчными**, namespace `CoreX\`/`Flex\Crm\` | `~/projects/packages/corex/packages/core/composer.json` (`"CoreX\\": "src/"`), `packages/crm/composer.json` (`"Flex\\Crm\\": "src/"`) |

### 2.2 Факты стороны Edufy

ADR/D18 Edufy предписывает `Modules/<Name>/src` + namespace `<Name>\`.

### 2.3 Вердикт

**Единственное фактическое расхождение — регистр буквы каталога:** `modules/` (Flex) vs `Modules/` (Edufy).
Namespace-схема у Edufy и FlexCRM **совпадает буквально**: корень = голое имя модуля (`Crm\`, `Documents\`),
без префикса. То есть Edufy D18 не конфликтует с практикой Flex, он её воспроизводит.

**Аргументы за `modules/` (Flex-вариант):**
- совпадает с уже действующим `packages/` в corex — единый «строчный» стиль каталогов верхнего уровня рядом с `app/`, `config/`, `database/`, `routes/`;
- FlexCRM это уже сделал и не поменял за год — прецедент;
- меньше риска на case-insensitive ФС (macOS): `Modules` vs `modules` в git при переименовании даёт классический «git не видит изменения регистра».

**Аргументы за `Modules/` (Edufy D18):**
- каталог 1:1 совпадает с PascalCase имени модуля и корнем namespace — визуальный маппинг «путь = namespace» без ментального перевода;
- де-факто стандарт экосистемы Laravel-модулей (`nwidart/laravel-modules` использует `Modules/`), меньше трения для новых людей и AI-агентов, обученных на этом корпусе.

**Что ломается при смене (Edufy → `modules/`):**
- строки PSR-4 в `composer.json` (N записей, по одной на модуль) + `composer dump-autoload`;
- все hardcoded-пути в конфигах/скриптах/CI, ссылающиеся на `Modules/`;
- при переименовании на case-insensitive ФС — обязательный двухшаговый `git mv Modules modules_tmp && git mv modules_tmp modules`;
- **namespace НЕ ломается** (он от каталога не зависит при явной PSR-4-записи).

**Рекомендация:** менять нечего — расхождение косметическое, а не архитектурное. Edufy оставляет
`Modules/<Name>/src` + `<Name>\`; практика Flex подтверждает правильность решения «namespace без префикса»
(это единственная содержательная часть D18, и она валидирована живым кодом).

---

## 3. corex: доступен ли Edufy

### 3.1 Как corex подключён во flexcrm — факты

`~/projects/flexcrm/packages/` — это **симлинки**, не вендоренный код:

```
azguard -> ../../packages/azguard
corex   -> ../../packages/corex
vaulter -> ../../packages/vaulter
```

`~/projects/flexcrm/composer.json`, `repositories[]`:

```json
{
    "type": "path",
    "url": "packages/corex/packages/core",
    "options": { "symlink": true }
}
```

`require`: `"corex/core": "@dev"`, плюс `"minimum-stability": "dev"`, `"prefer-stable": true`.
То есть **path-repo через симлинк на соседний каталог рабочей машины** — не VCS, не Packagist.

### 3.2 Что такое corex — паспортные факты

| Поле | Значение | Источник |
|:--|:--|:--|
| Монорепо | `"name": "corex/monorepo"`, `"type": "project"`, `"private": true`, `"license": "MIT"` | `~/projects/packages/corex/composer.json` |
| Лицензия файла | MIT License, Copyright (c) 2026 Dmitry Vostrikov | `~/projects/packages/corex/LICENSE` |
| PHP | `"php": "^8.3"` (root) | там же |
| Внутренние repositories | `{"type": "path", "url": "packages/*"}` | там же |

Пакеты монорепо (`~/projects/packages/corex/packages/*/composer.json`), все `"type": "library"`, все MIT:

| composer name | Что даёт |
|:--|:--|
| `corex/core` | Ядро: `Contracts/` (13 интерфейсов), BaseModel (ULID/UUID), `Registry` (морф-карта), `Tenancy`, `Settings`, `Audit`, `Money` (brick/money), `Features` (feature flags), `Departments`, `PubSub`, `Events` (DomainEvent) |
| `corex/modules` | Модульная система: `Manifest`, `CorexModule`, 8 extenders, `RegistryCompiler`, lifecycle-FSM, `ModuleDiscovery`, 11 PHPStan-правил |
| `corex/auth` | Мост авторизации поверх AzGuard (tenant-boundary, entity-context, Blade-директивы) |
| `corex/tenancy` | Физическая DB-per-account tenancy поверх `stancl/tenancy` v4 |
| `flex/crm` | CRM-модуль: pipelines/stages/deals (namespace `Flex\Crm\`) |
| `corex/tasks` | Процессы/стадии/задачи/проекты |

`corex/core` объявляет автозагрузку провайдера через `extra.laravel.providers: ["CoreX\\CoreServiceProvider"]`
и зависит только от `illuminate/*` + `brick/money` — то есть **сам по себе агностичен**.

### 3.3 Прямой ответ: может ли Edufy взять corex как зависимость

**Да — технически может, тремя способами, но с оговорками, каждая из которых зафиксирована документально.**

1. **Path-repo с симлинком** (ровно как flexcrm) — работает сегодня, ноль настройки, но привязывает
   Edufy к конкретной раскладке каталогов машины разработчика и делает `composer.lock` непереносимым
   на CI/прод без того же дерева.
2. **VCS-repo на git-репозиторий corex** — легально (MIT), но **тегов нет ни одного**:
   зафиксировано в `~/projects/flexcrm/plans/FLEX-2/findings/P6-implementation-map.md` §1
   («Теги corex: `git tag -l` пусто (нет ни одного релиза)»). Значит только `dev-master`/`@dev`,
   без SemVer-пиннинга; монорепо не разбито на per-package зеркала — ADR-002 split-зеркала
   (`splitsh-lite`) числятся в очереди «спека требует — кода ещё нет»
   (`~/projects/packages/corex/docs/dev-doctrine.md` §7).
3. **Packagist — НЕТ.** Решение D-003 (`~/projects/flexcrm/plans/flex/10_decisions/D-003_naming.md`):
   «Дистрибуция — **НЕ публичный Packagist/Private Packagist**, а собственный composer-репозиторий
   (satis/Anystack-паттерн) + license key как composer-credential». Свой реестр — не поднят
   (см. C-05 §2 `~/projects/flexcrm/plans/flex/30_blueprints/C-05_distribution-install.md:53` — спека токенов
   `auth.json` есть, инфраструктуры нет).

**Блокирующие дефекты по пакетам (не домыслы — цитаты аудита
`~/projects/packages/corex/plans/archive/COREX-CORE/findings/quality-audit-2026-07-18.md`):**

- **A2, Blocker:** `corex/auth` жёстко требует `axioma-studio/azguard-core` — приватный сиблинг-репозиторий,
  подключаемый path-репозиторием «три каталога наружу от монорепо corex». Цитата аудита: «the package cannot
  install at all outside the author's own machine». → **Edufy НЕ может взять `corex/auth`.**
- **A6, Major:** `corex/tenancy` объявляет `php: ^8.4`, тогда как `corex/core` и root — `^8.3`; на PHP 8.3
  `composer require corex/core corex/tenancy` конфликтует.
- **A5, Major:** публичная поверхность `corex/modules` до сих пор Flex-брендирована: конфиг
  `config/flex-modules.php`, env `FLEX_MODULES_*`, artisan `flex:modules:compile/repair`, publish-теги
  `flex-modules-*`, кеш `bootstrap/cache/flex_modules.php`. Для Edufy это значит: подключив `corex/modules`,
  вы получаете в свой `.env` и деплой-скрипты идентификаторы `FLEX_*`, переименование которых позже —
  breaking change. (Часть переименований уже сделана — `docs/dev-doctrine.md` §3 фиксирует канон
  `corex:modules:*`/`COREX_MODULES_*`; состояние на момент разведки — смешанное.)

**Практический вердикт для Edufy:** реалистично взять `corex/core` (агностичен, MIT, зависит только от
illuminate + brick/money) и, при желании модульной системы, `corex/modules` — **path- или VCS-репозиторием
c `@dev`, без SemVer-гарантий**. `corex/auth` — недоступен. `corex/tenancy` — не нужен (Edufy = одна БД).
Альтернатива, которую диктуют факты: **не брать зависимость, а перенести паттерны** (см. §8).

---

## 4. Контракты и доменные события — ГОТОВЫЙ ПАТТЕРН

### 4.0 Дисклеймер терминологии

`~/projects/flexcrm/docs/dev/contracts-workflow.md` — это **НЕ про доменные контракты**. Это поток
backend→frontend: DTO/Data/Resource с `#[TypeScript]` → `php artisan typescript:transform` →
`resources/types/generated.d.ts` + `php artisan wayfinder:generate` → `resources/js/wayfinder/*`.
Единственное, что оттуда применимо к Edufy — дисциплина «сгенерированные артефакты руками не правят»
и обязательный ре-ген в чек-листе изменения API. К доменным событиям отношения не имеет.

Настоящая контракт-дисциплина Flex — §4.1 ниже.

### 4.1 Контракты: ЧТО ЕСТЬ

| Элемент | Факт | Источник |
|:--|:--|:--|
| Место контрактов | ТОЛЬКО `packages/<pkg>/src/Contracts/`, интерфейсы **без суффикса** `Interface`/`Contract`; реализации скрыты | `~/projects/packages/corex/docs/dev-doctrine.md` §5; C-01 §2.2/§4.4 |
| Гейт изменения | Любой дифф `src/Contracts/**` ОБЯЗАН нести строку в `CHANGELOG.md` ТОГО ЖЕ пакета, иначе job краснеет | `~/projects/packages/corex/scripts/contract-guard.sh` |
| Честность гейта | Гейт — «deterministic proxy for BC discipline… It performs no real BC analysis» (шапка скрипта), warn-режим до v1.0 | там же |
| Версионирование | ADR-008: контракты под строгим SemVer, breaking только в major; **до v1.0 breaking легально в MINOR** (D17), но объявляется в CHANGELOG | `docs/dev-doctrine.md` §5; `~/projects/packages/corex/README.md` |
| Депрекации | поле `deprecations: [{key, since, removal_target_major, migration_note}]` в паспорте пакета | `plans/flex/30_blueprints/B-22_package-governance.md` §2.2 |
| Паспорт пакета | `PACKAGE.md` frontmatter: `layer`, `owners`, `deps.{allowed_inbound,allowed_outbound,forbidden}`, `db_ownership.{table_prefix,owned_tables}`, `event_ownership.{emits,listens}`, `public_api.{contracts_namespace,rest}`, `bc_policy_ref`, `test_requirements` | B-22 §2.2 |
| Реальность паспорта | `PACKAGE.md` в `~/projects/packages/corex/packages/*/` — **не найдено ни одного**; C-01 §3 сам фиксирует это как «техдолг вне волны» | проверено `ls` |
| `compatibility.json` | спроектирован (B-22 §4.2), «не заведён» — очередь `docs/dev-doctrine.md` §7 | там же |

### 4.2 Доменные события: ЧТО ЕСТЬ

**Базовый класс — реализован.** `~/projects/packages/corex/packages/core/src/Events/DomainEvent.php`:

```php
abstract class DomainEvent
{
    public readonly string $eventId;           // Str::uuid7()
    public readonly DateTimeImmutable $occurredAt;
    public readonly TenantContext $tenant;     // резолвится из TenantContextResolver

    /** Stable dotted name, e.g. `core.setting.changed`. */
    abstract public static function name(): string;
}
```

**Опциональная отменяемость** — `Cancellable.php` (отдельный интерфейс, НЕ примешан в базу):
`cancel(): void` / `isCancelled(): bool` — для pre-action событий, которые слушатель вправе отменить.
Докблок объясняет разведение: «most domain events are informational and never cancellable».

**Пример события с гигиеной payload** — `core/src/Events/SettingChanged.php`: срабатывает только когда
значение реально изменилось И только после коммита транзакции; `old`/`new` маскируются `••••••`, если
`sensitive=true` — «this event never carries a sensitive value in the clear, including to queued listeners' logs».

**Транзакционная дисциплина — есть и применяется:**
- `Illuminate\Contracts\Events\ShouldDispatchAfterCommit` на событиях (`packages/crm/src/Events/ContactCreated.php:11`, `LeadConverted.php:12`);
- `$this->db()->afterCommit(static fn () => event(...))` в lifecycle (`packages/modules/src/Lifecycle/DatabaseModuleLifecycle.php:233,266,319,465`) и в `core/src/Departments/DatabaseDepartmentRepository.php:159`.

**Именование — единый словарь на всю экосистему.** `B-32_agentic-surface.md` §3.3:
имя формата `{module_short}.{...}`, где один и тот же `module_short` служит для
handle сущностей EntityRegistry (`{module_short}.{entity}`), permission-ключей
(`{module}.{entity}.{action}`), MCP-тулзов (`{module_short}.{verb}_{noun}`) и доменных событий
(`crm.lead.created`). Цитата: «Один словарь namespace'ов на все реестры».
`module_short` = D9-префикс таблиц без подчёркивания (`crm_` → `crm`), ≤3 символа,
валидируется `Manifest::tablePrefix()` регуляркой `/^[a-z]{2,3}$/`.

**Реестр событий — есть, но как markdown-таблица в каждом блюпринте, не как код.** Формат
(B-33 §4.2, B-34 §4.3, B-35 §4.2 — все одинаковые):

| Событие | `name()` | Payload | Эмитент | Подписчики |

Пример (`B-34_cross-db-identity.md:456`):

| `Identity\MembershipGranted` | `identity.membership.granted` | identity_id, account_id, membership_id, actor{type,id}, occurred_at | central (MembershipService) | IdentitySyncer, switcher-кэш-инвалидатор, аудит-проектор, corex/billing |

Рядом с каждым реестром — **явная сверка уникальности неймспейса** по всей экосистеме
(«`intl.*` — новый неймспейс, коллизий с `crm./tsk./cal./soc./mkg./cst./tenancy./identity./storage./tls.` нет»,
B-35 §4.2) и **правило гигиены payload** (B-34 §3.3): «БЕЗ ПДн — только uuid'ы, `reason` (enum-строка),
`actor{type,id}`. Потребители дочитывают email/name из root по `identity_id` при необходимости».

**Cross-process уведомления — отдельный контракт.** `core/src/Contracts/PubSub.php`:
`publish(string $channel, array $payload)` / `subscribe(string $channel, Closure $handler)`.
Реализации: `RedisPubSub`, `DatabasePollPubSub`, `NullPubSub`, `PubSubManager`, `PrunePubSubMessages`,
`SubscribeGuard`. Докблок: «The sole channel for cross-process notifications in the kernel —
`LISTEN`/`NOTIFY` is forbidden everywhere (incompatible with PgBouncer transaction-mode pooling)».
Запрет **машинно проверяется** правилом `packages/modules/src/PHPStan/Rules/NoListenNotifyRule.php`.

**Подписка модулей — задекларирована.** `Manifest::listens(array $listeners)` с типом
`array<class-string, list<class-string>>` (`packages/modules/src/Manifest.php:67,174-177`).
Доктрина: «подписки ТОЛЬКО в коде манифеста» — явный анти-паттерн «подписки в БД»
(`docs/dev-doctrine.md` §4).

### 4.3 Чего НЕТ — прямые вердикты

| Что | Вердикт | Обоснование |
|:--|:--|:--|
| **Transactional outbox** | **НЕТ** | `grep -ri outbox` по `~/projects/packages/corex` даёт попадания только в `CLAUDE.md` и `.agents/plugins/.../transactional-outbox-relay/SKILL.md` — то есть в тексте подключённого скилла, не в коде. По `~/projects/flexcrm/plans` — только в R-01/R-12/R-14/R-32/B-14/T-012 как упоминание внешних практик |
| **Relay / sweep-воркер** | **НЕТ** | там же |
| **Гарантии доставки (at-least-once)** | **НЕТ** | доставка = Laravel event dispatcher + `ShouldDispatchAfterCommit`; событие теряется при падении после коммита. `PubSub` — fire-and-forget |
| **Идемпотентность потребителя** | **НЕТ механизма** | ни dedupe-таблицы, ни `event_id`-ключа потребления. `eventId` (uuid7) в `DomainEvent` есть — но его никто не потребляет как ключ дедупликации |
| **DLQ / backoff** | **НЕТ** | не найдено |
| **Конверт события (сериализация/схема)** | **ЧАСТИЧНО** | конверт как набор полей есть (`eventId`/`occurredAt`/`tenant`/`name()`), но сериализации на wire, версии схемы, `schema_version` — нет |
| **Версионирование/депрекация событий** | **НЕТ** | SemVer-дисциплина покрывает `src/Contracts/**`, события в `src/Events/` под contract-guard **не попадают** (скрипт матчит `^packages/[^/]+/src/Contracts/`) |
| **Компилируемый реестр событий** | **НЕТ** | реестры — markdown-таблицы в блюпринтах; `RegistryCompiler` компилирует 8 extenders (`PipelineStages::ORDER`), событий среди них нет |
| **Проводка `Manifest::listens()`** | **МЁРТВАЯ** | `grep "->listeners\|listens("` по `packages/*/src` + `tests/` — потребителей ноль. Поле заполняется и не читается ничем |
| **Маппинг dotted-имя → класс события** | **НЕ СПРОЕКТИРОВАН** | `C-01_code-conventions.md:399` реестр открытых вопросов, п.2: «маппинг dotted-строк событий (`crm.deal.won`) на PascalCase-классы (`DealWon`) — механизм не спроектирован», маршрут «C-02/P6», в C-02 не закрыт |

**Отдельно — история решения (важна как урок).** `C-01_code-conventions.md:154` §4.3 «События — решение D-02»
канонизировало **противоположное**: «события — простые `final class`, `PascalCase`, `Dispatchable`,
**БЕЗ dotted `name()`-метода**… ретроактивное введение `DomainEvent`-базы с `name()` стоит правки всех
существующих Events — дороже выигрыша». Живой код это решение **отменил**: `DomainEvent.php` докблок —
«Canonical base for ecosystem domain events (eventId/occurredAt/tenant/`name()`). Supersedes the empty
`CoreEvent` marker», `@internal spec: B-10 §3.1, D27». Урок для Edufy: решение «не заводить базу событий,
чтобы не переписывать существующие» было отменено через ~месяц ценой всё той же переписки. **Заводить
базу событий надо сразу, на greenfield это бесплатно.**

### 4.4 Итог §4 для Edufy

**Копировать можно:** базовый класс `DomainEvent` (id/время/тенант/`name()`), отдельный `Cancellable`,
единый `module_short`-словарь для событий/прав/сущностей, обязательную таблицу-реестр событий в каждой
доменной спеке с колонкой «Подписчики» и сверкой уникальности неймспейса, гигиену payload (без ПДн),
`ShouldDispatchAfterCommit`/`afterCommit` как дефолт, запрет `LISTEN/NOTIFY` с PHPStan-правилом.

**Проектировать придётся самим (у Flex этого нет):** outbox+relay, идемпотентность потребителя,
DLQ/backoff, версионирование событий, компилируемый реестр, живая проводка подписок.
Блокер F-48 аудита Edufy **не закрывается копированием** — Flex ту же дыру не закрыл.

---

## 5. Именование и guardrails-реестр

### 5.1 Нейминг

**D-003** (`~/projects/flexcrm/plans/flex/10_decisions/D-003_naming.md`) — вендоры и namespace:
- `corex/*` → PHP-namespace `Corex\` — ядро;
- `flex/*` → `Flex\` — продуктовый бренд + OSS-выносы;
- независимые пакеты (`Chatom\`, `Vaulter\`) не переименовываются;
- дистрибуция — свой composer-репозиторий, не Packagist.
- Аддитивная дельта (C-01 §2.1): продуктовый namespace app-репы — `FlexCrm\` / vendor `flexcrm/*`.

**Расхождение факта с решением:** реальный namespace ядра — `CoreX\` (заглавная X, см.
`packages/core/composer.json`: `"CoreX\\": "src/"`), а D-003 канонизирует `Corex\`.
D-003 сам фиксирует правку 7 вхождений в обратную сторону в B-16. Живой код победил канон.

**Суффиксы классов** (`C-01_code-conventions.md:52`, таблица §2.2):

| Категория | Правило |
|:--|:--|
| Service Provider | `*ServiceProvider`, без вариантов |
| Use-case | **БЕЗ** суффикса `Action` внутри `Actions/` (`CreateDeal`, не `CreateDealAction`) |
| Typed DTO | суффикс `*Data`, каталог `Data/` (spatie/laravel-data) |
| Интерфейс | **БЕЗ** суффикса `Interface`/`Contract`, только в `Contracts/` |
| Enum | PascalCase имя, backed string/int |
| Событие | PascalCase (см. §4.3 — правило про `name()` отменено кодом) |
| Extender | закрытый набор из 8, расширение только через RFC |

Плюс «правило одного суффикса на подсистему»: не смешивать `*Interface` и `*Contract` в одной кодовой базе.

**Классы: final/readonly матрица** (C-01 §5.3): DTO/VO — `final` + `readonly`; доменный сервис/адаптер —
`final`, не readonly; точка расширения (абстрактный класс, интерфейс) — **НЕ final** осознанно.

**Таблицы и колонки** (`~/projects/flexcrm/plans/flex/60_contracts/DB_SCHEMA.md` §1 «Конвенции»):
- PK = `uuid` (UUIDv7), **генерирует приложение**, DEFAULT в DDL умышленно отсутствует;
- время — `timestamptz` везде; `created_at`/`updated_at` NOT NULL DEFAULT now(), кроме append-only;
- деньги — `bigint` minor units + отдельная `currency char(3)`; запрет float — **PHPStan-гейт**;
- количества — `numeric(14,3)`;
- enum-значения — через `CHECK IN (...)`, **не** PG-enum (гибкость миграций);
- уникальность с NULL — `UNIQUE NULLS NOT DISTINCT` (PG16);
- soft-delete — `deleted_at timestamptz NULL` + partial-unique `WHERE deleted_at IS NULL`;
- деревья — `ltree` + GIST;
- ACTOR — снапшот в `jsonb`: `{type: user|agent|api_key|system, id}`.

**Префиксы таблиц** (DB_SCHEMA §2 «Индекс префиксов — карта владения»): один префикс ≤3 символов =
один владеющий пакет, уникален в экосистеме, сверяется `ModuleRegistry`. 27 префиксов в реестре
(`root_`, `sys_`, `mod_`, `wsp_`, `aut_`, `crm_`, `tsk_`, `com_`, `fld_`, `cms_`, …), у каждого
указан пакет, домен, блюпринт и число таблиц. Инвариант: **ни один пакет не пишет напрямую в таблицы
чужого префикса** (C-01 §7 п.3), расширение чужой сущности — только через `EntityField`-extender.

**Маршруты и права:** permission-грамматика **panel-first** `{panel}.{resource}.{action}`
(решение D-01, `C-01_code-conventions.md:181` §4.5) — канонизирована для всего нового кода;
конфликтует с текстом B-11 §3.3 (`{module}.{entity}.{action}`), конфликт зарегистрирован как
эскалация и **не разрешён** (C-01 §9 п.1). Auto-REST путь пакета — `public_api.rest: /api/crm/*` в паспорте.

### 5.2 Guardrails — что это технически

**Важно: «guardrails-реестр» D-005 — это НЕ технические guardrails.**
`~/projects/flexcrm/plans/flex/10_decisions/D-005_guardrails-registry-and-triggers.md` — это
**продуктово-тарифный** реестр числовых лимитов, живущих в jsonb-поле `root_plans.limits`:
`users_max=25`, `custom_fields_per_entity=50`, `custom_entities_max=10`, `physical_columns_cap=300`,
`crm_pipelines_max=10`, `com.products_max=10000`, `cms_sites_max` и т.д. — ~40 ключей в четырёх группах
(root / crm_ / com. / cms_).

Ценная часть D-005 для Edufy — **не цифры, а дисциплина**:
1. Находка §1: «guardrails уже существуют, не существует их единого реестра» — лимиты были
   рассеяны по 5 файлам блюпринтов; решение — одна каноническая таблица + правило «править здесь и
   синхронизировать `git grep` по 5 файлам».
2. §3: **каждый лимит обязан получить класс A/B/C** до включения в тариф:
   **A** — tier-триггер (упёрся → апгрейд тарифа), **B** — cross-sell (нет продукта целиком → продажа
   нового продукта), **C** — технический потолок / anti-abuse, **который НЕ показывается пользователю
   как повод для апсейла**. Правило для PM: «лимит без явного триггера апсейла — кандидат стать классом C
   или сигнал, что тариф спроектирован без продуктовой логики».
3. §4: пример «продуктового вранья», которое эта классификация предотвращает — надпись «повысьте тариф,
   чтобы снять ограничение» рядом с `physical_columns_cap`, который тарифом не поднимается никогда.

**Технические guardrails Flex** (то, что реально enforced машиной) — это отдельный набор,
описанный в `~/projects/packages/corex/docs/dev-doctrine.md` §6 «Гейты качества — и их честное состояние»:

| Гейт | Механизм | Файл |
|:--|:--|:--|
| Слой-гейт | **source-scan**, 4 правила, НЕ `pest-plugin-arch` | `tests/Arch/LayerTest.php` + `tests/Support/SourceScanner.php`, CI-джоб `layer-gate` |
| Причина отказа от pest-arch | «пакеты как path-репо под `vendor/` дают **ВАКУУМНОЕ прохождение** правила» | там же |
| Правило №4 слоя | «нет `flex`-литералов в `packages/{core,modules,tenancy,auth,tasks}`» с явным allow-list; **негатив-проверено** подсадкой литерала в `.php` и `.sql` | dev-doctrine §1/§6 |
| Контракт-гейт | bash-скрипт: дифф `src/Contracts/**` без `CHANGELOG.md` того же пакета → RED | `scripts/contract-guard.sh` |
| Anti-weakening | скрипт сравнивает число тестов на двух деревьях (`tests/` ∪ `packages/*/tests`), раздельно sqlite/pg; одобренные удаления — файл-исключений **с якорем базы**, скидка авто-истекает | `scripts/anti-weakening-gate.sh` + `scripts/anti-weakening-allowances.txt` |
| Mutation-check | 30 патчей-саботажей в `scripts/mutations/*.patch`; правило D98: item, тронувший `packages/*/src`, обязан прогнать `--all` до закрытия | `scripts/mutation-check.sh` |
| Coverage floor | число в файле (55, ослаблено с 80) | `scripts/coverage-min-floor.txt` |
| Домен-линтеры | 11 собственных PHPStan-правил | `packages/modules/src/PHPStan/Rules/` |
| Оба лейна | D34: `lint:check && analyse && test && test:pg`; «один sqlite-лейн = ложно-зелёное» | dev-doctrine §6 |
| Тест-сьюты | `phpunit.xml` с отдельными сьютами `Unit`/`Feature`/`Arch`/`PHPStan`; `failOnWarning`, `failOnRisky`, `failOnEmptyTestSuite`, `executionOrder="random"` | `~/projects/packages/corex/phpunit.xml` |

11 PHPStan-правил (`packages/modules/src/PHPStan/Rules/`) — это по сути **инварианты-в-линтере**:
`NoDirectSystemTableWriteRule`, `NoForeignPrefixSqlRule` (запрет SQL в чужой префикс),
`NoListenNotifyRule`, `NoEvalRule`, `NoFsOutsideModuleRule`, `NoSessionAdvisoryLockRule`,
`NoSetWithoutLocalRule`, `NoSqlPrepareRule`, `NoTempTableRule` + база `AbstractDatabaseCallRule`.

**Правило честности гейта** (dev-doctrine §8, дословно): «Утверждение о гейте пишется вместе с его
состоянием (§6): "гейт X есть" без "X сейчас красный/не гонялся" — ложь для следующего исполнителя».
Там же честно зафиксировано: «Живого CI-прогона нет: 12 джобов `ci.yml` описаны, run отказан по биллингу —
"зелёные" P3.1–P3.7 суть ЛОКАЛЬНЫЕ прогоны».

---

## 6. Провижининг / мульти-БД / cross-db identity

### 6.1 Что нормируют B-33/B-34/B-26

- **B-33** (`B-33_provisioning-multidb.md`): saga-провижининг тенанта, docker-ячейки, пул pending-БД,
  лимит 700 БД на ячейку + autovacuum-профиль, ACME/TLS wildcard, матрица носителей файлов,
  `TenantStorage`-абстракция, RU-S3 vs локальный диск, перенос тенанта между ячейками, fleet-миграции волной.
- **B-34** (`B-34_cross-db-identity.md`): связка людей между физически разными БД по `identity_id`,
  мульти-CRM membership, переключатель CRM, central IdP, sync-матрица «копия vs ссылка»,
  красная зона tenant-isolation К1–К5, нормативы Н1–Н4 (в т.ч. запрет авто-merge по email/телефону).
- **B-26** (`B-26_db-operations-contracts.md`): партиционирование append-only, архивация/экспорт,
  реиндекс как ops-команда, data-repair для орфанов, tenant health checks.

Базовое решение экосистемы (DB_SCHEMA §1): «Тенантность — **физическая DB-per-account** (B-11):
`tenant_id` в тенантских таблицах НЕТ; логический уровень — `workspace_id uuid NULL`».

### 6.2 Вердикты для Edufy (одна БД, мультитенантность по `school_id`)

| Артефакт | Вердикт | Что именно |
|:--|:--|:--|
| **B-33** (провижининг, docker-ячейки, пул БД, ACME, перенос тенанта) | **НЕ ПРИМЕНИМО** | Вся механика построена вокруг «одна физическая БД на аккаунт». У Edufy нет ни объекта провижининга, ни ячеек, ни fleet-миграций. Единственное, что переносится — **дисциплина saga с компенсациями и идемпотентностью по ключу** (§8.4 п.3: «повторный `provision()` с тем же `signup_key` — no-op», п.4: «сбой сида после 3 ретраев → полный откат, НЕ доснашивание частично засиженной БД»). Это общий паттерн, применимый к любому многошаговому онбордингу школы |
| **B-34** (cross-DB identity, IdP, переключатель) | **НЕ ПРИМЕНИМО** | Проблема существует только потому, что человек живёт в N физических БД. У Edufy — одна БД, один `users`. **Кроме одного:** норматив Н «запрет авто-merge identity по email/телефону» и паттерн `users.merged_into_id` как read-time редирект (у Edufy уже есть — инв. 12 БД-спеки) — концептуально то же решение, независимо изобретённое. Подтверждает правильность |
| **B-26** (db-operations) | **ПРИМЕНИМО ЧАСТИЧНО** | **Берём:** §2 классификация таблиц по профилю мутации — `reference` / `transactional` / `append-only` / `projection` / `installation-metadata` / `runtime-ephemeral`, где класс определяет применимые операционные контракты. Правило «append-only — единственный класс, где партиционирование+архивация обязательны, а projection **никогда** не архивируется (пересобирается из источника)» напрямую ложится на Edufy (`jrn_marks`, `bil_credit_entries`, `mod_*` = append-only; `jrn_parent_digest`, `jrn_school_analytics_daily` = projection). **Берём:** §6 data-repair команды для орфанов, §7 health checks. **Не берём:** §3 `pg_partman` (преждевременно при одной БД школьного масштаба), §5 fleet-scale scheduling, `cluster_id` как throttling-ключ |
| **B-35** (i18n/гео/валюты) | **ПРИМЕНИМО ЧАСТИЧНО** | Берём инвариант денег (`bigint` minor units + `currency char(3)`, запрет float с PHPStan-гейтом) и модель «UI-переводы: файлы = source of truth; контент-переводы — jsonb». Не берём: fx-курсы с fan-out по БД, гео-справочник из ГАР, мультивалютность |
| **B-22** §1 (три слоя пакетов) | **ПРИМЕНИМО** | `foundation → engines → bridges` с жёстким «foundation не может зависеть от engines/bridges ни прямо, ни транзитивно» переводится в Edufy как правило зависимостей между 21 модулем. Механизм проверки берём НЕ из B-22 (там `deptrac`-«future tooling», не сделан), а из corex — source-scan `tests/Arch/LayerTest.php` |

---

## 7. Известные дефекты этой архитектуры (из аудитов Flex)

Источники: `~/projects/packages/corex/plans/archive/COREX-CORE/findings/quality-audit-2026-07-18.md`
(adversarial-аудит, 17 находок → 16 принято: 3 Blocker / 6 Major / 7 Minor);
`~/projects/packages/corex/docs/dev-doctrine.md` §6–§7;
`~/projects/flexcrm/plans/flex/30_blueprints/C-01_code-conventions.md` §9;
`~/projects/flexcrm/plans/FLEX-2/findings/P6-implementation-map.md`;
`~/projects/flexcrm/plans/flex/60_contracts/DB_SCHEMA.md` §Конфликты.

| # | Дефект | Severity | Урок для Edufy |
|:-:|:--|:--|:--|
| 1 | **Легаси-бренд в публичной поверхности пакета.** `corex/modules`: конфиг `flex-modules.php`, env `FLEX_MODULES_*`, artisan `flex:modules:*`, publish-теги, путь кеша. `flex/crm`: composer-имя + PSR-4 `Flex\Crm\` в 27 файлах | A5 Major, A1 Blocker | Имя вендора/пакета/env/CLI — **breaking change навсегда**. Выбрать раз и не «временно». Особенно: модуль-id **пишется в БД** (`mod_modules.name`), поэтому ренейм = data-миграция по всем тенантам (A4) |
| 2 | **Пакет не устанавливается вне машины автора.** `corex/auth` требует приватный `axioma-studio/azguard-core` через path-repo «три каталога наружу», отсутствует в root composer.json и CI | A2 Blocker | Любая path-зависимость наружу репозитория = пакет не переносим. Гейт: «пакет из `packages/*` ОБЯЗАН быть в root require + phpstan.neon» (C-01 §5.2) — сформулирован, **не исполнялся** |
| 3 | **Тесты пакетов не гонялись в CI.** Root `phpunit.xml` не имел сьютов для `packages/auth` и `packages/tenancy`, включая PG-only тесты — единственную регрессионную защиту модели DB-per-account. Все CI-джобы зелёные при неисполняемых тестах | A3 Blocker | Сьют без CI-джоба = отсутствие защиты. Правило dev-doctrine §2: «Каждый новый пакетный сьют получает СВОЙ CI-джоб» |
| 4 | **Несогласованность PHP-констрейнтов внутри монорепо.** `corex/tenancy` = `^8.4`, `corex/core` и root = `^8.3`; матрица CI с php 8.3 не резолвится | A6 Major | Один констрейнт PHP на монорепо, проверяемый гейтом |
| 5 | **Статус-инфляция: items закрыты со ссылкой на решение, которого нет.** 6+ items закрыты 🟢/🟠 ссылкой на «прецедент D19», текст которого требует обратного, без отдельной записи в Decision Log | A7 Major | Отклонение от решения = новая запись D#, а не «прецедент». dev-doctrine §8: «Расхождение доктрины с деревом — СТОП и новый D#, а не молчаливая правка правила» |
| 6 | **Гейт может проходить вакуумно.** `pest-plugin-arch` отвергнут: пакеты как path-репо под `vendor/` дают прохождение правила на пустом множестве. Anti-weakening-гейт имел 3 дефекта: считал только корневой `tests/`, вакуумный `xargs grep` для pg-лейна, неучтённое одобренное удаление | dev-doctrine §6 | **Каждый гейт негатив-проверять**: подсадить нарушение, убедиться в RED, снять, убедиться в GREEN. Flex это сделал (правило №4 слой-гейта негатив-проверено 2026-07-26) — и только так дефекты вскрылись |
| 7 | **«Зелёные» фазы — локальные прогоны, живого CI нет.** 12 джобов `ci.yml` описаны, run отказан по биллингу | dev-doctrine §6 | Утверждение о гейте пишется вместе с его состоянием |
| 8 | **Отменённое архитектурное решение ценой той же переписки.** D-02 (C-01 §4.3) канонизировал «события без базового класса и без `name()`, потому что ретрофит дорог»; через месяц `DomainEvent` с `name()` заведён и объявлен supersedes | C-01 §4.3 vs `core/src/Events/DomainEvent.php` | На greenfield фундаментальные абстракции (база событий, id-стратегия) заводятся сразу — «дорого ретрофитить» есть аргумент ЗА, а не против |
| 9 | **Спроектировано ≫ реализовано; манифест-слой не принят собственными пакетами.** Ни один пакет не `type: corex-module`, ни один не наследует `CorexModule`; регистрация — императивная в `ServiceProvider::register()` вопреки C-01 §4.5. `PACKAGE.md` не заведён ни для одного пакета. `compatibility.json` не заведён | dev-doctrine §7; проверено `grep` | Механизм, которым не пользуется собственный код автора, — не проверен. Не строить модульную инфраструктуру раньше 2-3 реальных модулей-потребителей (тот же Rule of Three, что Flex сам объявил в C-01 §7 п.2) |
| 10 | **`IdStrategy` шире канона.** Канон B-03: PK = UUIDv7, единственная стратегия. Код `corex/core`: enum `IdStrategy` (Ulid/Uuid/Int) конфигурируемо. Плюс конфликт C5 в DB_SCHEMA: «UUIDv7 (канон) vs ULID (research-слой)» | C-01 §5.4, §9 п.8; DB_SCHEMA §C5 | Конфигурируемость там, где канон требует одного значения, — это не гибкость, а незакрытое решение |
| 11 | **Межпакетный порядок миграций не зафиксирован.** «риск падения по FK при смене порядка публикации» — открытый вопрос | DB_SCHEMA.md:672 | Порядок миграций между модулями фиксировать явно (у Edufy это уже сделано — §9) |
| 12 | **Два `EntityRegistry` под одним именем.** `CoreX\Registry\EntityRegistry` (морф-карта) и `Flex\Modules\Contracts\EntityRegistry` (каталог сущностей) — коллизия словаря, разведённая только прозой | C-01 §2.3 | Омонимы в словаре домена — дефект, ловится глоссарием |
| 13 | **Расхождения канона внутри доков не разрешены.** Coverage: Architecture требует 85, Package_Governance — 80, факт-floor 55. CI-матрица PHP: три источника, три разных значения. Permission-грамматика: B-10 panel-first vs B-11 module-first — эскалация не выполнена | dev-doctrine §7; C-01 §9 п.1 | Один норматив = одно место. Дублирование числа в двух документах гарантированно разъедется |

---

## 8. Рекомендации для Edufy

| Практика Flex | Источник (путь) | Брать / не брать / адаптировать | Обоснование |
|:--|:--|:--|:--|
| Namespace модуля = голое имя, без префикса `App\`/`Modules\` | `~/projects/flexcrm/modules/Crm/src/CrmServiceProvider.php` (докблок); `~/projects/flexcrm/composer.json` `autoload.psr-4` | **БРАТЬ** (уже в D18) | Валидировано живым кодом; PSR-4-запись на модуль в корневом composer.json — минимальный механизм без загрузчика |
| Каталог `modules/` строчными | там же | **НЕ БРАТЬ** — оставить `Modules/` | Косметика; `Modules/` даёт «путь = namespace» без перевода и совпадает с де-факто стандартом Laravel-модулей |
| `<Name>ServiceProvider` в явном списке `bootstrap/providers.php` | `~/projects/flexcrm/bootstrap/providers.php` | **БРАТЬ** | Явный список читается человеком и агентом; автодискавери для in-app модулей не нужен |
| Actions vs Services — жёсткое разведение | `plans/flex/30_blueprints/C-02_module-anatomy.md:112-123` | **БРАТЬ** | `Actions/` = единственная публичная точка входа снаружи, одна операция; `Services/` = внутренняя, разделяемая. Правило предотвращает наблюдаемое у Flex смешение |
| Суффиксы: `*Data`, `*ServiceProvider`, БЕЗ `Action`, БЕЗ `Interface`/`Contract` | `C-01_code-conventions.md:52` | **БРАТЬ** целиком таблицей | Готовая, внутренне непротиворечивая таблица; «правило одного суффикса на подсистему» — ценное дополнение |
| `Contracts/` — единственное место интерфейсов пакета/модуля | `C-01_code-conventions.md:175`; `docs/dev-doctrine.md` §5 | **БРАТЬ** | Даёт машинную границу «публичная поверхность модуля» — на неё вешаются гейты |
| `contract-guard.sh`: дифф `Contracts/**` без CHANGELOG → RED | `~/projects/packages/corex/scripts/contract-guard.sh` | **БРАТЬ, АДАПТИРОВАТЬ** | 55 строк bash, ноль зависимостей, ловит реальный класс ошибок. **Адаптация: расширить паттерн на `src/Events/**`** — у Flex события под гейт не попадают (§4.3) |
| `final`/`readonly` матрица | `C-01_code-conventions.md:228` §5.3 | **БРАТЬ** | «final = поведенческий замок, readonly = замок данных — раздельные рычаги»; точки расширения осознанно не final |
| Layer-гейт через **source-scan**, не `pest-plugin-arch` | `~/projects/packages/corex/tests/Arch/LayerTest.php`; `docs/dev-doctrine.md` §6 | **БРАТЬ подход** | Flex явно отверг pest-arch: «пакеты как path-репо под `vendor/` дают ВАКУУМНОЕ прохождение правила». Для Edufy (модули в `Modules/`, не в vendor) pest-arch может быть валиден — **но проверить негативом обязательно** |
| Негатив-проверка каждого гейта | `docs/dev-doctrine.md` §6 (правило №4 негатив-проверено подсадкой литерала) | **БРАТЬ как обязательный ритуал** | Единственный способ отличить зелёный гейт от вакуумного |
| Правило честности: «гейт X есть» + его текущее состояние | `docs/dev-doctrine.md` §8 | **БРАТЬ** | Прямо адресует класс дефектов «статус-инфляция» (§7 п.5) |
| Собственные PHPStan-правила как инварианты-в-линтере | `~/projects/packages/corex/packages/modules/src/PHPStan/Rules/` (11 правил) | **БРАТЬ выборочно** | Кандидаты для Edufy: «нет прямого write в таблицы чужого модуля», «нет `UPDATE status` вне FSM» (инвариант 4 FSM-паттерна Edufy — сейчас только grep-контракт), «нет float для денег» |
| `anti-weakening-gate.sh` (число тестов не падает; исключения с якорем базы) | `~/projects/packages/corex/scripts/anti-weakening-gate.sh` | **АДАПТИРОВАТЬ** | Идея «одобренная скидка авто-истекает при уходе базы» — сильная. Внедрять после стабилизации сьюта, не на старте |
| `mutation-check.sh` — 30 патчей-саботажей + правило «тронул `src` → прогони all» | `~/projects/packages/corex/scripts/mutation-check.sh`, `scripts/mutations/` | **АДАПТИРОВАТЬ ПОЗЖЕ** | Доказывает, что тест реально ловит нарушение инварианта. Но 30 патчей требуют переанкоривания при правках кода (D97 — 10 из 30 протухли от правки докблоков). Заводить только для несущих инвариантов |
| Оба лейна БД в гейте закрытия (sqlite + pg) | `docs/dev-doctrine.md` §6 (D34): «один sqlite-лейн = ложно-зелёное» | **БРАТЬ** | Edufy на Postgres — тесты на sqlite дают ложную уверенность по partial-unique, `NULLS NOT DISTINCT`, `ltree` |
| `phpunit.xml` с `failOnWarning`/`failOnRisky`/`failOnEmptyTestSuite`/`executionOrder="random"` | `~/projects/packages/corex/phpunit.xml` | **БРАТЬ** | Бесплатно на greenfield, дорого ретрофитить |
| `DomainEvent` база: `eventId` (uuid7) + `occurredAt` + tenant + `abstract static name()` | `~/projects/packages/corex/packages/core/src/Events/DomainEvent.php` | **БРАТЬ** — закрывает Blocker F-48 частично | У Edufy событий нет вообще; это готовый, обкатанный минимум. `tenant` заменить на `school_id`-контекст |
| `Cancellable` отдельным интерфейсом, не в базе | `core/src/Events/Cancellable.php` | **БРАТЬ** | Правильное разведение: большинство событий информационные |
| Маскирование чувствительных значений в payload события | `core/src/Events/SettingChanged.php` | **БРАТЬ** | «событие никогда не несёт чувствительное значение открытым, включая логи queued-слушателей». У Edufy — ПДн несовершеннолетних, это прямо критично |
| Гигиена payload: только UUID + enum-строки + `actor{type,id}`; потребитель дочитывает | `B-34_cross-db-identity.md` §3.3 | **БРАТЬ** | Совпадает с периметром изоляции гос-контура Edufy (инв. 80/82) |
| Реестр доменных событий таблицей в каждой доменной спеке: Событие / `name()` / Payload / Эмитент / **Подписчики** + сверка уникальности неймспейса | `B-33` §4.2, `B-34` §4.3, `B-35` §4.2 | **БРАТЬ** | Колонка «Подписчики» превращает событие из «выстрелил и забыл» в контракт. Сверка уникальности предотвращает коллизии неймспейсов на 21 модуле |
| Единый `module_short`-словарь для событий / прав / handle сущностей / MCP-тулзов | `B-32_agentic-surface.md` §3.3 | **БРАТЬ** | Один словарь на все реестры — для Edufy с 21 модулем и уже существующими префиксами таблиц (`org_`, `idt_`, `jrn_`, `mkt_`…) даёт `org.club.member_joined` бесплатно |
| `ShouldDispatchAfterCommit` / `db()->afterCommit()` как дефолт | `packages/crm/src/Events/ContactCreated.php:11`; `packages/modules/src/Lifecycle/DatabaseModuleLifecycle.php:233` | **БРАТЬ** | Событие после отката транзакции — классический дефект |
| Запрет `LISTEN`/`NOTIFY` + PHPStan-правило | `core/src/Contracts/PubSub.php`; `modules/src/PHPStan/Rules/NoListenNotifyRule.php` | **БРАТЬ, если появится PgBouncer** | Иначе — преждевременно |
| Transactional outbox / relay / идемпотентность потребителя | — | **У FLEX НЕТ — ПРОЕКТИРОВАТЬ САМИМ** | См. §4.3. Блокер F-48 копированием не закрывается. Опора — скилл `php:transactional-outbox-relay`, а не Flex |
| `Manifest`-декларативная регистрация модуля + 8 extenders + компилятор реестра | `packages/modules/src/` целиком | **НЕ БРАТЬ на старте** | Ни один пакет Flex этим не пользуется (§7 п.9); механизм нужен для *установки сторонних модулей маркетплейсом*, у Edufy этой задачи нет. У Edufy 21 модуль — все свои, регистрация через `bootstrap/providers.php` достаточна. Пересмотреть, если появится сторонняя дистрибуция |
| `PACKAGE.md`-паспорт (layer / deps.allowed_* / db_ownership / event_ownership / public_api) | `B-22_package-governance.md` §2.2 | **АДАПТИРОВАТЬ** — как `MODULE.md` на модуль | Формат хороший, у Flex не заведён ни разу. Для Edufy ценны 3 поля: `db_ownership.{table_prefix, owned_tables}`, `event_ownership.{emits, listens}`, `deps.{allowed_outbound, forbidden}` — они дают машинно-проверяемую границу модуля |
| Три слоя `foundation → engines → bridges` с запретом обратной зависимости | `B-22_package-governance.md` §1.1–1.2 | **АДАПТИРОВАТЬ** | Спроецировать на 21 модуль Edufy как явную layer-map; проверять source-scan'ом, не `deptrac` (у Flex «future tooling», не сделан) |
| Rule of Three для выноса кода в общий модуль | `C-01_code-conventions.md:349` §7 п.2 | **БРАТЬ** | «Единственная функция используется одним продуктом → не выносится "на всякий случай"» |
| «Ни один модуль не пишет в таблицы чужого префикса» | `C-01` §7 п.3; DB_SCHEMA §2 | **БРАТЬ + сделать PHPStan-правилом** | У Flex правило есть и есть линтер (`NoForeignPrefixSqlRule`) — редкий случай, когда декларация подкреплена машиной |
| DB-конвенции: `timestamptz`, деньги `bigint` minor + `currency char(3)` с запретом float, enum через `CHECK IN`, partial-unique `WHERE deleted_at IS NULL`, ACTOR jsonb | `DB_SCHEMA.md` §1 | **БРАТЬ выборочно** | Enum через `CHECK IN` вместо PG-enum — прямо релевантно (Edufy §4 «реестр финализации провизорных enum»). ACTOR-jsonb и деньги — проверить против уже принятых конвенций Edufy §0 |
| Реестр префиксов с одним владельцем на префикс | `DB_SCHEMA.md` §2 | **БРАТЬ** | У Edufy уже есть префиксы; чего нет — таблицы «префикс → модуль-владелец → число таблиц», а она нужна для проверки «чужой префикс» |
| Классификация таблиц по профилю мутации (reference / transactional / append-only / projection / …) | `B-26_db-operations-contracts.md` §2 | **БРАТЬ** | Дешёвая и сильная: определяет, к какой таблице применимы архивация/партиционирование, а какая пересобирается. Прямо ложится на `jrn_*` (append-only) vs `jrn_parent_digest` (projection) |
| Реестр тарифных лимитов + обязательный класс A/B/C на каждый лимит | `D-005_guardrails-registry-and-triggers.md` §2–§4 | **БРАТЬ дисциплину, не цифры** | Правило «лимит без явного триггера апсейла — кандидат стать классом C» + запрет продуктового вранья вокруг технических потолков. Актуально для Edufy (AI-кредиты, маркетплейс) |
| `contracts-workflow.md` — BE→FE codegen (`typescript:transform` + `wayfinder:generate`) | `~/projects/flexcrm/docs/dev/contracts-workflow.md` | **НЕ ПРИМЕНИМО** (Edufy — Blade) | Переносится только принцип: сгенерированные артефакты руками не правят, ре-ген — пункт чек-листа изменения API |
| Дистрибуция через свой composer-репозиторий + license key | `D-003_naming.md`; `C-05_distribution-install.md` §2 | **НЕ БРАТЬ** | Edufy — SaaS, не boxed; вся ветка лицензирования/дистрибуции (C-04/C-05) вне задачи |
| B-33 провижининг / B-34 cross-DB identity | — | **НЕ ПРИМЕНИМО** | См. §6.2 |

---

## 9. Обратный поток — что Edufy может предложить Flex

> Только список предложений. Чужая репа не правится.

**Прочитано в Edufy:**
`~/projects/edufy/plans/EDUFY-2/root/10_design/processes/00_FSM_PATTERN.md`,
`~/projects/edufy/docs/03_Dev/Database_Schema (Edufy).md` §5 (инварианты + Enforcement-реестр 74–102),
`~/projects/edufy/plans/EDUFY-2/root/delta-schema-v2.md` + §6 «Волны миграций» БД-спеки.

### 9.1 FSM-паттерн — **у Flex ЕСТЬ, предложить нечего по сути; предложить можно формат**

Честная сверка: 4-слойная модель Edufy (Topology / Guard / Policy / Action) с именованными рёбрами —
это **тот же экосистемный канон statecraft**, что использует Flex. Дословно из
`~/projects/flexcrm/plans/flex/30_blueprints/B-12_workflow-engine.md:16`:

> **statecraft** — Синхронный FSM: **именованные рёбра, 4 слоя Topology/Guard/Policy/Action**,
> `StateMachine::fire()`, `GuardResult`, `TransitionSerializer`, contract-тесты графа

Там же (`B-12:724`): `interface Guard { __invoke(GuardContext): GuardResult|bool; } // subject, БЕЗ actor`;
(`B-12:754`): contract-тесты `assertGuardsArePure`, `assertPoliciesNoTopology`, `assertSingleWritePath`;
(`B-27_tasks-collab.md:224`): «Единственный путь записи статуса — `StateMachine::fire`».

**Чего у Flex НЕТ:**
1. **Канонического формата ПРОЦЕССНОЙ спеки.** У Flex FSM описываются прозой внутри доменных
   блюпринтов (B-27 §, B-31, B-36) — каждый по-своему. У Edufy `00_FSM_PATTERN.md` — единственный
   источник формата: обязательный порядок секций, таблица рёбер с колонками Guard/Policy/Action,
   чек-лист §7 самопроверки, правило «дыра формата не правится тиражирующим — эскалация».
   **Предложение:** вынести формат в общий экосистемный артефакт рядом с каноном statecraft.
2. **Матрицы покрытия процессов.** У Edufy — `99_PROCESS_COVERAGE.md` + 13 пронумерованных FSM-спек
   (FSM-01…FSM-21). У Flex аналога — не найдено.

### 9.2 Enforcement-реестр инвариантов — **у Flex НЕТ, сильное предложение**

Flex ведёт инварианты списком **без указания механизма исполнения**. Дословно
`B-33_provisioning-multidb.md` §8.4 «Safety-инварианты (нарушение = блокер релиза)»:

> 2. **`tenant_id` — только из `TenantContext`**: путь storage-объекта никогда не строится из
>    пользовательского ввода напрямую (R-31 §4.2, **CI-линт — кандидат**).

«CI-линт — кандидат» — то есть механизм не назначен. Аналогично B-34 §8.4 (нормативы Н1–Н4).

У Edufy (`docs/03_Dev/Database_Schema (Edufy).md`, «Enforcement-реестр инвариантов 74–102») — каждому
номеру инварианта назначена точка проверки **из закрытого набора механизмов** (сервис / partial unique
index / инвариант-тест схемы / линтер deprecated-полей и периметра / каталог-тест роли), с явным
критерием выбора («повторные строки допустимы, активная — одна» → partial unique; платформенно-поведенческий
класс → сервис/тест/линтер) и с явной фиксацией «Строк `[NEEDS DECISION]` — 0».

**Предложение Flex:** добавить к каждому Safety-инварианту §8.4 колонку «механизм» из закрытого набора,
плюс критерий выбора. Это ровно тот разрыв, который Flex сам нашёл в D-005 §1 применительно к
тарифным лимитам («guardrails уже существуют, не существует их единого реестра») — но не применил
к техническим инвариантам.

### 9.3 Delta-schema-дисциплина + волны миграций — **у Flex ЧАСТИЧНО, разрыв назван самим Flex**

У Flex есть `60_contracts/DB_SCHEMA.md` — сведённый FROZEN-контракт с реестром префиксов и секцией
«Конфликты и пробелы к разрешению до заморозки» (C1–C6). Это сильно и **стоит перенять Edufy** (§8).

Чего у Flex НЕТ, и он сам это признаёт — `DB_SCHEMA.md:672`:

> **В чём:** межпакетный порядок миграций в golden-шаблоне нигде явно не зафиксирован →
> риск падения по FK при смене порядка публикации.

У Edufy это закрыто: `Database_Schema (Edufy).md` §6 «Волны миграций» — таблица W1…W9
(домены / зависимости), плюс **«Топологическая проверка (P4.2)»**: у каждой новой таблицы ровно одна
волна, FK-цели не позже собственной волны, каждая проверена поимённо со знаком ✅, циклические ссылки
решаются документированным паттерном отложенного FK. Плюс `delta-schema-v2.md` — отдельный сводный
артефакт дельты волны с секцией «Сверка дельт на взаимные конфликты (результат)» и «Канон нумерации
инвариантов волны».

**Предложение Flex:** три переносимых артефакта — (а) таблица волн миграций с колонкой зависимостей,
(б) явная топологическая проверка «FK-цель не позже своей волны» с поимённым перечислением,
(в) отдельный delta-документ волны со сверкой дельт на взаимные конфликты. Первое напрямую закрывает
названный самим Flex открытый вопрос `DB_SCHEMA.md:672`.

### 9.4 Прочее, чего у Flex не найдено

- **Реестр финализации провизорных enum'ов** (`Database_Schema (Edufy).md` §4, D13-гейт) — механизм
  «enum заведён провизорно на фазе дизайна, обязан быть финализирован названным гейтом до кода».
  У Flex аналога не найдено; при этом у Flex есть конвенция `CHECK IN (...)` вместо PG-enum
  (DB_SCHEMA §1) — то есть носитель для такого реестра уже готов.
- **Расширение contract-guard на события** (§4.3): у Flex `src/Events/**` не под гейтом, хотя события —
  такая же публичная поверхность модуля, как `src/Contracts/**`. Однострочная правка регулярки
  в `scripts/contract-guard.sh`.

---

## Сводка источников

**Brain / FLEX-CODE (закрытая волна):** `~/Vaults/Brain/plans/archive/FLEX-CODE/{plan.md,handoff.md,phases/P1..P7.md}`

**flexcrm / plans/flex:**
`30_blueprints/{C-01_code-conventions,C-02_module-anatomy,C-03_component-model,C-05_distribution-install,C-06_product-composition,B-12_workflow-engine,B-22_package-governance,B-26_db-operations-contracts,B-27_tasks-collab,B-32_agentic-surface,B-33_provisioning-multidb,B-34_cross-db-identity,B-35_i18n-geo-currency,B-38_module-map}.md` ·
`10_decisions/{D-003_naming,D-005_guardrails-registry-and-triggers}.md` ·
`60_contracts/DB_SCHEMA.md`

**flexcrm / живой код и доки:** `composer.json` · `bootstrap/providers.php` ·
`modules/{Crm,Documents,Tasks}/src/**` · `docs/dev/contracts-workflow.md` · `AGENTS.md` · `AI-OPTIMIZATION.md`
(`NAMING.md` — это список доменных имён (`oktocrm.ru`/`axioma-crm.ru`/`flexcrm.ru`), не конвенции нейминга)

**flexcrm / plans/FLEX-2:** `plan.md` · `findings/P6-implementation-map.md` · `open-questions.md`

**corex (`~/projects/packages/corex`):** `composer.json` · `LICENSE` · `README.md` · `phpunit.xml` ·
`docs/dev-doctrine.md` · `scripts/{contract-guard.sh,anti-weakening-gate.sh,mutation-check.sh,mutations/*}` ·
`packages/core/src/{Contracts,Events,PubSub}/**` · `packages/modules/src/**` ·
`packages/crm/src/CrmServiceProvider.php` · `plans/archive/COREX-CORE/findings/quality-audit-2026-07-18.md`

**edufy (для §9):** `plans/EDUFY-2/root/10_design/processes/00_FSM_PATTERN.md` ·
`plans/EDUFY-2/root/delta-schema-v2.md` · `docs/03_Dev/Database_Schema (Edufy).md` §4/§5/§6
