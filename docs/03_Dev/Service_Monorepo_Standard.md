---
parent: "[[Edufy]]"
type: standard
tags: [architecture, monorepo, services, laravel, composer, standard]
created: 2026-10-09
updated: 2026-11-29
decision: ADR-006, ADR-007
---

# Стандарт: независимые сервисы в одном репозитории (Laravel/PHP)

Переиспользуемый шаблон «Modular Service-Cell Monorepo» для Edufy и следующих
проектов. Основания и целевая нарезка сервисных ячеек — [ADR-005](ADR/ADR-005_hybrid_service_architecture.md),
[ADR-006](ADR/ADR-006_apps_per_service_monorepo.md) и
[ADR-007](ADR/ADR-007_service_cells_target_architecture.md). Полная спецификация
целевой топологии — [20_TARGET_ARCHITECTURE.md](design/20_TARGET_ARCHITECTURE.md).
Нормативный эталон формулирует проверяемые правила `RULE-*` и связывает их
с архитектурными диаграммами и доказательной базой.
Примеры значений ниже взяты из Edufy; при переносе в другой проект параметризуются
5 тематических групп швов проектного профиля (`ProjectProfile`, см. §14.1, рефакторинг параметризации: `Deferred by Design`).

## 1. Термины и иерархия уровней

В гибридной архитектуре понятия `Domain`, `Bounded Context`, `Module`,
`Service Cell (Application)` и `Process Role` образуют строгую 5-уровневую
иерархию (`Domain → Bounded Context → Module → Service Cell → Process Role`)
и не взаимозаменяемы:

| Термин | Значение | Пример в Edufy |
|---|---|---|
| Domain | Предметная область в таксономии `service.schema.json` (`platform`, `identity`, `education`, `community`, `trust`, `communication`, `storage`, `content`, `ai`, `commerce`, `government`, `public`, `edge`) | `education`, `commerce`, `community` |
| Bounded context | Семантическая граница одной модели, единого языка и неделимых инвариантов (`1 Bounded Context = 1 Module`) | Academic Journal (`Journal`) |
| Модуль (`Module`) | Кодовая реализация bounded context в `modules/<service>/<Module>/`; единица ответственности разработчика/агента, Composer-пакет `edufy/<module-kebab>` | `modules/school/Journal` |
| Service cell (сервисная ячейка / сервис) | Один или несколько модулей, собираемых и развёртываемых вместе; единица релиза, контейнера, `composer.lock` и изоляции БД, представленная одним `apps/<id>` | `school` (`display_name`: `school-core`) |
| Приложение (`Application`) | Каталог `apps/<service>` — тонкий composition root сервисной ячейки | `apps/government` |
| Process role (роль процесса) | Способ запуска контейнера из того же иммутабельного образа; не отдельная ячейка и не владелец данных | Long-running: `http`, `worker`, `scheduler`, `realtime`; release-boundary: `console` |
| Chassis (шасси) | Технические пакеты без доменных бизнес-правил, общие для всех сервисов | `packages/{kernel,runtime,wire,outbox,testing}` |
| Контракт | Декларативная JSON Schema 2020-12 межсервисной операции или события; данные, а не PHP-код | `contracts/school/http/v1/` |
| BFF (Edge cell) | Сервисная ячейка без собственной бизнес-схемы БД (`db.schema: null`, `modules: []`), агрегирующая вызовы к API владельцев | `apps/admin` (`edge-staff`), `apps/student` (`edge-student`) |
| Экземпляр | Конкретная страна, школа, кружок — данные в БД, а не сервис и не каталог кода | — |

В Edufy канонический состав сервисных ячеек зафиксирован в
[ADR-007](ADR/ADR-007_service_cells_target_architecture.md) и
[20_TARGET_ARCHITECTURE.md](design/20_TARGET_ARCHITECTURE.md):
**14 сервисов = 12 owner-cells + 2 schema-less BFF (`admin`, `student`) и 21 доменный модуль**:
- **8 одномодульных owner-cells:** `platform` (`Platform`), `identity` (`Identity`), `moderation` (`Moderation`), `notifications` (`Notifications`), `files` (`Files`), `ai` (`AiCore`), `government` (`Government`), `public` (`Showcase`, схема `public_portal`);
- **4 многомодульных owner-cells:** `school` (`SchoolOrg`, `Contingent`, `Timetable`, `Journal`, `Analytics`, `Clubs` — 6 модулей), `content` (`ContentStudio`, `Library`, `Tutoring` — 3 модуля), `community` (`Social`, `Messenger` — 2 модуля), `commerce` (`Billing`, `Marketplace` — 2 модуля);
- **2 schema-less BFF:** `admin` (`display_name`: `edge-staff`) и `student` (`display_name`: `edge-student`).

Технический `id` сервиса неизменен; отображаемое имя хранится в `service.json.display_name`.

### 1.1. Шкала статусов архитектурных механизмов

Чтобы исключить смешение уже проверяемых гейтами инвариантов с отложенными
решениями, механизмы стандарта классифицируются по 4-уровневой шкале:
- **`Implemented & Gate-Verified`** — реализовано в коде и принудительно проверяется гейтами (`tools/bin/workspace`, `tools/bin/contracts`, `tools/bin/isolation`, `tools/bin/db`, `tools/bin/image`, `tools/bin/gate`, `tools/tests/target-architecture.php`);
- **`Implemented, Operational Proof Pending`** — механизм реализован в коде, но его крайние режимы отказа или инфраструктурные свойства требуют отдельного квалификационного/runtime-доказательства (живой PostgreSQL 16, Docker daemon, продакшен-секреты `CredentialStore` или нагрузочный прогон);
- **`Doc / Config Drift`** — расхождение между целевой нормой стандарта и документацией (`docs/**`), конфигурацией или сборочным контуром (`docker/app.Dockerfile` — двухфазное кэширование слоя зависимостей, `AUD-005` `Deferred-Proposed` до подтверждения базовой метрики сборки), пакетным графом (`modules/school/{SchoolOrg,Contingent}/composer.json` — взаимный `require` `SchoolOrg ⇄ Contingent`) либо локальным кодовым швом (`ConfirmAiCheck::confirm()` — `AUD-010`, заблокировано до реализации request-bound делегирования AI-учётных данных);
- **`Deferred by Design`** — архитектурный шов заложен осознанно, а сама реализация отложена до срабатывания явно сформулированных измеримых триггеров (для каждого отложенного механизма фиксируются обоснование отложения и обязательный триггер возврата: §3.1, §3.3, §6.2, §7, §8.2, §8.3, §9.1, §14).

## 2. Структура репозитория

```text
apps/<service>/               тонкое Laravel-приложение сервиса (14 сервисов, без бизнес-кода)
  composer.json composer.lock собственный изолированный граф зависимостей ячейки
  artisan service.json        манифест состава/процессов/контрактов (service.schema.json)
  bootstrap/app.php           тонкая конфигурация через packages/runtime
  bootstrap/providers.php     явный список providers модулей и пакетов
  config/                     только отличия сервиса; секреты — через env
  public/index.php            входная точка HTTP-роли
  tests/Boot tests/Component  проверки композиции и поведения целого сервиса
modules/<service>/<Module>/   доменный модуль (21 модуль); владелец = родительский каталог <service>
  composer.json CONTEXT.md    пакет edufy/<module-kebab>, extra.edufy.{service,module,short,depends_on,packages}
  src/{Domain,Application,Infrastructure,Presentation,Contracts,Policies}
  src/<Module>ServiceProvider.php
  database/migrations         объекты только schema своего сервиса
  routes/ resources/ config/
  tests/{Unit,Application,Integration}
packages/<name>/              chassis: kernel, runtime, testing, wire, outbox
contracts/<producer>/         http/vN/*.schema.json, http/vN/operations.json,
                              events/<name>/vN.schema.json; _shared/ — envelope/errors;
                              _cutover/ — реестр переносов контрактов (adr-007.json)
architecture/                 schemas/*.schema.json, manifests/{profiles,modules,data-ownership}.json,
                              generated/modules/<Module>.json и генерируемые реестры (workspace manifest --write)
docker/                       базовый образ, app.Dockerfile, compose-конфигурации
tests/System/                 сквозные проверки нескольких сервисов
tools/                        отдельный composer-проект QA + гейты tools/bin/* и tools/tests/*
docs/ plans/ audits/
```

Корень репозитория — workspace, а не приложение: в нём нет `app/`,
`bootstrap/`, `routes/` и общего продуктового `vendor/`.

Для BFF с локальной presentation-логикой `service.json.app_providers` явно перечисляет
`App\…ServiceProvider`. Штатный `new-service` генерирует production PSR-4 `App\` → `src/`
и список провайдеров; бизнес-модули и доменные модели остаются у сервисов-владельцев (`owner`).
Schema-less компонент может объявить companion owner fixtures в `tests/owner-boundaries.json`;
прямой SQL самого BFF при этом остаётся отключённым (`db.schema: null`).

## 3. Правила зависимостей, графы и мобильность модулей

| Кто | Может требовать | Не может |
|---|---|---|
| `apps/<s>` | все модули `modules/<s>/*`, `packages/*`, сторонние пакеты | модули других сервисов (`W4`, `W5`), другие `apps/*`, доменную логику (контролируется отсутствием бизнес-кода в `apps/` и гейтом `W4`) |
| `modules/<s>/<M>` | `<Neighbor>\Contracts\*` модулей того же `modules/<s>/*` (зависимости пакетов `composer.json` — `W2`; послойные зависимости проверяются Deptrac), `packages/*`, сторонние пакеты | модули других сервисов (`W2` и изолированный per-app Composer autoloading), внутренние слои соседей (по архитектурной норме разрешён только `<Neighbor>\Contracts\*`; при этом в `tools/deptrac/layers.yaml:L8-L26` все 5 слоёв — `Domain`, `Contracts`, `Application`, `Infrastructure`, `Presentation` — заданы глобальными паттернами по репозиторию и не различают собственный и соседний модуль внутри одной ячейки, поэтому по-модульный статический гейт границ внутри ячейки имеет статус `Deferred by Design`), `apps/*` |
| `packages/*` | другие `packages/*`, сторонние пакеты | `modules/*`, `apps/*` (`W3`), доменные термины проекта |
| `contracts/*` | ничего (это декларативные схемы данных) | PHP-код |
| `tests/System` | HTTP/SQL доступ к запущенным сервисам | autoload кода сервисов |

- Модуль принадлежит ровно одному сервису (`W1`, `W5`). Перенос модуля — `git mv` между
  каталогами сервисов по протоколу §3.3 и ADR, никогда не «подключение модуля ещё в одно приложение» (`W5` проверяет, что каждый модуль требуется не более чем одним `apps/<s>/composer.json`).
- Одинаковое бизнес-правило не копируется: у него один владелец, остальные
  вызывают его контрактную операцию или потребляют событие. Совпадение формы DTO у разных потребителей дубликатом не является.
- Внутри каждого модуля действует направленный граф слоёв (`tools/deptrac/layers.yaml:L8-L26`, запускаемый отдельным шагом в `tools/bin/gate:L264`, с храповиком исторических исключений `tools/deptrac/baseline.yaml:L1-L757`, содержащим **434 зафиксированные пары классов по 321 исходному классу** и блокирующим только новые пары нарушений сверх baseline, в дополнение к проверкам в `tools/tests/static-arch/run.php`; коллекторы 5 слоёв в `layers.yaml` глобальны по репозиторию):
  - `Domain` и `Contracts` — образуют базовое ядро контрактов и доменной модели (`Domain: [Contracts]`, `Contracts: [Domain]`); для новых и рефакторируемых модулей целевой стандарт запрещает зависимости `Domain` от прикладных и инфраструктурных слоёв (тогда как в историческом коде `baseline.yaml` удерживает унаследованные пары `Domain -> Application/Infrastructure`);
  - `Application` — по правилу `layers.yaml` зависит только от `Domain` и `Contracts` (унаследованные пары `Application -> Infrastructure` заморожены в `baseline.yaml` без права добавления новых);
  - `Infrastructure` — зависит от `Domain`, `Application`, `Contracts`;
  - `Presentation` — зависит от `Application`, `Domain`, `Contracts` (и в текущем конфиге `layers.yaml` технически допускает `Infrastructure`, но в целевом коде обращается к инфраструктуре через `Application` и контейнеры).

### 3.1. Три раздельных графа зависимостей

В архитектуре разделяются три ортогональных графа с собственными инвариантами:

1. **Static Composer & Deptrac Graph (Compile-Time DAG по `extra.edufy.depends_on` и межсервисная изоляция `W2`–`W5` — `Implemented & Gate-Verified`; взаимный `require` `SchoolOrg ⇄ Contingent` в `composer.json` — `Doc / Config Drift`; по-модульное разделение пространств имён внутри многомодульной ячейки — `Deferred by Design`):**
   - `packages/*` образуют нижний слой шасси и не зависят от `modules/*` или `apps/*` (`W3`);
   - модули одной ячейки могут требовать в `composer.json` только пакеты своего сервиса и шасси (`W2`), импортировать у соседей по архитектурной норме только публичное пространство имён `<Neighbor>\Contracts\*` (в `tools/deptrac/layers.yaml:L8-L26`, запускаемом в `tools/bin/gate:L264` поверх храповика `tools/deptrac/baseline.yaml:L1-L757` из 434 пар по 321 классу, все 5 слоёв `Domain`, `Contracts`, `Application`, `Infrastructure`, `Presentation` заданы глобально по репозиторию и не различают собственный и соседний модуль внутри одной ячейки; по-модульный статический контроль внутриячеечных импортов имеет статус `Deferred by Design`: обоснование — в репозитории только 4 многомодульные ячейки и пакетный граф ограничен `W2`; обязательный триггер возврата — перед добавлением нового модуля в многомодульную ячейку или выносом модуля по §3.3) и образовывать направленный ациклический граф (DAG): ацикличность декларативного графа `extra.edufy.depends_on` принудительно проверяется топологической сортировкой `orderModules()` в `tools/bin/lib/workspace.php:L798-L825` (`Implemented & Gate-Verified`, где `Contingent` зависит от `SchoolOrg` в одностороннем порядке), тогда как в `composer.json` `require` ядра `school` между `modules/school/SchoolOrg/composer.json:L8` (`"edufy/contingent"`) и `modules/school/Contingent/composer.json:L10` (`"edufy/school-org"`) сейчас сохраняется взаимный `require` (`Doc / Config Drift`, так как `W2` проверяет принадлежность одной ячейке, но не ацикличность `require`);
   - приложение `apps/<service>` подключает ровно те модули, которые перечислены в его `service.json.modules` (`W4`), и ни один модуль не подключается двумя сервисами (`W5`).
2. **Runtime Synchronous Call Graph (Request-Time DAG, глубина $\le 2$ owner-hop — таймауты и ACL `Implemented & Gate-Verified`; статический анализатор глубины $\le 2$ и циклов `Deferred by Design`):**
   - цепочка синхронных межъячеечных вызовов (`WireClient::call` → `WireKernel::handle`) на один входящий запрос по архитектурному стандарту не должна превышать **2 последовательных переходов между владельцами** (`Edge/Caller → Cell A → Cell B`; автоматический статический анализатор транзитивной глубины $\le 2$ и циклов по `provides.http`/`consumes.http` имеет статус `Deferred by Design`: обоснование — текущие синхронные цепочки обозримы в `architecture/manifests/` и ограничены в рантайме `WireClient::BUDGETS`; обязательный триггер возврата — перед добавлением новой синхронной owner-to-owner HTTP-зависимости, где целевая ячейка сама имеет непустой `consumes.http`, либо при росте общего числа HTTP-операций в `operations.json` свыше 150);
   - синхронные циклы вида `A → B → A` строго запрещены (например, операция `platform.tenants.read` обязана отвечать исключительно из локальной схемы `platform` и никогда не делает синхронный вызов в `school`);
   - каждый вызов ограничен бюджетами `WireClient::BUDGETS` (`connect = 0.5s`, `default = 2.0s`, `sensitive = 8.0s`), проверяется по спискам `ports` в `operations.json` и `CredentialStore` (`config('<owner>.wire.credentials')`) и запрещён внутри открытой SQL-транзакции (§8.1).
3. **Asynchronous Event Topology (Directed Graph with Loop Guard — дедупликация доставки и условное упорядочивание `RevisionedEvent` `Implemented & Gate-Verified`; детектор каузальных реактивных петель `A ⇄ B` и сквозной `causation_id` — `Deferred by Design`):**
   - в отличие от синхронного графа, асинхронный обмен событиями через `OutboxWriter` → `Relay` → `FencedConsumer` допускает взаимную публикацию событий между ячейками `A` и `B`;
   - защита от повторной доставки одного и того же `event_id` обеспечивается прямой SQL-дедупликацией в `<schema>.carrier_inbox` внутри `FencedConsumer::apply()` (`packages/outbox/src/FencedConsumer.php:L94-L97, L105-L108`), а для событий, реализующих интерфейс `RevisionedEvent` (`if ($event instanceof RevisionedEvent)` в `OutboxWriter::append()`, `packages/outbox/src/OutboxWriter.php:L26-L31, L52-L59`), — обязательным `aggregate_revision >= 1` и проверкой монотонности `cursor_revision` в разрезе `(consumer_key, aggregate_id)` в `FencedConsumer`;
   - при этом для реактивных цепочек вида `Event A (агрегат X) → Handler B → новый Event B (агрегат Y) → Handler A` защита сейчас опирается на идемпотентность доменных переходов состояний в хендлерах, а сквозная передача непустых `correlation_id`/`causation_id` в `OutboxWriter::append()` и `EventCodec::envelope()` и автоматический детектор каузальных циклов имеют статус `Deferred by Design` (обоснование: текущие доменные события не образуют двунаправленных реактивных петель `A ⇄ B`; обязательный триггер возврата: перед появлением первой двунаправленной реактивной цепочки событий `A ⇄ B`).

### 3.2. Два способа внутриячеечной связи и инварианты Intra-Cell Contribution

Внутри многомодульной сервисной ячейки (`school`, `content`, `community`, `commerce`) разрешены ровно два легитимных способа типизированного взаимодействия модулей (`Implemented & Gate-Verified`):

1. **Прямой контракт соседа (`<Neighbor>\Contracts\*`) — для когезивного ядра ячейки:**
   - Применяется между модулями одного доменного ядра, которые разделяют жизненный цикл и не планируются к раздельному деплою (например, `Timetable` и `Journal` напрямую импортируют `SchoolOrg\Contracts\*`).
   - Создавать поверх `<Neighbor>\Contracts\*` искусственные дублирующие порты и прокси-адаптеры для неразрывного ядра запрещено.
2. **Собственный порт потребителя (`<Module>\Application\Ports\<Owner>\<Port>` + `Local<Port>`) — для мобильных и межсервисных границ:**
   - Применяется для всех межсервисных вызовов (с биндингом на `Http<Port>`), а также внутри ячейки для модулей-кандидатов на будущий вынос (например, `Clubs` внутри `school` работает через 11 портов `Clubs\Application\Ports\School\*`, связанных в `ClubsServiceProvider::registerConsumerAdapters()` на `modules/school/Clubs/src/ClubsServiceProvider.php:L185-L197` с `Clubs\Infrastructure\School\Local*`).
   - Все межсервисные порты потребителей (сейчас 202 записи по репозиторию, включая 8 записей внешних портов `Clubs` в `contracts/{files,identity,platform}/http/v1/operations.json`) декларируются в `contracts/<owner>/http/v1/operations.json` (`ports`) и верифицируются гейтом `C3` (`php tools/bin/contracts check`), тогда как внутриячеечные локальные порты мобильного модуля (`Clubs\Application\Ports\School\*`) в ко-лоцированном режиме верифицируются ревизией интерфейсов и `ClubsServiceProvider` и выносятся в `contracts/school/http/v1/operations.json` при выделении ячейки (§3.3, Критерий 4 — `Deferred by Design`).

Для полиморфного расширения базового модуля вторичными модулями той же ячейки без инверсии зависимостей применяется паттерн **Intra-Cell Contribution** (`VisibilityDispatcher`, `AudienceContributions`, общий `WIRE_HANDLERS`), для которого обязательны **4 инварианта безопасности**:
1. **Единственный владелец ключа (`Single Owner per Key`):** каждый `object_type`, `selector` или `operation_id` регистрируется ровно один раз; в `VisibilityDispatcher::register()` (`modules/school/SchoolOrg/src/Presentation/Internal/VisibilityDispatcher.php:L22-L29`) и `AudienceContributions::register()` (`modules/school/Contingent/src/Presentation/Internal/AudienceContributions.php:L16-L35`) дубликат немедленно выбрасывает `\LogicException`, а в `HandlerRegistry::bind()` (`packages/wire/src/Server/HandlerRegistry.php:L37-L59`) при повторной регистрации уже связанного `operation_id` (равно как и для необъявленной операции) немедленно выбрасывается `\InvalidArgumentException` до мутации `$handlers`, `$authorizers`, `$preparers` и `$revalidators` с сохранением всех исходных колбэков (`Implemented & Gate-Verified`, проверяется в `packages/wire/tests/KernelTest.php`).
2. **Отказ по умолчанию (`Fail-Closed on Unknown Key`):** неизвестный селектор или тип объекта никогда не трактуется как «разрешено» и приводит к детерминированному отказу (`VisibilityDispatcher::check()` в `modules/school/SchoolOrg/src/Presentation/Internal/VisibilityDispatcher.php:L34-L45` при неизвестном `object_type` возвращает `new HandlerResult(['result' => ['visible' => false, 'revision' => 0]])`, делегируя известные типы контрибьюторам вроде `ClubVisibilityHandler` в `modules/school/Clubs/src/Presentation/Internal/ClubVisibilityHandler.php:L28-L70`, а `AudienceContributions::for()` возвращает `?Closure` / `null` → отказ вызывающего кода).
3. **Резолв через контейнер внутри замыкания (`Stateless Singleton`):** singleton-реестр хранит только фабричные замыкания `fn () => $this->app->make(...)` и никогда не захватывает в `use (...)` состояние запроса, актора, `TenantContext` или транзакции.
4. **Проверка полномочий до диспетчеризации (`Pre-Dispatch Authority Enforcement`):** вызов зарегистрированного вкладчика допускается только после успешной проверки прав вызывающего сервиса (`WireKernel`) и принадлежности ресурса к `TenantContext`.

### 3.3. Cell Mobility Protocol (Протокол переноса модуля в отдельную ячейку)

Перенос модуля из многомодульной ячейки в собственную сервисную ячейку `apps/<new_service>` с переключением биндингов `Local<Port>` → `Http<Port>` **без переписывания слоёв `Domain/` и `Application/`** (после выполнения пред-экстракционной подготовки критериев 1–5; для эталонного мобильного модуля `Clubs` критерии 2, 4, 5, 6 и удаление локальных адаптеров из `composer.json` имеют статус `Deferred by Design`: обоснование — пока `Clubs` ко-лоцирован в `school`, вызовы `Local*` работают в памяти одной БД; обязательный триггер возврата — срабатывание $\ge 3$ триггеров выделения `Clubs` по `ADR-005`) возможен только при выполнении **6 обязательных критериев готовности (`Extraction Readiness Criteria`)**:

1. **Полный шов портов потребителя (`100% Consumer Port Seam`):** в `Domain/` и `Application/` выносимого модуля нет ни одного прямого импорта соседних модулей ячейки (все обращения идут через `<Module>\Application\Ports\<Owner>\*`: для `Clubs` 8 записей внешних портов к `files`, `identity` и `platform` в `contracts/{files,identity,platform}/http/v1/operations.json` проверяются гейтом `C3` (`php tools/bin/contracts check`, `Implemented & Gate-Verified`), а наличие 11 внутриячеечных портов `Clubs\Application\Ports\School\*` (`modules/school/Clubs/src/Application/Ports/School/*.php`), их биндинг на `Local*` в `modules/school/Clubs/src/ClubsServiceProvider.php:L185-L197` и отсутствие прямых импортов соседних модулей в `modules/school/Clubs/src/{Domain,Application}` подтверждены прямой ревизией кода, так как локальные 11 портов до выноса в `contracts/school/http/v1/operations.json` не объявлены). На момент фактического выноса (`Deferred by Design`) эти 11 портов декларируются в `contracts/school/http/v1/operations.json` (Критерий 4, попадая под проверку `C3`), а из `modules/<service>/<Module>/composer.json` удаляются зависимости `require` на соседние модули ячейки (в `modules/school/Clubs/composer.json:L6-L18` сейчас указаны `"edufy/contingent"`, `"edufy/journal"`, `"edufy/school-org"` для локальных адаптеров `Clubs\Infrastructure\School\Local*` и внутриячеечных `SchoolWireScope`/`VisibilityDispatcher`/`AudienceContributions`, после удаления которых запрет прямых импортов дополнительно принудительно контролируется автозагрузчиком Composer и гейтами `W2`/`isolation`).
2. **Отсутствие вызовов портов внутри SQL-транзакции и под блокировкой (`Zero Port Calls Inside DB Transaction / Under Lock`, `Deferred by Design` для `Clubs`):** ни один сценарий или фоновая джоба выносимого модуля не вызывает `Application\Ports\*` при `DB::transactionLevel() > 0` или после `lockForUpdate()` (все сценарии, такие как `MaterializeClubSessionsJob::materialize()` в `modules/school/Clubs/src/Application/Materialization/MaterializeClubSessionsJob.php:L43-L111`, перед физическим выносом приводятся к 3-фазной модели §8.1; иначе после переключения на `Http<Port>` вызов будет заблокирован `WireClient::refuseInsideTransaction` с кодом `wire.in_transaction`).
3. **Отсутствие межмодульных SQL Foreign Keys для выносимого модуля (и соблюдение гейта `W9`):** гейт `W9` (`tools/bin/workspace:L375-L413`) запрещает любые межсервисные FK и необъявленные межмодульные FK, допуская внутри ячейки FK только на таблицы тех соседних модулей, которые явно объявлены в `composer.json` `require` когезивного ядра. Для выносимого (мобильного) модуля действует более строгое правило: его собственные таблицы (`owns_tables` в `architecture/manifests/modules.json` и `architecture/manifests/data-ownership.json`, агрегируемые в `architecture/generated/modules/<Module>.json` командой `php tools/bin/workspace manifest --write`) не имеют **никаких** внешних ключей на таблицы соседних модулей ячейки и не являются целью FK со стороны соседей. Для `Clubs` все 7 таблиц владения (`org_clubs`, `org_club_schedules`, `org_club_members`, `org_club_staff`, `org_club_staff_verifications`, `org_club_sessions`, `org_club_attendance` в миграциях `modules/school/Clubs/database/migrations/2026_09_15_010000_create_org_clubs_table.php` .. `modules/school/Clubs/database/migrations/2026_09_15_020010_add_verification_id_to_org_club_staff_table.php`, `architecture/manifests/data-ownership.json` и `architecture/generated/modules/Clubs.json:L65-L73`) имеют внутренние FK исключительно внутри графа таблиц самого `Clubs` (`org_clubs`, `org_club_schedules`, `org_club_sessions`, `org_club_staff_verifications`) и **`0` межмодульных FK** (что сейчас подтверждается прямой проверкой миграций `2026_09_15_*.php` и `data-ownership.json`, так как пока `edufy/{contingent,journal,school-org}` остаются в `modules/school/Clubs/composer.json:L6-L18`, сам гейт `W9` технически разрешал бы FK на их таблицы; после удаления этих зависимостей из `modules/school/Clubs/composer.json` при выносе — `Deferred by Design` — запрет любых межмодульных FK принудительно блокируется и гейтом `W9`).
4. **Укрупнение гранулярности (`Coarse-Grained Wire Aggregation`, `Deferred by Design`):** мелкие локальные обращения к одному владельцу агрегируются в крупнозернистую контрактную операцию в `contracts/<owner>/http/v1/operations.json` (1–2 сетевых вызова на сценарий).
5. **Развязка внутриячеечных Contribution-реестров (`Deferred by Design`):** регистрации в `WIRE_HANDLERS`, `VisibilityDispatcher` и `AudienceContributions` (а также `SchoolWireScope` в `Presentation/Internal/*`) переводятся на собственный `WireKernel` новой ячейки или явную маршрутизацию.
6. **Миграция владения данными, очередей и контрактов (`Deferred by Design`):** перенос таблиц `owns_tables` (из `architecture/manifests/{modules,data-ownership}.json`) в схему `<new_service>` с ролями `<new_service>_runtime` и `<new_service>_migrator`, перенос очередей в `apps/<new_service>/service.json`, обновление `contracts/_cutover/adr-007.json` и прогон `php tools/bin/workspace manifest --write`.

## 4. Composer

Приложение объявляет path-репозитории **только своих** каталогов — чужой
модуль не разрешается даже при ошибочном `require`:

```json
{
  "name": "edufy/app-government",
  "type": "project",
  "require": {
    "php": "~8.5.0",
    "laravel/framework": "^13.8",
    "edufy/government": "dev-main",
    "edufy/kernel": "dev-main",
    "edufy/outbox": "dev-main",
    "edufy/runtime": "dev-main",
    "edufy/wire": "dev-main"
  },
  "require-dev": { "edufy/testing": "dev-main" },
  "repositories": [
    {
      "type": "path",
      "url": "../../packages/*",
      "options": {
        "reference": "config",
        "versions": {
          "edufy/kernel": "dev-main",
          "edufy/outbox": "dev-main",
          "edufy/runtime": "dev-main",
          "edufy/testing": "dev-main",
          "edufy/wire": "dev-main"
        }
      }
    },
    {
      "type": "path",
      "url": "../../modules/government/*",
      "options": {
        "reference": "config",
        "versions": { "edufy/government": "dev-main" }
      }
    }
  ],
  "extra": {
    "laravel": { "dont-discover": ["*"] },
    "edufy": { "service": "government" }
  },
  "config": { "sort-packages": true, "optimize-autoloader": true }
}
```

Модуль — обычный библиотечный пакет; `repositories` в нём не действуют, их задаёт приложение:

```json
{
  "name": "edufy/journal",
  "type": "library",
  "require": {
    "php": "^8.4",
    "laravel/framework": "^13.8",
    "edufy/contingent": "dev-main",
    "edufy/kernel": "dev-main",
    "edufy/outbox": "dev-main",
    "edufy/runtime": "dev-main",
    "edufy/school-org": "dev-main",
    "edufy/timetable": "dev-main",
    "edufy/wire": "dev-main"
  },
  "autoload": { "psr-4": { "Journal\\": "src/" } },
  "autoload-dev": { "psr-4": { "Journal\\Tests\\": "tests/" } },
  "extra": {
    "edufy": {
      "service": "school",
      "module": "Journal",
      "short": "journal",
      "depends_on": ["Platform", "Identity", "SchoolOrg", "Timetable", "Contingent", "AiCore", "Files"],
      "packages": []
    },
    "laravel": { "providers": ["Journal\\JournalServiceProvider"] }
  }
}
```

- Версия внутреннего пакета не должна зависеть от имени Git-ветки: она задаётся
  явно через `options.versions` path-репозитория, иначе `composer.lock`
  меняется на каждой ветке.
- Локально path-пакеты симлинкуются (быстрая правка). В CI и Docker —
  `COMPOSER_MIRROR_PATH_REPOS=1` (не писать `"symlink": true` в repository —
  это перекрывает переменную окружения).
- Lock не фиксирует содержимое path-пакетов. Идентичность релиза:
  `service + Git SHA + lock-hash (content-hash в tools/bin/image:L169 / sha256(apps/<s>/composer.lock) в tools/bin/lib/vendor-sync.php:L22) + digest базы + digest образа`.
- Private пакеты — точный commit в tracked manifest и скрипт получения (`php tools/bin/fetch-private`); никаких плавающих веток и внешних путей вне репозитория.

## 5. `service.json`

Единственный ручной манифест состава сервисной ячейки, строго валидируемый по
[architecture/schemas/service.schema.json](../../architecture/schemas/service.schema.json)
(`additionalProperties: false`); сводки в `architecture/generated/modules/<Module>.json` и
`architecture/generated/` генерируются из него, `modules/<service>/<Module>/composer.json`
(`extra.edufy`) и `architecture/manifests/{profiles,modules,data-ownership}.json`
через `php tools/bin/workspace manifest --write` (проверяется `W8`).

Актуальный валидный пример (`apps/government/service.json`):

```json
{
  "id": "government",
  "display_name": "government",
  "domain": "government",
  "criticality": "tier-1",
  "data": {
    "classifications": [
      "pii",
      "aggregated"
    ]
  },
  "kind": "owner",
  "modules": [
    "Government"
  ],
  "skeleton_modules": [],
  "suites_absent": [
    "Government:unit"
  ],
  "db": {
    "schema": "government",
    "sql_capabilities": [],
    "sql_capability_consumes": [
      "K1",
      "K2"
    ]
  },
  "processes": {
    "http": {},
    "worker": {
      "queues": [
        "government"
      ]
    },
    "scheduler": {},
    "console": {}
  },
  "provides": {
    "http": [
      "government.jurisdictions.change",
      "government.jurisdictions.read",
      "government.reports.request",
      "government.reports.status",
      "government.tenants.read",
      "government.territories.read",
      "government.vetting.approval_status",
      "government.vetting.approve",
      "government.visibility.check"
    ],
    "events": [
      "gov.school.jurisdiction_changed",
      "gov.vetting_notification.requested"
    ]
  },
  "consumes": {
    "http": [
      "files.attach_file.attach",
      "files.attachments.prepare",
      "files.attachments.status",
      "files.downloads.authorize",
      "files.replace_attachments.replace",
      "files.uploads.create",
      "identity.global_grants.holders",
      "identity.principal.resolve",
      "identity.principals.validate",
      "moderation.prescreen.request",
      "moderation.prescreen.status",
      "platform.lifecycle_school_directory.read",
      "platform.settings.snapshot_v2",
      "school.facts.read"
    ],
    "events": [
      "analytics.school_facts.published",
      "platform.settings.snapshot_changed"
    ]
  }
}
```

Обязательные поля по `architecture/schemas/service.schema.json`:
- `id` (`^[a-z][a-z0-9]*$`), `display_name`, `kind` (`owner` или `bff`), `domain`, `criticality` (`tier-0`..`tier-3`);
- `data.classifications` — массив категорий данных сервиса (`pii`, `minors`, `academic`, `financial`, `safety`, `contact`, `user_content`, `content`, `ai_artifacts`, `aggregated`, `public`, `operational`);
- `modules` — массив PascalCase-имён модулей из `modules/<id>/*` (для BFF — `[]`); опционально `skeleton_modules`, `suites_absent`, `app_providers`;
- `db` — `schema` (имя PostgreSQL-схемы владельца или `null` для BFF), `sql_capabilities` (предоставляемые / находящиеся во владении исключения из закрытого списка `K1`, `K2`: `["K1"]` у `identity`, `["K2"]` у `files`, `[]` у остальных сервисов) и `sql_capability_consumes` (авторизованные потребители среди runtime `LOGIN`-ролей: `K1` — все 12 owner-сервисов и `[]` у BFF; `K2` — только `school` и `government`, но никогда `files_runtime`, поскольку `files.commit_binding_v1` вызывается другими владельцами; семантика и сортировка принудительно проверяются гейтом `W11` в `tools/bin/workspace` по политике `tools/bin/lib/sql-capabilities.php` и применяются при выдаче прав в `tools/bin/db`);
- `processes` — обязательные `http` и `console`, а также опциональные `worker` (с непустым списком `queues`), `scheduler`, `realtime`. Процессы, не перечисленные в `processes`, для сервиса не запускаются;
- `provides` и `consumes` — плоские массивы канонических трёхсегментных идентификаторов HTTP-операций и событий (`^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`).

## 6. Приложение, процессы и сигналы здоровья

```php
<?php // apps/government/bootstrap/app.php
return Edufy\Runtime\Service::configure(basePath: dirname(__DIR__), id: 'government')->create();
```

`packages/runtime` задаёт единые настройки шасси: liveness `/up`, readiness `/ready`,
канонические JSON-ошибки, перевод `CapabilityUnavailable` в `503` с кодом причины,
`withEvents(discover: false)`, гигиену соединений БД (`ConnectionHygiene::resetAll`
на `JobProcessing`, сбрасывающую только состояние PostgreSQL-соединений при `transactionLevel() === 0` без очистки `scoped`-контейнера) и общие настройки логирования/очередей. Сервис хранит в `config/`
только свои отличия.

| Роль | Тип | Команда / запуск | Правило |
|---|---|---|---|
| `http` | Long-running | FPM/nginx образа | только маршруты своих модулей, роль БД `<schema>_runtime` (без DDL) |
| `worker` | Long-running | `artisan queue:work --queue=<service.json>` | только свои очереди (`apps/<s>/service.json.processes.worker.queues`) + `Relay`/`FencedConsumer`/`IntentWorker`, `stop_grace_period: 90s` |
| `scheduler` | Long-running | `artisan schedule:work` | строго одна активная реплика или lease-lock; задачи идемпотентны |
| `realtime` | Long-running | `artisan reverb:start` | только у объявившего сервиса (`community`; в `compose.prod.yaml` сейчас явно заблокирован под `profiles: ["realtime"]` до установки `laravel/reverb` в `apps/community`) |
| `console` | Release-boundary (one-shot) | `artisan <command>`; `migrate --force`, `release-catalogs` | не демонизируется; роль `<schema>_migrator` доступна только на шаге миграции; DDL-обслуживание партиций (`ai:ensure-partitions`) выполняется через `php tools/bin/db maintenance ai ai:ensure-partitions` |

> **Топология `compose.prod.yaml` (`Implemented & Gate-Verified`):** корневой [`compose.prod.yaml`](../../compose.prod.yaml) рендерится и проверяется генератором `tools/bin/compose-prod` (`--write` / `--check`) из `apps/*/service.json` в каноническую 14-сервисную топологию ячеек: 14 сервисов `http`, 12 `worker` (каждый строго со своими очередями `--queue=<service.json>`), 11 `scheduler` (`public` без планировщика, BFF без `worker`/`scheduler`), раздельные `EDUFY_<ID>_APP_KEY`, тома `<id>_storage`, per-cell runtime-логины БД (`<schema>_runtime`) для 12 owner-ячеек и schema-less BFF (`admin`, `student`) без учётных данных БД (`depends_on` только на `redis`). Сервис `community-realtime` явно заблокирован под `profiles: ["realtime"]` (`restart: "no"`, код выхода `78`) до установки `laravel/reverb`, а `ai:ensure-partitions` исключён из runtime-планировщика `ai` и перенесён в maintenance-путь `php tools/bin/db maintenance ai ai:ensure-partitions` ([Recovery_Runbook.md](Recovery_Runbook.md)).

Кеши `config/routes/events` строятся **в контейнере сервиса** из его окружения;
общих томов `bootstrap/cache` между сервисами нет. На границе релиза перед
переключением трафика выполняются миграции (`<schema>_migrator`), допуск образов
через `tools/bin/release-admit` и синхронизация каталогов через
`tools/bin/release-catalogs`, проверяющий неизменяемый `@sha256` digest образа и
совпадение лейбла `net.edufy.service`.

### 6.1. Трёхуровневая модель Health (`Liveness / Readiness / Progress`)

Во избежание каскадных перезапусков контейнеров при временной деградации соседей
действует строгое разделение сигналов здоровья (`Liveness`, `Readiness` и `Progress` — `Implemented & Gate-Verified`):
1. **`Liveness` (`GET /up`, `HealthController`):** возвращает `200 {"status": "up", "service": "<id>"}` и проверяет только то, что PHP-процесс и HTTP-сервер живы. **Категорически запрещено** обращаться в `/up` к БД, Redis или соседним сервисам. Оркестратор перезапускает контейнер только по `/up`.
2. **`Readiness` (`GET /ready`, `ReadinessController`):** проверяет доступность собственной схемы PostgreSQL (`SELECT 1`, если `runtime.schema !== null`) и порогов локального outbox через `CarrierMetrics::outbox()` (`outbox_age <= 300s`, `outbox_dead <= 0`; Redis в `ReadinessController` не опрашивается), не обращаясь к соседним ячейкам по сети. Отказ `/ready` временно выводит реплику из балансировщика и поднимает алерт, но **не перезапускает контейнер**.
3. **`Progress` (фоновые роли `worker` / `scheduler`):** помимо метрик очереди `CarrierMetrics::outbox()` в `/ready`, в `packages/runtime` реализованы и подключены к [`compose.prod.yaml`](../../compose.prod.yaml) локальные heartbeat-пробы `ProgressHeartbeat` (`packages/runtime/src/Observability/ProgressHeartbeat.php`) + команда `php artisan runtime:progress-check` (`packages/runtime/src/Console/ProgressCheckCommand.php`, подключены в `packages/runtime/src/RuntimeServiceProvider.php`): роль `worker` обновляет heartbeat на событиях `Looping` и `JobProcessed` (`--max-age=180`), а `scheduler` — на `CommandFinished` строго для команды `schedule:run` (`--max-age=150`). Проверка выполняется с нулевым числом обращений к БД (локальный атомарный файл), отклоняет метки из будущего за пределами допуска (`future_timestamp`, порог сдвига 5 с), устаревшие/отсутствующие/битые файлы и несовпадение сервиса/роли/кода выхода; проба предназначена для алертинга и диагностики зависших процессов без рециркуляции контейнеров при сбоях БД.

### 6.2. Квалификационный стандарт для Long-Running HTTP Runtime (`Deferred by Design`)

Перевод HTTP-роли со stateless PHP-FPM на резидентный воркер (Laravel Octane /
FrankenPHP / RoadRunner) имеет статус **`Deferred by Design`** до появления
измеримого триггера CPU-нагрузки на bootstrap и допускается только после
прохождения 6 квалификационных проверок:
1. Принудительная очистка `TenantContext`, Auth-гвардов, `CorrelationContext` и `scoped`-контейнера на каждый HTTP-запрос;
2. Доработка и подключение `ConnectionHygiene::resetAll()` между HTTP-запросами: сейчас `ConnectionHygiene::reset()` (`packages/runtime/src/Database/ConnectionHygiene.php:L22-L54`) на событии `JobProcessing` выполняет `RESET ALL; SELECT pg_advisory_unlock_all()` и восстанавливает `search_path`/`timezone` только при `transactionLevel() === 0` (возвращая `false` при `transactionLevel() > 0`), поэтому перед включением резидентного HTTP-рантайма обязательно добавление принудительного `ROLLBACK` незакрытых транзакций;
3. Аудит всех `singleton`-сервисов на отсутствие захваченного request/tenant-состояния;
4. Квалификационный тест $\ge 50$ последовательных мульти-тенантных и мульти-акторных запросов в одном процессе воркера без перезапуска;
5. Тест гарантированного восстановления чистого состояния воркера и `DB::transactionLevel() === 0` после неперехваченного исключения посреди открытой транзакции;
6. Соблюдение бюджета памяти ($\le 5\text{ MB}$ прироста RSS на 1 000 запросов после прогрева) и лимита рециркуляции `--max-requests`.

## 7. Образ и кэширование слоёв

Изолированный образ сервиса собирается через `tools/bin/image build <service>` по
[`docker/app.Dockerfile`](../../docker/app.Dockerfile): в staging-контекст сборки
попадают только `packages/`, `contracts/{_shared,<service>,<consumed owners>}/`,
`modules/<service>/`, `apps/<service>/` и закреплённые `.private/` пакеты этого сервиса.

```dockerfile
ARG BASE_IMAGE            # закреплён по digest (docker/app.Dockerfile:L4-L46)
FROM ${BASE_IMAGE} AS build
ARG SERVICE
ARG BOOT_PROBE=strict
USER root
WORKDIR /repo
COPY packages/ packages/
COPY contracts/ contracts/
COPY modules/${SERVICE}/ modules/${SERVICE}/
COPY apps/${SERVICE}/ apps/${SERVICE}/
COPY .private/ .private/
ENV COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_ALLOW_SUPERUSER=1
RUN composer -d apps/${SERVICE} install --no-dev --no-scripts --prefer-dist \
      --classmap-authoritative --no-interaction --no-progress
RUN mkdir -p build-report \
 && if php apps/${SERVICE}/artisan package:discover > build-report/package-discover.txt 2>&1; then \
        echo ok > build-report/package-discover.status; \
    elif [ "${BOOT_PROBE}" = "record" ]; then \
        echo failed > build-report/package-discover.status; \
    else \
        cat build-report/package-discover.txt; exit 1; \
    fi
RUN rm -rf apps/${SERVICE}/tests apps/${SERVICE}/phpunit.xml \
           apps/${SERVICE}/.env apps/${SERVICE}/.env.*

FROM ${BASE_IMAGE} AS runtime
ARG SERVICE
COPY --from=build --chown=www-data:www-data /repo/apps/${SERVICE}/ /var/www/html/
COPY --from=build --chown=www-data:www-data /repo/contracts/ /var/www/html/contracts/
COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/storage/edufy-build/
LABEL net.edufy.service="${SERVICE}"
USER www-data
```

- Чужие модули не копируются в build stage, поэтому их физически нет и в финальном runtime-слое (в `docker/app.Dockerfile:L24-L40` после `composer install` и `artisan package:discover` с записью отчёта в `/repo/build-report/` подготовленное дерево `/repo/apps/${SERVICE}/` очищается от `tests`, `phpunit.xml`, `.env`, `.env.*` на `L32`, а на этапе `FROM ${BASE_IMAGE} AS runtime` копируется напрямую из `/repo/apps/${SERVICE}/` в `/var/www/html/` вместе с `/repo/contracts/` → `/var/www/html/contracts/` и `/repo/build-report/` → `/var/www/html/storage/edufy-build/`).
- `--classmap-authoritative` запрещает загрузку классов вне сгенерированного classmap; `tools/bin/image inventory <service>` (`tools/bin/image:L179-L266`) проверяет 4 инварианта образа (`I1`–`I4`): состав пакетов `edufy/*` в `/var/www/html/vendor/composer/installed.json`, физическую изоляцию классов в `/var/www/html/vendor/composer/autoload_classmap.php`, активность `setClassMapAuthoritative(true)` в `autoload_real.php` и отсутствие запрещённых путей (`/var/www/html/{.env,.private,tests,phpunit.xml}` и `/repo`). На релизной границе `tools/bin/release-admit` проверяет допуск всех 14 сервисных образов (неизменяемый `@sha256` digest, лейблы `net.edufy.service`, `org.opencontainers.image.revision`, `net.edufy.base-digest`, `net.edufy.composer-lock-hash`, побайтовый SHA-256 файла `/var/www/html/composer.lock` внутри контейнера, прохождение `tools/bin/image inventory` и `package_discover === 'ok'`), а режим `--verify-compose` сверяет привязки образов всех ролей в [`compose.prod.yaml`](../../compose.prod.yaml) с квитанцией допуска.
- В текущем [`docker/app.Dockerfile`](../../docker/app.Dockerfile) `composer install` выполняется после копирования исходников и всегда зеркалирует актуальное дерево (но пересобирает слой зависимостей при правке кода — `AUD-005`, статус `Deferred-Proposed` до снятия базовой метрики времени сборки). При будущем рефакторинге `docker/app.Dockerfile` на двухфазное кэширование слоя `deps` (`Deferred by Design` / `Deferred-Proposed`: обоснование — текущая сборка в `docker/app.Dockerfile` выполняется после полного копирования исходников и гарантирует 100% свежесть `vendor/edufy/*`; обязательный триггер возврата — подтверждённый baseline времени сборки либо перевод `docker/app.Dockerfile` на раздельный кэшируемый слой `deps`, при включении обязательной warm-сборки всех 14 образов на каждый PR в CI или при превышении медианного времени сборки образа одного сервиса в CI порога 180 секунд) после копирования исходников обязательна полная синхронизация зеркал локальных пакетов по алгоритму [`tools/bin/lib/vendor-sync.php`](../../tools/bin/lib/vendor-sync.php) (`L17-L124`: функции `vendorSync`, `vendorMirrorExcludes`, `vendorMarkInstalled`, `vendorCheck` — проверка `.edufy-lock.sha256` и сухой прогон `rsync -anc --delete -i` по всем локальным `path`-репозиториям из `apps/<s>/composer.json`, полная синхронизация `rsync -a --delete` и `composer dump-autoload --classmap-authoritative`; расширение `tools/bin/image inventory` на побайтовую сверку SHA256 файлов внутри образа также отложено до включения 2-фазного кэширования `deps`).

## 8. Данные, транзакционная дисциплина и локальность чтения

- Один физический кластер PostgreSQL 16 допустим (модель schema-per-service).
  Изоляцию в БД обеспечивают роли (`<schema>_owner`, `<schema>_migrator`,
  `<schema>_maintenance`, `<schema>_runtime`): runtime-роль сервиса не владеет
  таблицами, не имеет DDL-прав, доступа к чужим схемам и членства в чужих ролях;
  проверяется гейтами `php tools/bin/db verify` (`V1`–`V6`), `php tools/bin/db matrix` и `bash tools/tests/db-clean-install.sh` (`C1`–`C10`), тогда как пакетная и статическая изоляция кода сервиса проверяется через `tools/bin/isolation <service>` (`tools/tests/isolation-gate.php`: per-service PHPStan + `composer-dependency-analyser`).
- Межсервисные FK, view и JOIN запрещены (`W9`, `db verify`/`db matrix`). Ссылка на чужой
  объект хранится как UUID и проверяется через контракт владельца. Узкие
  SQL-исключения (`K1`: `identity.assert_canonical_reference_v1`, `K2`:
  `files.commit_binding_v1`) — именованные `SECURITY DEFINER` функции владельца с `lock_timeout = '1000ms'`,
  покрытые тестами `tools/tests/k1-canonical-reference.php` и `tools/tests/k2-binding.php` (политика зафиксирована в `tools/bin/lib/sql-capabilities.php`, применяется в `tools/bin/db` и проверяется гейтом `W11` в `tools/bin/workspace`: `db.sql_capabilities` декларирует владение `["K1"]` у `identity` и `["K2"]` у `files`, а `db.sql_capability_consumes` задаёт авторизованных runtime `LOGIN`-потребителей — `K1` для всех 12 owner-ячеек, `K2` только для `school` и `government`, никогда `files_runtime`; на уровне БД вызов `K1` также разрешён `NOLOGIN`-владельцу `files_k2` для внутренней проверки в `files.commit_binding_v1`).
- Таблицы `carrier_outbox`, `carrier_inbox`, таблицы идемпотентности команд `<prefix>_wire_commands` (`PostgresIdempotencyRegistry`),
  `carrier_intents`, `carrier_policy_snapshot` и `carrier_audit` пишутся в схему
  владельца в одной локальной транзакции с бизнес-изменением.

### 8.1. Трёхфазная транзакционная дисциплина (`Zero Network Under Lock`)

Все мутирующие сценарии и фоновые задачи обязаны выполняться по 3-фазному шаблону (рантайм-предохранители `WireClient::refuseInsideTransaction`, `ReadsPolicySnapshot` при `DB::transactionLevel() > 0` и `OutboxWriter::append` — `Implemented & Gate-Verified`; рефакторинг локальных вызовов портов в `ConfirmAiCheck` и `MaterializeClubSessionsJob` и общерепозиторный статический гейт на вызовы `Local*` внутри `DB::transaction()` — `Doc / Config Drift` / `Deferred by Design`):
1. **Фаза 1 — Внешние чтения и подготовка вне транзакции (`DB::transactionLevel() === 0`):** выполняются все синхронные межъячеечные вызовы `WireClient`, ленивая подкачка `ReadsPolicySnapshot` и хук `HandlerRegistry::prepareCommand()` (`packages/wire/src/Server/HandlerRegistry.php:L70-L76`, вызываемый из `WireKernel::handle()` на `packages/wire/src/Server/WireKernel.php:L84`).
2. **Фаза 2 — Короткая локальная SQL-транзакция владельца (`DB::transactionLevel() >= 1`):**
   - любой вызов `WireClient::call()` внутри открытой транзакции немедленно блокируется предохранителем `WireClient::refuseInsideTransaction` (`Outcome::NotApplied`, `reason: 'wire.in_transaction'`, проверяется `packages/wire/tests/TransactionGuardTest.php`);
   - внутри транзакции выполняются только локальные запросы и блокировки (`SELECT ... FOR UPDATE` / `pg_advisory_xact_lock`), хук `HandlerRegistry::revalidateCommand()` (`HandlerRegistry.php:L78-L83`, вызываемый из `WireKernel::dispatch()` на `WireKernel.php:L109-L111`), вызовы `K1`/`K2` (с `lock_timeout = 1000ms`), запись в `OutboxWriter::append()` (требующий `transactionLevel() >= 1`), `StoredOutcome` и `DeferredIntent`.
3. **Фаза 3 — Пост-коммит доставка и внешние эффекты:** публикация событий через `Relay` и исполнение `DeferredIntent` через `IntentWorker` происходят после `COMMIT` Фазы 2 без удержания блокировок доменных таблиц.

### 8.2. Матрица 3 паттернов локального чтения

Для предотвращения межсервисного N+1 и сетевых задержек на чтении применяются три паттерна (Паттерны A и B — `Implemented & Gate-Verified`; отдельный статический AST-гейт для Паттерна C — `Deferred by Design`: обоснование — пакетные сигнатуры портов проверяются на код-ревью и контрактным гейтом `C3`; единый обязательный триггер возврата — перед первым включением `scoped`-мемоизации в адаптерах чтения `Local*`/`Http*`, при первом зафиксированном N+1 регрессе вызовов портов в цикле либо при росте общего числа `consumer_ports` свыше 250):
1. **Паттерн A — Versioned Cache-Aside Snapshot (`PolicySnapshot` + `ReadsPolicySnapshot` + `PolicySnapshotInvalidator` в `packages/outbox/src/{PolicySnapshot.php,ReadsPolicySnapshot.php,PolicySnapshotInvalidator.php}`):**
   - настройки `platform` кэшируются в локальной таблице `carrier_policy_snapshot` (`keys`, `strict_keys`, `values`, `floors`, `version`, `fresh_until`, `stale_revision`) со сроком свежести `FRESH_SECONDS = 300` в разрезе 6 контуров (`'user'`, `'person'`, `'school'`, `'ministry'`, `'club'`, `'platform'`) и помечаются устаревшими через `PolicySnapshot::markStale()` по событию `platform.settings.snapshot_changed` (`PolicySnapshotInvalidator::EVENT_NAME`);
   - метод `ReadsPolicySnapshot::snapshotValues(string $type, ?string $id, array $keys)` определяет подмножество строгих ключей по сохранённой колонке `strict_keys` (`$strict = $row !== null ? array_intersect($keys, $store->strictKeys($row)) : []`, `ReadsPolicySnapshot.php:L77`): при `fresh` и полном покрытии запрошенных ключей (`$uncovered === []`) чтение выполняется на 100% локально (0 сетевых вызовов);
   - при устаревшем (`stale`), неполном (`$uncovered !== []`) или отсутствующем снапшоте ленивый сетевой pull `platform.settings.snapshot_v2` разрешён **только вне транзакции (`DB::transactionLevel() === 0`)**:
     - внутри открытой транзакции (`DB::transactionLevel() > 0`, `ReadsPolicySnapshot.php:L78-L84`) сетевой `pull()` никогда не вызывается: при отсутствии полного локального покрытия (`$row === null || $uncovered !== []`) или при наличии любого `strict`-ключа в `$strict` немедленно выбрасывается `Fail-Closed` (`CapabilityUnavailable`: `snapshot_stale_in_transaction`), а если все запрошенные ключи покрыты локальной строкой и среди них нет `strict`, возвращается локальный `stale`-снапшот **независимо от того, сколько времени прошло после истечения `fresh_until` (`FRESH_SECONDS = 300`)**;
     - вне транзакции (`DB::transactionLevel() === 0`, `ReadsPolicySnapshot.php:L86-L94`) при истечении `fresh_until` или промахе вызывается `pull()`, а при сетевом отказе `pull()`: если строка отсутствует, не покрывает все запрошенные ключи (`$uncovered !== []`) или содержит хотя бы один `strict`-ключ (`$strict !== []`), выбрасывается `CapabilityUnavailable` (`snapshot_unavailable`); если же все ключи покрыты локальной строкой и являются `non-strict`, возвращается последнее сохранённое значение (`Snapshot Fallback`, без жёсткого верхнего предела возраста в коде) с записью предупреждения `Log::warning('settings_snapshot_stale_served', ...)` (`ReadsPolicySnapshot.php:L90-L93`).
2. **Паттерн B — Push Event Projections (на примере `analytics.school_facts.published` → `Government`):**
   - пользовательские запросы отчётности читают 100% локальную проекцию в схеме потребителя, содержащую обязательные метаданные `freshness`, `period` и `provenance`;
   - синхронный pull `school.facts.read` разрешён исключительно для фоновых задач пересборки (`rebuild` / `backfill`).
3. **Паттерн C — Batch-First Ports & Scoped Memoization (архитектурная норма стандарта, проверяется модульными тестами):**
   - сигнатуры портов проектируются пакетными (`resolveMany`, `overlaps` по массиву дат/ID; одиночные вызовы портов в циклах `foreach` запрещены);
   - списочные операции используют курсорную пагинацию `after_id + limit` с выборкой `limit + 1` строки без `OFFSET`;
   - мемоизация ответов в `scoped`-контейнере на время запроса должна включать в ключ параметры тенанта/актора/входа и сбрасываться при локальной мутации.

### 8.3. Граница общей БД и протокол отвязки (`Database & Broker Decoupling` — `Deferred by Design`)

В текущей топологии сервисы связываются с общим кластером PostgreSQL ровно в двух точках:
1. Узкие SQL-capabilities `K1` (развёрнут в БД по `tools/bin/lib/sql-capabilities.php` для всех 12 owner-ячеек, а также `files_k2` внутри `files.commit_binding_v1`) и `K2` (`files` → `school`, `government`);
2. Общая транспортная схема `integration`, где `FencedConsumer::apply()` выполняет `integration.lockdelivery`, вызов бизнес-хендлера, запись в локальный `<schema>.carrier_inbox` и `integration.ackdelivery` (с обновлением курсора ревизий) в одной SQL-транзакции.

Физический разнос сервисов по разным кластерам PostgreSQL или переход на внешний брокер (`Kafka` / `NATS` / `RabbitMQ`) имеет статус **`Deferred by Design`** (обоснование: все 12 owner-схем работают в одном кластере PostgreSQL 16 с нулевым сетевым оверхедом на `K1`/`K2`/`integration`; обязательный триггер возврата: вынос БД любой из 12 owner-ячеек на отдельный инстанс PostgreSQL или замена схемы `integration` на внешний брокер по §14) и выполняется по 4-шаговому протоколу:
1. Перенос таблицы курсоров ревизий `(consumer_key, aggregate_id, cursor_revision)` из `integration` в локальную схему сервиса (`<schema>.carrier_revision_cursors`);
2. Переход `FencedConsumer` на двухшаговый коммит: **Шаг 1** — единая локальная транзакция в БД сервиса (доменные таблицы + `<schema>.carrier_inbox` + `<schema>.carrier_revision_cursors` + `<schema>.carrier_intents`); **Шаг 2** — пост-коммит `ACK` в брокер (при падении между шагами повторная доставка брокером идемпотентно поглощается через `carrier_inbox` без повторного вызова хендлера);
3. Замена `K1` (во всех выносимых потребителях из списка `K1` в `tools/bin/lib/sql-capabilities.php`, включая `files` перед отвязкой `K2`) на локальную событийно-синхронизируемую проекцию активных `person_id` с проверкой в Фазе 1;
4. Замена `K2` на двухфазное резервирование файла (`prepare` в Фазе 1 вне транзакции + подтверждение через `DeferredIntent` в Фазе 3).

## 9. Взаимодействие, идемпотентность и деградация

| Случай | Канонический механизм |
|---|---|
| Неразрывное ядро внутри одной ячейки | Прямой PHP-вызов через `<Neighbor>\Contracts\*` (§3.2) |
| Мобильный модуль внутри одной ячейки | Порт `<Module>\Application\Ports\<Owner>\<Port>` + локальный адаптер `Local<Port>` (§3.2) |
| Полиморфное расширение внутри ячейки | Регистрация в `VisibilityDispatcher` / `AudienceContributions` / `WIRE_HANDLERS` по 4 инвариантам (§3.2) |
| Межсервисный синхронный запрос / команда | Порт `Application\Ports\*` + `Http<Port>` (`Infrastructure/Clients/<Owner>/`) → `WireClient` → `WireKernel` (`Presentation/Internal/`) |
| Свершившийся доменный факт | Публикация `OutboxWriter::append` → `Relay` → `FencedConsumer` по схеме `contracts/<owner>/events` |
| Строгий инвариант в одной SQL-транзакции | Только задокументированная SQL-capability владельца (`K1`, `K2` в `service.json`) |

Спецификация протокола и схем — [contracts/README.md](../../contracts/README.md).
В каждом `service.json` список `provides` задаёт операции и события владельца, а
`consumes` является подмножеством `provides` соответствующих владельцев. Все
межсервисные связи, порты потребителей (`ports` в `operations.json`) и контрактные дубли принудительно
верифицируются гейтами `php tools/bin/workspace check`,
`php tools/bin/contracts check` (`php tools/bin/contracts doubles`,
`php tools/bin/contracts export --check`) и
`php tools/tests/target-architecture.php`, а права вызывающего сервиса на операцию в рантайме — через `CredentialStore` (`config('<owner>.wire.credentials')`).

### 9.1. Распределение ответственности идемпотентности и асинхронной доставки

1. **Транспортное ядро `WireKernel` + `PostgresIdempotencyRegistry` (`Implemented & Gate-Verified`):**
   - проверяет аутентификацию сервиса (`401`), список разрешённых операций вызывающего сервиса в `CredentialStore` (`403`), валидность JSON Schema запроса/ответа (`422`), вычисляет канонический `inputHash = sha256(op + scope + payload + expected_revision)` и требует непустой `authorizationBinding` (`501`);
   - для команд вызывает **`$this->handlers->prepareCommand($request, $hash, $binding)`** (`HandlerRegistry::prepareCommand(OperationRequest $request, string $hash, string $binding): void`, `packages/wire/src/Server/HandlerRegistry.php:L70-L76`) **вне транзакции** (`packages/wire/src/Server/WireKernel.php:L84`), а затем при `$op->isCommand() && $this->registry instanceof AtomicIdempotencyRegistry` (`L88-L90`) вызывает `PostgresIdempotencyRegistry::runCommand()` (`packages/wire/src/Server/PostgresIdempotencyRegistry.php:L34-L63`), который запрещает вложенные команды (`if ($this->activeKey !== null)` на `L36-L38`), выставляет `$this->activeKey = $caller."\0".$operationId`, открывает транзакцию `($this->transaction)(...)` (`L41`), удостоверяется внутри колбэка, что транзакция активна (`if (! ($this->inTransaction)())` на `L43-L45`), и захватывает `pg_advisory_xact_lock(hashtextextended(?, 6051))` от ключа `hash('sha256', $this->owner."\0".$this->activeKey)` (`L46`); внутри **`WireKernel::dispatch()`** (`WireKernel.php:L101-L152`) под локом **сначала** вызывает **`$this->handlers->revalidateCommand($request, $binding)`** (`WireKernel.php:L109-L111`, `HandlerRegistry::revalidateCommand(OperationRequest $request, string $binding): bool` в `HandlerRegistry.php:L78-L83` — в том числе при идемпотентном повторе), затем проверяет существующая запись через **`$this->registry->find($caller->service, $operationId)`** (`WireKernel.php:L112`, `PostgresIdempotencyRegistry::find()` в `PostgresIdempotencyRegistry.php:L65-L79`), сверяет `authorizationBinding` (`403`) и `inputHash` (`409 IdempotencyConflict`) с локальной таблицей идемпотентности владельца (`<prefix>_wire_commands`), при повторе возвращает `StoredOutcome` с заголовком `Edufy-Idempotent-Replay: true` (`L121`), а при первом исполнении вызывает разрешённое замыкание бизнес-обработчика **`$result = $handler($request)`** (`WireKernel.php:L125`, полученное через `$handler = $this->handlers->handler($op->id)` на `WireKernel.php:L68`) под локом, сохраняет результат через `remember(..., $op->retentionDays)` (`statement_timestamp() + CAST(? AS integer) * interval '1 day'`, `packages/wire/src/Server/PostgresIdempotencyRegistry.php:L81-L93`, кроме статусов `>= 500` или `outcome === 'unknown'`, вызывающих `ROLLBACK`) и коммитит транзакцию.
2. **Обязанности `Owner-Handler` (`Implemented, Operational Proof Pending` для двухфазных операций):**
   - фиксировать durable admission в БД до любого внешнего эффекта в `prepareCommand`;
   - обязательно реализовывать непустой колбэк `revalidate` для двухфазных и чувствительных команд (повторная проверка ревизии агрегата и прав под `pg_advisory_xact_lock` для исключения TOCTOU);
   - не оставлять частичных сайд-эффектов при детерминированном бизнес-отказе (`403/404/409/422`);
   - **разрешение `Outcome::Unknown`:** при таймауте чтения или обрыве соединения после отправки (`Outcome::Unknown`) клиенту запрещено повторять команду с новым `operation_id` или автоматически освобождать резерв; разрешены только повтор с **тем же самым `operation_id`** (*Safe Same-Key Replay*) либо вызов операции сверки статуса (*Status / Reconcile Query*);
   - **запрет TTL-удаления незавершённых обязательств:** очистка по `retain_until` разрешена только для терминальных записей (`confirmed`, `committed`, `cancelled`, `StoredOutcome`) и запрещена для статусов `pending`, `submitting`, `uncertain`, `unknown`.
3. **Внутриячеечный путь (`Intra-Cell`):** вызовы через `<Neighbor>\Contracts\*` и `Local<Port>` выполняются в памяти без `WireKernel`; проверку прав актора, `TenantContext` и идемпотентный ключ обеспечивает входной граничный обработчик ячейки.
4. **Асинхронная доставка (`OutboxWriter`, `FencedConsumer`, `DeferredIntent`):**
   - `FencedConsumer::consume()` / `apply()` (`packages/outbox/src/FencedConsumer.php:L42-L141`, константа окна покрытия реплеев `RETENTION_SECONDS = 14 * 24 * 3600` на `L25` и статический метод без аргументов `FencedConsumer::retentionCoversReplay(): bool` на `L33-L36`, проверяющий `MAX_ATTEMPTS * BACKOFF_CAP_SECONDS <= RETENTION_SECONDS`) захватывает доставку через `integration.claimdelivery(?)` (`tools/bin/db:L442-L481`, которая инкрементирует `attempts = attempts + 1`, а при `v_attempts >= 8` переводит доставку в `state = 'dead', disposition = 'exhausted'`) и внутри транзакции `apply()` гарантирует монотонный порядок `aggregate_revision` для `RevisionedEvent` в разрезе `(consumer_key, aggregate_id)`: при `revision > cursor + 1` возвращает доставку в очередь через `integration.releasedelivery(?::uuid, ?, ?::uuid)` (которая в `tools/bin/db:L590-L610` выставляет `available_at = clock_timestamp() + interval '1 second'` и `disposition = 'out_of_order'`, а `apply()` возвращает статус `'gap'`), при `revision <= cursor` подтверждает через `integration.ackdelivery(?::uuid, ?, ?::uuid, 'stale')`, дубликаты в `<schema>.carrier_inbox` (проверяемые прямым SQL `SELECT ... FROM carrier_inbox` и `INSERT INTO carrier_inbox ... ON CONFLICT DO NOTHING` на `L94-L97, L105-L108`) подтверждает через `integration.ackdelivery(?::uuid, ?, ?::uuid, 'applied')` без повторного вызова хендлера, а при исключениях хендлера вызывает `integration.retrydelivery(?::uuid, ?, ?::uuid)` (`tools/bin/db:L619-L645`), которая читает уже инкрементированный при `claimdelivery` счётчик `v_attempts`, при `v_attempts < 8` экспоненциально откладывает доставку, а при `v_attempts >= 8` (`MAX_ATTEMPTS = 8`) переводит строку в `integration.deliveries` в терминальное состояние `state = 'dead', disposition = 'exhausted'` (отдельной таблицы dead-letter консьюмеров в БД нет; класс `Edufy\Outbox\DeadLetter` в `packages/outbox/src/DeadLetter.php:L12-L52` предоставляет методы `replay(string $eventId)` (`L16-L24`), `acknowledge(string $eventId)` (`L26-L32`), `alertOverdue(int $minutes)` (`L34-L44`, с обязательным параметром `$minutes`) и управляет строками со `status = 'dead'` в `<schema>.carrier_outbox` продюсера);
   - внешние сетевые эффекты из консьюмера оформляются через возврат `new DeferredIntent(string $kind, string $idempotencyKey)` (таблица `<schema>.carrier_intents` с колонками `id, event_id, consumer_key, kind, state, idempotency_key, created_at`: `pending → submitting → confirmed | uncertain`), выбираемый пачками до 20 записей методом `IntentWorker::run(callable $external): int` (`FOR UPDATE SKIP LOCKED LIMIT 20`, `packages/outbox/src/IntentWorker.php:L25-L50`, проверяется в `tools/tests/delivery-fence.php`) и исполняемый вне транзакции (колбэк `$external($row)` имеет сигнатуру `callable(object): void` и обязан выбрасывать `\Throwable` при любом неподтверждённом внешнем ответе, чтобы строка перешла в `'uncertain'`, а не в `'confirmed'`); общий фоновый цикл `IntentReconciler` с lease-таймштампом для автоматического восстановления произвольных `DeferredIntent` сохраняет статус `Deferred by Design`, а для действующих путей (`Notifications` и `AiCore`) реализованы и документированы в [Recovery_Runbook.md](Recovery_Runbook.md) специализированные механизмы восстановления:
     - для `ai.biometric_consent` в `AiCore` (`ai:consents:apply`) реализована fenced операторская сверка `ai:consents:reconcile` (`modules/ai/AiCore/src/Presentation/Console/ReconcileConsentRevocationsCommand.php`, `ApplyBiometricConsentRevocations::reconcile()`) с общей сессионной advisory-блокировкой PostgreSQL (`pg_try_advisory_lock(LOCK_CLASS_ID, LOCK_OBJ_ID)` в `ApplyBiometricConsentRevocations`, проверкой `pg_backend_pid()` и `pg_locks`), вызовом `InteractiveConsentGate::enforceActive()` строго вне SQL-транзакций и атомарной фиксацией `carrier_intents.state = 'confirmed'` вместе с записью в `carrier_audit` (`action = 'ai.biometric_consent.reconciled'`);
     - для `Notifications` — авто-ретрай кризисных инбоксов (`notifications:deliver-crisis-inbox`, `notifications:deliver-manual-crisis-inbox`) и fenced-доставка `ExternalIntentMachine` (`notifications:relay-external-intents`, per-intent `pg_try_advisory_lock` + `reconcile()` для `submitting`, остановка на `uncertain`/`operator_needed` для операторской сверки).
     Масштабирование worker, unattended recovery и физическое разделение БД (§8.3) требуют отдельной квалификации по [Recovery_Runbook.md](Recovery_Runbook.md).

### 9.2. Классификация режимов деградации и граница `AI Proposal vs Domain Fact`

Каждая межсервисная зависимость обязана реализовывать ровно один из 4 режимов деградации (`Implemented & Gate-Verified`):
1. **`Fail-Closed` (Жёсткий отказ `503`/`403`):** отказ владельца немедленно блокирует операцию, так как продолжение нарушило бы безопасность или комплаенс (проверка полномочий, санкций и согласий в `identity`, `strict`-ключи в `ReadsPolicySnapshot`).
2. **`Snapshot Fallback` (Работа по локальному снапшоту):** обслуживание по последнему локальному снапшоту или проекции с логированием `settings_snapshot_stale_served` и атрибутом `freshness` (`non-strict` настройки из `platform`, витрины отчётности `government`).
3. **`Safe Hold` (Безопасное удержание до вердикта):** приём пользовательского действия в карантинный статус без публикации для аудитории до восстановления владельца (контент в `community` при недоступности синхронного прескрининга `moderation`, отложенные намерения `DeferredIntent`).
4. **`Human Short-Circuit` (Продолжение работы без AI):** отказ сервиса `ai` (`AiCore`) никогда не блокирует учебный или операционный процесс — пользователь продолжает сценарий в ручном режиме (`Tutoring`, `ContentStudio`, `Journal`).

**Граница `AI Proposal vs Domain Fact` (двухшаговый контур `RequestAiCheck`/`ConfirmAiCheck` и тест `AiAssessmentConfirmContourTest` — `Implemented & Gate-Verified`; `ConfirmAiCheck::confirm()` — `AUD-010`, заблокировано до реализации request-bound делегирования AI-учётных данных; live `CredentialStore` в prod — `Operational Proof Pending`):** сервис `ai` (`AiCore`) генерирует только предложения, подсказки и черновики (`AI Proposal`, операции `ai.runs.request`, `ai.runs.read`, `ai.runs.decide`; при этом для платных прогонов `AiCore` работает с квотой через 4 операции `commerce.reservations.{reserve,capture,release,renew}` в `modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpCommerceReservations.php:L22-L87`), но не имеет прав прямой мутации доменных реестров образования, идентификации, модерации или госпортала (`school`, `identity`, `moderation`, `government`). Превращение предложения AI в доменный факт (например, `CONTOUR-04`: `RequestAiCheck` → `ConfirmAiCheck` в `modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php:L22-L67`, верифицируется `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php:L35-L57`) возможно только через команду владельца после подтверждения человеком-актором (`Human-in-the-Loop`) с сохранением `ai_run_id`, `original_ai_score`, `final_teacher_score` и `teacher_modified` (в текущей реализации `ConfirmAiCheck.php:L33-L49` вызывает порты `AgentTaskReader` (`Journal\Application\Ports\Ai\AgentTaskReader`) и `TaskConfirmation` (`Journal\Application\Ports\Ai\TaskConfirmation`) внутри `DB::transaction()`, что работает со стаб-адаптерами, но при переключении `AgentTaskReader`/`TaskConfirmation` на реальный `Http*` поверх `WireClient` потребует перепроектирования за пределами `DB::transaction()` по §8.1).

Уточнение (`AUD-010`, статус **gated**): простой перенос AI-вызовов перед `DB::transaction()` не решает случай удалённого успеха с последующим отказом локального коммита. Подключение `ConfirmAiCheck::confirm()` к живому AI-контуру остаётся заблокированным до реализации request-bound делегирования AI-учётных данных (actor/credential delegation context), durable replay, повторной авторизации и позитивной бизнес-приёмки.

## 10. Проверки (обязательны в CI, без `continue-on-error`)

В CI (`.github/workflows/tests.yml` и `.github/workflows/docs.yml`) используется PHP 8.5 (`shivammathur/setup-php` с `php-version: '8.5'`).

| Проверка | Что ловит |
|---|---|
| `php tools/bin/workspace check` | нарушения §3 (`W1`–`W11`, включая `db.sql_capabilities` и `db.sql_capability_consumes` по `tools/bin/lib/sql-capabilities.php`), циклы в `extra.edufy.depends_on` (`orderModules` в `tools/bin/lib/workspace.php:L798-L825`), модуль у двух сервисов (`W5`), межсервисные и необъявленные межмодульные FK (`W9`), устаревший lock, расхождение манифестов |
| `php tools/bin/contracts check` / `doubles` / `export --check` / `compat --base-dir=<base-contracts-dir>` | нарушение JSON Schema, маппинга 202 объявленных записей `ports` (`C3`), рассинхрон `service.json` (`provides`/`consumes`), OpenAPI/AsyncAPI экспорта, тестовых стабов и обратной совместимости `vN`/`vN-1` относительно распакованного базового каталога `contracts/` (`tools/bin/contracts:L353-L360`) |
| `php tools/tests/static-arch/run.php`, Deptrac (`tools/bin/gate:L264`, `tools/deptrac/layers.yaml:L8-L26`) и `php tools/tests/target-architecture.php` | нарушение правил статической архитектуры, появление новых пар межслойных нарушений сверх храповика `tools/deptrac/baseline.yaml:L1-L757` (содержащего 434 унаследованные пары по 321 классу) и инвариантов целевой архитектуры 14 ячеек / 21 модуля |
| `tools/bin/isolation [<service>]` (`tools/tests/isolation-gate.php`) | ссылку на класс чужого сервиса (per-service PHPStan в контексте `apps/<s>`) и использование необъявленного пакета (`composer-dependency-analyser`) |
| `php tools/bin/db verify` / `matrix` и `bash tools/tests/db-clean-install.sh` | нарушение ролевой изоляции схем PostgreSQL (`_runtime`, `_migrator`, `V1`–`V6`, `C1`–`C10`), прав на `K1`/`K2` и `integration` |
| `tools/bin/compose-prod --check` | расхождение корневого `compose.prod.yaml` с `apps/*/service.json` (14 `http`, 12 `worker`, 11 `scheduler`, блокировка `community-realtime`, per-cell env и `runtime:progress-check`) |
| `tools/bin/image` (`build`, `inventory`), `tools/bin/release-admit` и `tools/bin/release-catalogs` | нарушение инвариантов образа `I1`–`I4` (`installed.json`, `autoload_classmap.php`, `setClassMapAuthoritative(true)`, запрещённые пути `/var/www/html/{.env,.private,tests,phpunit.xml}` и `/repo`), допуск всех 14 сервисов по неизменяемому `@sha256` digest, лейблам, SHA-256 `/var/www/html/composer.lock`, `inventory` + `package:discover`, привязки образов в `compose.prod.yaml` (`--verify-compose`) и digest/label в `release-catalogs` |
| `php tools/bin/docs-check` и `bash tools/tests/docs-check.sh` (`.github/workflows/docs.yml`) | устаревшие сгенерированные `AGENTS.md`/`CLAUDE.md`, отсутствие паспортов модулей, расхождение примера `apps/government/service.json` в §5 со схемой/манифестом и битые локальные Markdown-ссылки |
| Ресурсный guard тестов (`TestResourceGuard`) и `emptyDiscovery()` в `tools/bin/test` | запуск на dev DSN, пересечение с чужим `TEST_RUN_ID` (`TestResourceGuard`), пустой discovery тестов как «зелёный» (`tools/bin/test:L670-L695`) |

Impact-выбор по путям (`php tools/bin/impact <base> [<head>]`): изменение
`modules/<s>/**` или `apps/<s>/**` → сервис `s`; `contracts/<o>/**` → владелец
`o` и все потребители из `service.json`; `packages/**` → все 14 сервисов;
неизвестный путь → полный квалификационный набор (`bash tools/bin/gate --full`).

## 11. Тесты

| Уровень | Где | Состав | Доказывает |
|---|---|---|---|
| unit | `modules/<s>/<M>/tests/Unit` | без framework boot | чистые доменные правила |
| application | `.../tests/Application` | Testbench: provider модуля + объявленные модули сервиса, PostgreSQL | use case модуля и локальные порты |
| integration | `.../tests/Integration` | все миграции сервиса, FK включены | инварианты между модулями внутри ячейки |
| component | `apps/<s>/tests/Component` | целый сервис, роли БД, контрактные doubles других сервисов | поведение сервисной ячейки |
| boot | `apps/<s>/tests/Boot`, образ | каждая роль из `service.json.processes` | состав провайдеров, маршрутов и запуск |
| contract | producer + adapter consumer | схемы `vN`/`vN−1`, `tools/bin/contracts` | межсервисная совместимость |
| system | `tests/System` | реальные сервисы в compose | сквозные цепочки, отказы, нагрузка |

Doubles проверяются против JSON Schema владельца (`php tools/bin/contracts doubles`).
Skip или пустой набор — отдельный статус ошибки, а не `PASS`. Тестовые ресурсы
изолированы по `TEST_RUN_ID`.

## 12. Задание агенту

```yaml
task:
  service: school
  module: Journal
  allowed_paths: [modules/school/Journal/**]
  may_touch_if_required: [contracts/school/**, apps/school/service.json]
  db_objects: [school.jrn_*]
  contracts_preserved: [school/http/v1, journal.mark.published@1]
  checks: [tools/bin/suite school Journal application, tools/bin/isolation school]
  adr_required_if: [new cross-service call, new SQL capability, module move, chassis change]
```

Отчёт агента фиксирует: изменённые границы/контракты/объекты БД/регистрации,
совместимость миграций, идемпотентность, влияние на tenant/security, реально
выполненные и невыполненные проверки, план отката.

Полный шаблон с командами проверки и отката —
[Agent_Task_Envelope.md](Agent_Task_Envelope.md). Быстрая сборка контекста модуля —
`php tools/bin/context-pack <Module>`, impact-выбор —
`php tools/bin/impact <base> [<head>]`, совместимость схем с распакованным базовым каталогом `contracts/` (содержащим `_shared/`, например через `git archive <base-ref> contracts | tar -x -C <tmp>`) —
`php tools/bin/contracts compat --base-dir=<tmp>/contracts` (`tools/bin/contracts:L353-L360`).

## 13. Новый сервис или модуль

1. `tools/bin/new-service <id>` создаёт `apps/<id>` из шаблона, валидный
   `service.json`, compose-профиль и схему/роли в provisioning;
   `tools/bin/new-module <service> <Name>` создаёт пакет модуля с
   `composer.json` (`extra.edufy`), `ServiceProvider`, тестами и `CONTEXT.md`,
   после чего обновляются `architecture/manifests/{modules,data-ownership}.json`
   и выполняется `php tools/bin/workspace manifest --write`.
2. Сервис без модулей (например, BFF) запускается и проходит boot-тесты
   (`/up`, `/ready`, явные регистрации).
3. Любая межсервисная потребность сначала оформляется JSON Schema в
   `contracts/<owner>/` и проверяется `php tools/bin/contracts check`.

## 14. Когда развивать дальше и как переносить стандарт в другие проекты

- **Выделение модуля в отдельную сервисную ячейку (`apps/<new>`)** — только при
  одновременном срабатывании **$\ge 3$ из 10 измеримых триггеров** (`ADR-005`,
  `20_TARGET_ARCHITECTURE.md`: особый класс данных/blast radius, асимметричный
  профиль CPU/RAM/GPU, изоляция штормов очередей и внешних шлюзов, stateful
  realtime-протокол, независимая частота релизов, граница владения команды,
  чистое владение таблицами без распределённых транзакций, крупнозернистый
  низкочастотный контракт, собственный tier доступности, отсутствие синхронных
  циклов) и полном прохождении 6 критериев **Cell Mobility Protocol (§3.3)**.
- **Отдельный кластер БД сервиса или внешний брокер сообщений** (`Deferred by Design`) —
  при измеренном конфликте ресурсов PostgreSQL или требовании физического
  разделения хранения с переходом по протоколу **Database & Broker Decoupling (§8.3)**.
- **Отдельный репозиторий** — когда сервисной ячейкой владеет отдельная команда с
  полностью автономным релизным циклом; пакетная и контрактная граница к этому уже готова.

### 14.1. Трёхслойный профиль переносимости (`3-Layer Cross-Project Blueprint`)

Для повторного использования в других проектах (FinTech, MedTech, E-Commerce, GovTech, B2B SaaS) архитектура разделяется на 3 слоя:

1. **Слой 1 — Инвариантный архитектурный канон (100% переносим в любой язык и стек):**
   - 5 уровней иерархии (§1), 3 раздельных графа зависимостей (§3.1), 6 механизмов взаимодействия и `Cell Mobility Protocol` (§3.2–§3.3), 3-фазная транзакционная модель `Zero Network Under Lock` (§8.1), матрица локального чтения (§8.2), двухфазная идемпотентность и `FencedConsumer` (§9.1), 4 режима деградации и граница `AI Proposal vs Domain Fact` (§9.2), 3-уровневый Health (§6.1).
2. **Слой 2 — Техническое шасси на Laravel 13 + PHP 8.5 + PostgreSQL 16 (`packages/*`, `tools/*`) и 5 тематических групп швов `ProjectProfile` (`Deferred by Design`: обоснование — текущие пакеты обслуживают монорепозиторий Edufy без деградации; обязательный триггер возврата — старт второго продукта на этом шасси или вынос `packages/*` в отдельные библиотечные репозитории):**
   - Пакеты `packages/{kernel,runtime,wire,outbox,testing}` и гейты `tools/bin/*` в текущей кодовой базе содержат ряд проектно-специфичных констант Edufy (рефакторинг их параметризации в `ProjectProfile` имеет статус `Deferred by Design`). При переносе в новый проект параметризуются **5 тематических групп швов (`ProjectProfile Seams`)**:
     1) **Модель тенанта, контекста и путей модулей в `kernel` и `runtime` (`packages/kernel/src/Tenancy/{TenantKey.php,BelongsToTenant.php,TenantQueryBuilder.php}`, `packages/kernel/src/Events/DomainEvent.php`, `packages/kernel/src/Support/ModulePath.php:L17-L37`, `packages/runtime/src/Database/Tenancy/{TenantSqlGuard.php,TenantSchoolColumnMetadataCache.php}`):** список допустимых типов тенантов (`TYPES`), имя основной колонки тенанта (например, `organization_id`, `merchant_id` или `clinic_id` вместо `school_id`), а также вендор-префикс `'edufy/'` (`ModulePath::resolve()`, `L24`) и glob-шаблон `'/modules/*/'.$parts[0]` (`L31`);
     2) **Транспортный ABI скоупа, аудита, релея и политик в `outbox` (`packages/outbox/src/{CarrierScope.php,LocalAuditWriter.php,OutboxWriter.php,FencedConsumer.php,Relay.php,PolicySnapshot.php,ReadsPolicySnapshot.php,PolicySnapshotInvalidator.php}`, `packages/outbox/database/migrations/*.php`):** маппинг тенанта в `CarrierScope::columns(TenantKey $key)` (`L14-L17`: `origin_scope_type`, `origin_scope_id`), `CarrierScope::schoolId(object $row)` (`L19-L31`: требует `$row->origin_scope_type` и `property_exists($row, 'origin_scope_id')` и возвращает `(new TenantKey($row->origin_scope_type, $row->origin_scope_id))->storedId()`, разрешающий только `'school'` и `'platform'`), булев флаг `OutboxWriter::__construct(..., private bool $schoolColumn = false)` (`L23, L60-L64`), контурные ключи `ReadsPolicySnapshot` и канонические имена операции/события снапшота политик (`platform.settings.snapshot_v2`, `platform.settings.snapshot_changed`);
     3) **Базовый URI схем и заголовок идемпотентного повтора Wire (`packages/wire/src/Contracts/SchemaValidator.php:L14`, `packages/wire/src/Client/WireClient.php:L119`, `packages/wire/src/Server/WireKernel.php:L121`):** префикс `https://contracts.<project>.internal/` (`SchemaValidator::BASE`) и заголовок `Edufy-Idempotent-Replay`;
     4) **Изоляция тестовых ресурсов и меток образов (`packages/testing/src/TestResourceGuard.php`, `docker/app.Dockerfile`, `tools/bin/image`):** проектный префикс тестовых БД/кэшей/очередей `<slug>_<TEST_RUN_ID>_test` и лейбл образа `net.<slug>.service`;
     5) **Таксономия манифеста (`architecture/schemas/service.schema.json`):** проектные перечисления `domain`, `data.classifications` и `db.sql_capabilities`.
3. **Слой 3 — Доменный профиль проекта (`Project Overlay`) и Day-1 Playbook:**
   - Новый проект **не должен стартовать в День 1 с 14 контейнеров**: на старте создаются чёткие доменные модули (`modules/<cell>/<Module>`), сгруппированные в **2–4 укрупнённые сервисные ячейки** (`apps/identity`, `apps/core`, `apps/edge`), где внутри `core` модули взаимодействуют в памяти через `<Neighbor>\Contracts\*` и `Application\Ports\*` → `Local<Port>` с соблюдением 3-фазного шаблона транзакций и отсутствия межмодульных FK у мобильных модулей (Критерий 3 `Cell Mobility Protocol`, §3.3; при этом гейт `W9` допускает внутриячеечные FK только для явно объявленных зависимостей `composer.json` `require` неразрывного ядра, а для мобильных модулей отсутствие FK проверяется по `owns_tables` в `architecture/manifests/{modules,data-ownership}.json` и миграциям), а выделение новых ячеек выполняется эволюционно по мере срабатывания $\ge 3$ триггеров.

## 15. Запрещено

- Подключать модуль другого сервиса «временно», включать все providers ради
  boot, использовать общий `vendor/` или общий том кешей для нескольких сервисов.
- Вызывать внешние HTTP Wire-операции или порты мобильных модулей внутри открытой SQL-транзакции (`DB::transactionLevel() > 0`) или под `SELECT ... FOR UPDATE`.
- Повторять мутирующую команду после `Outcome::Unknown` с новым `operation_id` или удалять по TTL незавершённые обязательства (`pending`, `submitting`, `uncertain`, `unknown`).
- Переносить доменную бизнес-логику в `packages/*` или в `platform`, чтобы обойти границу владения.
- Читать/писать чужую schema в обход контрактов, создавать широкие view, межсервисные FK или необъявленные в `composer.json` межмодульные FK (`W9`; а для мобильных модулей-кандидатов на вынос — любые межмодульные FK).
- Опрашивать БД или соседние сервисы в liveness-пробе `/up`, вызывая каскадные рестарты контейнеров.
- Объявлять skip/fake/пустой discovery успешной проверкой или ослаблять CI gate.
- Публиковать общий PHP-пакет бизнес-DTO для нескольких сервисов.
