---
parent: "[[Edufy]]"
type: design
tags: [edufy, architecture, services, cells, target]
created: 2026-10-19
decision: ADR-007
---

# Edufy Target Architecture

Нормативная цель Edufy, принятая в
[ADR-007](../ADR/ADR-007_service_cells_target_architecture.md). Документ сохраняет
верхнеуровневые разделы [audits/arch.md](../../../audits/arch.md), но описывает
решения Edufy, включая явные отклонения и отложенные возможности. Исходный аудит
остаётся входом, а не вторым нормативным источником. Описанная цель не является
утверждением, что переход уже выполнен.

## Краткое решение

21 bounded context реализован 21 модулем и группируется в **12 owner-cells +
два BFF (admin и student) = 14 приложений**. Миграция идёт на месте поверх apps-per-service
из ADR-006. Только Clubs и Tutoring меняют каталог владельца; их namespace
и Composer-имя сохраняются. Модель контекста устойчива, состав cell меняется
только при измеренной эксплуатационной необходимости.

Одна PostgreSQL 16 и schema на owner сохраняют K1/K2. Межсервисные операции
крупные, события передают завершённые факты через outbox/inbox. Машинный каталог
и OpenAPI/AsyncAPI выводятся из действующих источников. Внешние пакеты получают
[требования integrations/](../integrations/README.md), без собственной
конкурирующей реализации в этом переходе.

## Архитектурные уровни

| Понятие | Значение в Edufy | Пример |
|---|---|---|
| Domain | Крупная предметная область | School, Commerce, Community |
| Bounded context | Граница одной модели и терминологии | Academic Journal |
| Module | Кодовая реализация bounded context, Composer-пакет | `modules/school/Journal` |
| Application | Тонкий Laravel composition root | `apps/school` |
| Service cell | Один или несколько модулей, собираемых и развёртываемых вместе; одно `apps/<id>` | `school`, display_name `school-core` |
| Process role | Способ запуска приложения из того же образа | http, worker, scheduler, realtime, console |

Process role не создаёт нового владельца данных или Composer-графа. Миграция
запускается console job с migrator-ролью БД. Domain, module, application,
service cell и process role не используются как взаимозаменяемые слова.

## Уже сделано

В записи реализации 2026-10-28 оценщик
[`php tools/tests/target-architecture.php`](../../../tools/tests/target-architecture.php)
проходил по всем 17 секциям: `selftest`, `foundation-docs`, `transition-tools`,
`cells`, `school-core`, `school-clubs-showcase`, `identity`, `settings`,
`platform-registries`, `notifications`, `moderation`, `ai`, `commerce`,
`government`, `contours`, `ops-supply-chain`, `passports`. Паспорта модулей
(секция `passports`, `modules/*/*/CONTEXT.md`) и артефакты восьми контуров
(секция `contours`) реализованы. Это структурное доказательство: полный runtime/release
результат восьми контуров, полный gate и GitHub CI на 2026-10-30 не подтверждены;
gate 19 прерван на `suites-ai`. Итоговая приёмка остаётся открытой.
Раздел «Отложено с триггерами» этим не закрывается.

# Финальная карта

## Логические контексты

| Domain | Bounded context | Модуль |
|---|---|---|
| Platform | Platform Control | Platform |
| Identity | Identity and Access | Identity |
| Storage | File Custody | Files |
| Communication | Notification Delivery | Notifications |
| Trust | Trust and Safety | Moderation |
| School | School Organization | SchoolOrg |
| School | Student Contingent | Contingent |
| School | Timetable | Timetable |
| School | Academic Journal | Journal |
| School | School Insights | Analytics |
| School | Extracurricular Activities | Clubs |
| Community | Social Network | Social |
| Community | Messaging | Messenger |
| AI | AI Execution | AiCore |
| Commerce | Billing and Ledger | Billing |
| Commerce | Marketplace | Marketplace |
| Government | Government Oversight | Government |
| Content | Learning Library | Library |
| Content | Content Production | ContentStudio |
| Learning | Tutoring | Tutoring |
| Public | Public Showcase | Showcase |

Library и Tutoring имеют skeleton-статус: наличие каталога не доказывает готовность
продуктового поведения и не является основанием для отдельного deployable.

## Начальные service cells

Технический id = имя `apps/<id>`. Название из аудита хранится только в
`service.json.display_name`; оно не меняет id протокола, schema, роль или producer.
Модули находятся в `modules/<id>/<Module>`, namespace — `<Module>\`,
Composer — `edufy/<module-kebab>`.

| display_name (audits/arch.md) | service id = `apps/<id>` | kind | Модули | PG schema | processes | criticality |
|---|---|---|---|---|---|---|
| platform-control | `platform` | owner | Platform | `platform` | http, worker, scheduler, console | tier-1 |
| identity | `identity` | owner | Identity | `identity` | http, worker, scheduler, console | tier-0 |
| school-core | `school` | owner | SchoolOrg, Contingent, Timetable, Journal, Analytics, **Clubs** | `school` | http, worker, scheduler, console | tier-1 |
| community | `community` | owner | Social, Messenger | `community` | http, worker, realtime, scheduler, console | tier-2 |
| trust-safety | `moderation` | owner | Moderation | `moderation` | http, worker, scheduler, console | tier-0 |
| notifications | `notifications` | owner | Notifications | `notifications` | http, worker, scheduler, console | tier-1 |
| files | `files` | owner | Files | `files` | http, worker, scheduler, console | tier-1 |
| content-learning | `content` | owner | Library, ContentStudio, **Tutoring** | `content` | http, worker, scheduler, console | tier-2 |
| ai | `ai` | owner | AiCore | `ai` | http, worker, scheduler, console | tier-2 |
| commerce | `commerce` | owner | Billing, Marketplace | `commerce` | http, worker, scheduler, console | tier-1 |
| government | `government` | owner | Government | `government` | http, worker, scheduler, console | tier-1 |
| public-showcase | `public` | owner | Showcase | `public_portal` | http, worker, console | tier-2 |
| edge-staff | `admin` | bff | — | `null` | http, console | tier-2 |
| edge-student | `student` | bff | — | `null` | http, console | tier-2 |

У `apps/admin` и `apps/student` состав `modules: []`, `db.schema: null`.
Текущий каталог содержит 103 HTTP-операции; 103-я — `content.passages.read`,
query владельца `content` для чтения фрагментов материалов через порт AiCore.

Удаляются `apps/academy`, `apps/learning`, `contracts/academy`, `contracts/learning`,
schemas `academy`, `learning`, роли `academy_*`, `learning_*`, compose-сервисы
`svc-academy*`, `svc-learning*`. Новые пути модулей — только
`modules/school/Clubs/` и `modules/content/Tutoring/`. Namespaces `Clubs\`,
`Tutoring\` и Composer-имена `edufy/clubs`, `edufy/tutoring` не меняются.
Удаления и переносы контрактов проходят через cutover-реестр, описанный ниже.

## Возможные выделения

Analytics, Messenger, Tutoring, Marketplace, Clubs, Library и Audit остаются
кандидатами, а не задачами немедленного выделения. Аналитическая нагрузка,
realtime throughput, самостоятельный B2C-продукт, lifecycle продавцов,
межорганизационные клубы, ingestion/search или объём аудита могут стать поводами
для измерения. Решение требует минимум трёх условий из раздела
«Правила выделения сервиса».

# Edge и клиенты

`admin` (kind `bff`, display_name `edge-staff`) и `student` (kind `bff`,
display_name `edge-student`) — два BFF. Они агрегируют API владельцев для клиента,
не владеют таблицами, не принимают
доменных решений и не копируют правила авторизации. Окончательное решение
о допустимости эффекта принимает owner.

Новые public/parent/government/mobile BFF и `/api/mobile/v1/*` отложены
до первого реального клиента с отдельным циклом релизов либо особыми требованиями
security/latency. Пустые composition roots заранее не создаются.

# Platform Control

`platform` / Platform — технический control plane: определения настроек,
versioned snapshots, lifecycle-политики, технические registries и audit primitives.
Он не владеет школьным членством, отметками, подписками, министерскими полномочиями,
модерационными санкциями и бизнес-видимостью файлов. Tenancy и авторизация имеют
порты к будущим Tenant/AzGuard; region control plane отложен.

Существующий `packages/outbox/src/PolicySnapshot.php` используется с исправлением
покрытия ключей, ревизии и монотонности. Событие
`platform.settings.snapshot_changed` обновляет локальный versioned snapshot.
Бизнес-операция читает подтверждённую локальную версию, при необходимости фиксирует
её в outcome; синхронное чтение допустимо при отсутствии обязательного snapshot.
Локальные overrides настроек не превращаются в remote put/forget API.

Определения настроек и lifecycle-политик объявляются каталогами-данными:
`contracts/<declaring-service>/platform/v1/settings.json` и
`contracts/<declaring-service>/platform/v1/lifecycle.json`.
`platform:catalog:sync` выполняется release job, а не пользовательским запросом.
Технический chassis состоит только из `kernel`, `runtime`, `wire`, `outbox`,
`testing`; наблюдаемость размещается в `packages/runtime`.

# Identity

`identity` / Identity владеет account, credentials, аутентификацией, session,
канонической идентичностью, guardianship, consent, delegation и глобальными grants.
Он не владеет school membership, должностью сотрудника школы, зачислением в класс,
министерской должностью, членством в клубе или статусом продавца.

Школьные данные Contingent `idt_*` уже принадлежат school; они не переносятся
в Identity. Фасады school membership/crisis и маршрутизация через Identity
удаляются в пользу владельца School. Укрупнённый запрос
`identity.guardianship.read` возвращает данные своего контекста, а окончательную
проверку полномочий для эффекта выполняет потребитель-владелец.
Секреты, credentials и session tokens не входят в события и durable payload.

# School Core

`school` / display_name `school-core` объединяет шесть модулей. Совместное
развёртывание не объединяет их модели, namespace, migrations и Contracts.

| Модуль | Ответственность и граница |
|---|---|
| SchoolOrg | Школьная организация, классы, помещения, учебные годы и календарь; не каноническая идентичность человека |
| Contingent | Школьное членство, enrollment, школьные роли и привязки; только он меняет enrollment; `idt_*` остаются в schema school |
| Timetable | Сетка звонков, регулярное расписание и изменения дня; не факт проведённого урока и не отметка |
| Journal | Школьный урок, отметки, посещаемость и сдача работ; AI proposal не становится отметкой без авторизованного доменного действия |
| Analytics | Производные школьные read models и агрегаты; не запись исходных фактов Journal/Contingent |
| Clubs | Клубы, руководство, членство и занятия клубов; локальные зависимости от школьных модулей через их Contracts |

Clubs переезжает в `modules/school/Clubs`; адаптеры
`Clubs\Infrastructure\School\Local<Port>` вызывают только
`<ProviderModule>\Contracts\*`. 13 школьных операций, нужных только Clubs,
становятся локальными. Remote API отвечает на сценарий потребителя:
`school.audience.resolve`, `school.parent_visibility.check`; критическая запись
перепроверяется владельцем эффекта. Детальные PHP-порты внутри cell сохраняются.

Analytics публикует `analytics.school_facts.published` для Government.
`school.facts.read` используется только для rebuild, а не при открытии отчёта.
Прочие Analytics-входы как event-проекции отложены до нагрузки или требования
свежести.

# Community

`community` содержит Social и Messenger и единственную realtime process role.
Social владеет постами, комментариями, реакциями, лентой, community membership
и состоянием публикации. Он не владеет публичной страницей школы, школьным
членством, moderation case, доставкой уведомлений или bytes файлов.
Draft можно сохранить при недоступности Moderation; публикация должна быть
заблокирована либо удержана до допустимого решения.

Messenger владеет беседами, их участниками, сообщениями, историей изменений,
статусами доставки и read cursor. Участники и business scope проверяются перед
открытием беседы; затем проверяется локальное активное членство. Message и outbox
пишутся атомарно; WebSocket/push выполняются после commit. Бизнес-правила
переписки не заменяют актуальную авторизацию владельца.

Внутренняя переработка Messenger и реализация `ChatomMessengerDriver` отложены;
требования к chatom описываются в [integrations/](../integrations/README.md).

# Trust and Safety

`moderation` / Moderation, display_name `trust-safety`, владеет жалобами,
moderation cases, решениями о санкциях и crisis-процессом. Он не меняет чужой
пост, сообщение, account или entitlement напрямую. Moderation решает санкцию,
владелец capability применяет её по событию с inbox-дедупликацией.

Prescreen не передаёт владение контентом. Crisis имеет короткий путь к решению
и уведомлению людей; генеративный AI не является обязательной зависимостью,
его отказ не блокирует человеческий crisis signal. Полномочия, scope и безопасная
деградация проверяются тестами сразу при изменении этого контура.

# Notifications

`notifications` / Notifications владеет каналами, шаблонами, попытками провайдера,
receipt, inbox, suppression, quiet hours, retry state и аудитом доставки.
Он не владеет родительскими отношениями, school membership и crisis decision.

**В этом переходе Notifications остаётся потребителем бизнес-событий (D13).**
Маппинг событие→уведомление остаётся здесь; получатели разрешаются через
`school.audience.resolve`, `identity.guardianship.read`,
`school.parent_visibility.check`. Producer-side intents с готовыми recipients
отложены до отдельного плана после запуска. Это явное изменение предложения
аудита, а не скрытая миграция маппингов в producers.

Категории объявляются в
`contracts/<declaring-service>/notifications/v1/categories.json` и синхронизируются
`notifications:catalog:sync` в release job. Runtime-регистрация из пользовательского
запроса не используется. Push не несёт секретных и особо чувствительных данных;
содержимое загружается после авторизации.

# File Custody

`files` / Files владеет bytes, object key, версиями, hash, MIME, scan/quarantine,
retention, hold и физическим удалением. Доменный владелец хранит свою ссылку
на attachment и решает видимость бизнес-объекта; Files не дублирует модели
домашнего задания, сообщения или поста.

K2 `files.commit_binding_v1` и visibility callbacks сохраняются; EXECUTE после
слияния — у `school_runtime` и `government_runtime`. Capability tickets сейчас
не реализуются. Протокол описывается в
[`vaulter.requirements.md`](../integrations/vaulter.requirements.md), а реализация
приходит с интеграцией Vaulter. Ticket не заменяет атомарность K2; внутренний
Files не перерабатывается в конкурирующее хранилище.

# Content and Learning

`content` / display_name `content-learning` содержит Library, ContentStudio
и Tutoring в одной owner-schema `content`.

- Library — источники, provenance, сегменты, цитаты и rights metadata.
  Skeleton-статус не позволяет заявлять готовый ingestion/search продукт.
- ContentStudio — authoring, drafts, versions, production/publication manifests,
  legal/age/moderation/entitlement gates. AI готовит результат, решение
  о публикации остаётся у ContentStudio.
- Tutoring — отдельный bounded context коммерческого обучения, пока skeleton.
  Целевой путь `modules/content/Tutoring`; namespace `Tutoring\`, Composer
  `edufy/tutoring` сохраняются. Школьный урок Journal и tutoring session — разные
  модели; будущее B2C-обучение не требует школьного enrollment.

Модули не владеют file bytes, payment ledger, moderation case или исполнением
AI-провайдера. Отдельная schema Tutoring и отдельный сервис learning не создаются.

# AI Execution

`ai` / AiCore владеет AI tasks, provider execution, proposals, usage metering,
AI/voice sessions, knowledge map, prompt/template versions и eval results.
Он не владеет отметкой, публикацией, ledger, санкцией, consent или school membership.

AI создаёт proposal/recommendation/classification/draft. Владелец домена повторно
авторизует действие перед записью факта; подтверждение task само по себе не пишет
отметку. Длительное выполнение асинхронно, завершение — `aicore.run.completed`.
Адаптеры и credentials провайдеров изолированы в AiCore; потребитель знает порт
операции и typed result.

Для платного эффекта нужны подтверждённые entitlement/reservation, лимит стоимости,
actor, subject, purpose, tenant, consent и retention policy. Неизвестный исход
провайдера не разрешает автоматическое повторное списание или release.
Agent Tools получает требования в [integrations/](../integrations/README.md),
его интеграция в этом переходе не выполняется.

# Commerce

`commerce` объединяет Billing и Marketplace в schema `commerce`, сохраняя разные
модели и модульные Contracts. Billing — ledger, reservations, capture/release,
refunds, subscriptions, entitlements и reconciliation. Marketplace — listings,
orders и их lifecycle; он не пишет ledger напрямую и не владеет content/tutor/account.

Денежный ledger append-only: корректировка — новая запись. Команды с записью
идемпотентны по `operation_id`. Недоступность Commerce не позволяет локальному
fallback выдать разрешение на billable effect. Timeout/lost reply = `unknown`,
а не отказ или успех; автоматический повтор и release при неизвестном результате
не допускаются. Внешний вызов не выполняется под SQL-lock или в транзакции.

Внутренние Billing/Marketplace не переписываются: переход сужает внешнюю
поверхность commerce. Требования к Billium фиксируются в
[integrations/](../integrations/README.md), включая явную единицу денег.
Покрытие школьных кредитов и AI-entitlement пакетом Billium требует отдельного
решения; документ не объявляет его подтверждённым.

# Government

`government` / Government владеет юрисдикцией, ministry membership/verification,
отчётными обязательствами, privacy-filtered projections, disclosure decisions
и exports. Он не владеет школьной организацией, учениками, отметками, account,
file bytes и исходными Analytics metrics.

`analytics.school_facts.published` и локальные входы обновляют Government-проекции.
Открытие отчёта читает их без runtime fan-out по школам. `school.facts.read`
разрешён для rebuild. Проекция сохраняет происхождение, период, время построения,
свежесть, suppression rule и visibility level.

Персональное раскрытие отделено от агрегированной статистики: нужны текущие
полномочия, jurisdiction, purpose/legal basis, ссылка на case, ограниченный набор
полей и audit до выдачи. Наличие события не является основанием раскрыть PII.
K2 для Government сохраняется.

# Public Showcase

`public` / Showcase, display_name `public-showcase`, владеет публичными страницами,
их публикацией и заявками с витрины. Его schema — `public_portal`, а не `public`.
Публичная заявка и школьное enrollment — разные факты разных владельцев.
Showcase получает разрешённые факты публикации через контракты, не читает Social
или School SQL и не раскрывает внутренние данные по одному лишь наличию события.
Внешняя поверхность public в рамках укрупнения API не перерабатывается.

# Университеты

Университетские модули и универсальная модель School + University — non-goal.
UUID и отсутствие hardcoded endpoints уже дают техническую основу для дальнейших
решений; новые contexts появятся только по отдельному продуктовому решению.

# Модель данных

Одна PostgreSQL 16, одна database; schema на owner задаётся
`service.json.db.schema`. Роли: `<s>_owner` (NOLOGIN), `<s>_migrator`,
`<s>_maintenance`, `<s>_runtime`, управление — `tools/bin/db`.
Технический транспорт находится в schema `integration` с узкими функциями.
`admin` и `student` не имеют бизнес-schema.

Единственные бизнес-SQL исключения — K1
`identity.assert_canonical_reference_v1` (роль `identity_k1`) и K2
`files.commit_binding_v1` (роль `files_k2`). После слияния K2 EXECUTE —
`school_runtime`, `government_runtime`; `academy_runtime` исчезает.
Межсхемные FK/VIEW/JOIN запрещены (`db verify` V3). Внутри schema FK разрешены
только между модулями с Composer require (W9).

Владение таблицами задаётся `architecture/manifests/modules.json`
(`owns_prefixes`, `owns_tables`, `not_owned`) и
`architecture/manifests/data-ownership.json`. При переносе модуля таблицы
не переименовываются: Clubs сохраняет `org_club_*`; его таблицы явно перечисляются
в `owns_tables` Clubs и `not_owned` SchoolOrg с общим префиксом `org_`.
Таблицы `idt_*` Contingent принадлежат school, не Identity.

Tenant scope задаётся явной колонкой (`school_id`, `ministry_id`, …).
`Edufy\Kernel\Tenancy\TenantContext` неизменяем в request/job; job payload
несёт scope. ID — UUID (167 из 169 PK уже используют `uuid('id')`).
Database/кластер на cell, schema на модуль и запрет FK внутри cell отложены
до измеренной потребности; предварительно требуется заменить K1/K2.

# Региональная модель

Multi-region и `home_region` отложены до требования второго региона.
Global control plane и regional data plane заранее не создаются. Секреты,
endpoints и residency policy не должны зашиваться в доменные модели;
университеты и регионы не расширяют текущий scope перехода.

# Взаимодействия

Синхронный owner-call нужен только когда без ответа нельзя безопасно продолжить:
авторизация, денежная reservation, consent, выдача capability, немедленная команда,
чувствительное раскрытие. Аналитика, уведомления, копирование факта в read model,
лента, массовые отчёты и cleanup используют асинхронное распространение фактов.
Выдача capability как критерий синхронности не вводит отложенные Files tickets.

На пользовательский запрос — не более двух последовательных owner-hop; нет циклов
A→B→A. Timeout обязателен. Retry допустим только для идемпотентных операций
по явному протоколу; timeout/lost reply сохраняется как `unknown`, без автоповтора.
Команды с записью идемпотентны по `operation_id`.

Application handler владельца открывает транзакцию. Внутри — только локальные
чтения/записи, audit, outbox, inbox, idempotency outcome. HTTP/внешние вызовы
запрещены внутри DB-транзакции и под SQL-lock. Один удалённый ответ покрывает
сценарий потребителя; внутренние PHP-порты могут оставаться детальными.
Владелец критической записи перепроверяет условия эффекта.

События: transactional outbox → at-least-once → inbox-дедупликация.
Порядок гарантируется только по ключу агрегата; exactly-once не заявляется.
Конверт E1 `contracts/_shared/event.schema.json` сохраняется. `name` без версии,
`version` — целое, несовместимая схема добавляется рядом как `v<N+1>.schema.json`.
Moderation решает санкцию, владелец capability применяет её; AI создаёт proposal,
доменный владелец пишет факт после повторной авторизации.

# Ключевые процессы

Восемь контуров описываются в `docs/03_Dev/design/processes/CONTOUR-0N_<name>.md`
и доказываются component/application-тестами. Эти описания не объявляют системный
compose-прогон завершённым: он отложен до первой staging-среды.

| Контур | Владелец эффекта и проверяемая граница |
|---|---|
| Enrollment | Только Contingent меняет enrollment; принадлежность и scope проверяются School, Identity не становится вторым владельцем |
| Mark publication | Journal авторизует и пишет отметку с outbox; Notifications не участвует в транзакции |
| AI assessment | AiCore возвращает proposal; доменный факт пишет владелец после повторной авторизации; unknown не создаёт повторный платный эффект |
| Social publication | Social сохраняет draft; Moderation влияет на разрешение публикации, Showcase принимает разрешённый факт |
| Crisis signal | Короткий путь Moderation к людям; отказ AI-провайдера не блокирует human signal |
| Payment | Идемпотентные reservation/capture/release; unknown не трактуется как отказ и не вызывает автоматический release |
| File upload | Files владеет bytes, доменный владелец — binding/visibility; K2 сохраняет атомарность, capability tickets отложены |
| Government report | Отчёт строится из локальных privacy-filtered projections; pull только для rebuild, без runtime fan-out |

# Машинный каталог

Ручной факт хранится один раз: `service.json`, модульный `composer.json`, manifests
владения и contracts. `service.yaml`, `module.yaml`, `architecture/catalog`
не вводятся. Новые схемы:
`architecture/schemas/{service,module,cutover,notification-categories,platform-settings-catalog,platform-lifecycle-catalog}.schema.json`.
Производные — `architecture/generated/dependencies.json` и
`architecture/generated/modules/<Module>.json`.

`operations.json` + JSON Schema 2020-12 — источник remote API.
`php tools/bin/contracts export --write` генерирует OpenAPI 3.1
`contracts/<owner>/http/v1/openapi.generated.json` и AsyncAPI 3.0
`contracts/<owner>/events/asyncapi.generated.json`; режим `--check` обязателен
в CI. Метаданные timeout/idempotency — расширения `x-edufy-*`.
Generated-файлы вручную не редактируются; поддержка `http/v2` в check/compat
отложена до первого v2-контракта.

Каталоги-данные объявляющего сервиса:
`contracts/<declaring-service>/<registry-owner>/v1/<kind>.json`, в том числе
`.../notifications/v1/categories.json`, `.../platform/v1/settings.json`,
`.../platform/v1/lifecycle.json`. Схемы — `architecture/schemas/<kind>.schema.json`.
Синхронизация — `platform:catalog:sync`, `notifications:catalog:sync` в release job.

## Правила имён

- Service id: `^[a-z][a-z0-9]*$`; дефисы запрещены. `display_name` — свободная
  строка. Это ограничение действует в `tools/bin/lib/workspace.php` и
  `packages/wire/src/Contracts/ContractCatalog.php`.
- Приложение: Composer `edufy/app-<id>`. Модуль: `edufy/<module-kebab>`,
  `extra.edufy.service=<id>`, `extra.edufy.module=<Module>`.
- HTTP operation id: `<owner>.<resource>.<verb>`;
  `POST /internal/v1/<resource-kebab>/<verb-kebab>`; схемы
  `contracts/<owner>/http/v1/<resource-kebab>.<verb-kebab>.request.schema.json`
  и `.response.schema.json` (например `club-leadership.can-lead.request.schema.json`).
- Глаголы: `read`, `resolve`, `verify`, `check`, `evaluate`, `holders`, `submit`,
  `request`, `decide`, `change`, `activate`, `grant`, `revoke`, `reserve`, `capture`,
  `release`, `renew`, `status`, `snapshot`.
- Событие: `<module_short>.<aggregate>.<past_participle>`; файл
  `contracts/<producer-service>/events/<name>/v<N>.schema.json`, поле `name`
  конверта E1 без `.v1`. Существующие префиксы сохраняются: `contingent`, `journal`,
  `clubs`, `billing`, `marketplace`, `moderation`, `gov`, `aicore`, `identity`,
  `files`, `showcase`, `notifications`. Новые события перехода:
  `platform.settings.snapshot_changed`, `analytics.school_facts.published`,
  `aicore.run.completed`.
- Порт потребителя: `<Module>\Application\Ports\<Owner>\<Port>`;
  Owner: `Identity`, `School`, `Platform`, `Moderation`, `Ai`, `Commerce`,
  `Community`, `Files`, `Notifications`, `Government`, `Public`.
  HTTP-адаптер: `<Module>\Infrastructure\Clients\<Owner>\Http<Port>`;
  заглушка: `<Module>\Infrastructure\Unavailable\<Owner><Port>`.
- Локальный адаптер Clubs: `Clubs\Infrastructure\School\Local<Port>`,
  только вызовы `<ProviderModule>\Contracts\*`.
- Wire-обработчик: `<Module>\Presentation\Internal\<ResourceCamel>Handlers`;
  привязка в `<Module>ServiceProvider` через
  `HandlerRegistry::bind(<op>, handler, authorizer)`.
- Реестр cutover: `contracts/_cutover/adr-007.json`, схема
  `architecture/schemas/cutover.schema.json`.
- Документы: `docs/03_Dev/ADR/ADR-007_service_cells_target_architecture.md`,
  `docs/03_Dev/design/20_TARGET_ARCHITECTURE.md`,
  `docs/03_Dev/integrations/<package>.requirements.md`,
  `docs/03_Dev/design/processes/CONTOUR-0N_<name>.md`.
- Доказательства перехода: `audits/target-architecture/baseline.md`, `baseline.json`,
  `reviews/<Pn>.md`, `final-audit.md`.

Имена операций и событий для реализации берутся из утверждённого каталога;
примеры исходного аудита не разрешают вводить новые operation id.

# Контекст агентов

Паспорт модуля `CONTEXT.md` описывает назначение, язык, владельца, агрегаты,
инварианты, данные, public commands/queries/events, потребляемые контракты,
авторизацию, отказы, entry points, тесты, ADR и non-goals. Машинные связи выводятся
из существующих manifests, Composer и contracts; второй ручной module manifest
не создаётся. `tools/bin/context-pack` собирает контекст по этим источникам.

`tools/bin/contracts check` проверяет каждый `ports[]`: существуют интерфейс
и метод. Каждый `Infrastructure/Unavailable/*` адаптер должен быть указан
в `ports[].unavailable_adapter` существующей операции. Ручная связь
`architecture/ledger/hybrid-progress.json → runtime_links` выводится из гейта.
Она не заменяется новой ручной таблицей. Отчёт агента и контекст не заменяют
наблюдаемое доказательство boot, теста или структурной проверки.

# Laravel-структура

Сохраняется `src/{Domain,Application,Contracts,Infrastructure,Presentation,Policies}`.
Eloquent в `Domain/Models` допустим для существующего кода; массовый перенос
в `Infrastructure/Persistence` запрещён. Новые сложные правила выделяются в чистые
value objects/predicates в Domain без Eloquent, когда это не требует переписывать
соседний код.

Модуль требует только модули своей cell и `packages/*`; локальные вызовы — через
чужой `Contracts`, без импорта чужого `Infrastructure`. Общих бизнес-PHP DTO
между cells нет. Контроллер не открывает бизнес-транзакцию, listener не выполняет
незаметно удалённую команду, service locator не заменяет порт.

Действующий Deptrac — `tools/deptrac/layers.yaml`, ratchet без роста baseline.
Корневые `deptrac.yaml`, `phpstan.neon` — LEGACY и не являются гейтом.
Чужая сервисная модель физически отсутствует в Composer-графе приложения.

# Надёжность

Минимум перехода: readiness, явная деградация недоступной capability,
timeouts, durable idempotency outcome, outbox/inbox и наблюдаемый backlog.
`unknown` хранится как отдельный исход. Команды не получают автоматический повтор
после потерянного ответа. Отказ Platform не останавливает операции, которым
достаточно обязательного локального snapshot; отсутствие разрешения или
подтверждённой денежной reservation не компенсируется permissive fallback.

Численные SLO, нагрузка, failure injection, consumer outage/restore и region drills
возвращаются при первом staging/production deploy. Tier в таблице cells задаёт
критичность, а не доказанное выполнение SLO.

# Наблюдаемость

В `packages/runtime`: readiness, JSON-логи с correlation и redaction,
метрики outbox. В логах не хранятся credentials и избыточные PII.
OpenTelemetry collector, SLO-числа, дашборды и алерты отложены до первого
staging/production deploy; отдельный observability-пакет сейчас не создаётся.

# Docker и supply chain

Один параметризованный `docker/app.Dockerfile` собирает `SERVICE` из
`apps/<service>`, `modules/<service>`, `packages` и собственных contracts.
У каждого приложения свои `composer.json`, `composer.lock`, providers и кеши.
Один образ запускается с разными process roles; чужой код исключён конструкцией
сборки. Общие тома кешей между приложениями запрещены.

Минимум supply chain: GitHub Actions закреплены full SHA, `composer audit`,
secret scan, dependency review. SLSA provenance, подпись образов, admission policy
и публикация SBOM отложены до первого production release pipeline.

# Security

Владелец эффекта проверяет actor, scope и актуальные условия полномочий.
Service credential доказывает вызывающий сервис, но не заменяет пользователя;
BFF и event payload не являются источником полномочий. School проверяет школьный
scope и parent visibility, Identity — identity/guardianship/consent, Government —
jurisdiction/disclosure, Commerce — разрешение денежного эффекта.

В durable state сохраняются несекретные основания решения, policy version,
scope и outcome; credentials не попадают в outbox, job, audit body или лог.
Runtime не выполняет DDL; migrator не принимает пользовательский трафик.
Авторизация и tenancy используют порты к будущим AzGuard/Tenant; подключение
этих внешних пакетов не является частью перехода.

# Что изменить в текущей системе

Устранить фасады Identity поверх School; сделать Clubs локальным потребителем
школьных Contracts; укрупнить remote API по сценарию; заменить runtime-регистрации
каталогами; исправить settings snapshots; перевести Government на projections.
Notifications продолжает потреблять бизнес-события, capability tickets Files
не внедряются. Внешние пакеты не подключаются и не меняются: только
[`integrations/<package>.requirements.md`](../integrations/README.md).

## Отклонения от audits/arch.md

| Раздел аудита | Решение | Правило Edufy |
|---|---|---|
| Архитектурные уровни | Принято | Термины в стандарте и глоссарии; cell = `apps/<id>` |
| 21 bounded context | Принято | 21 модуль, skeleton-статус Tutoring/Library отмечается |
| 12 service cells | Принято по составу | academy→school, learning→content; технические id сохраняются |
| Имена platform-control/school-core/trust-safety/content-learning/public-showcase | Отклонено как id | Только `display_name`; дефисы запрещены в id/schema/ролях/producer |
| 5–6 edge BFF | Частично реализован | `admin` и `student`; остальные по клиентскому триггеру |
| `modules/academy/Clubs`, `modules/learning/Tutoring` | Отклонено | `modules/school/Clubs`, `modules/content/Tutoring` |
| Logical DB на cell, запрет FK через модуль | Отложено/отклонено | Одна DB, schema на owner, K1/K2; FK внутри schema по Composer-зависимостям |
| OpenAPI/AsyncAPI как источник | Изменено | Генерация из `operations.json` + JSON Schema 2020-12 |
| `.v1` в имени события | Отклонено | `name` без версии, отдельные `version` и `v<N>.schema.json` |
| 10 chassis-пакетов | Отклонено | Пять существующих; Tenant/AzGuard — внешние пакеты |
| YAML manifests и `architecture/catalog` | Изменено | `service.json` + JSON Schemas + `architecture/generated/*` |
| Domain без Laravel/Eloquent | Изменено | Новые чистые правила без массового переноса моделей |
| Двоевластие school membership | Уточнено | `idt_*` Contingent уже в school; убрать Identity relay |
| Settings snapshots | Принято с исправлением | Существующий PolicySnapshot: ключи, ревизия, монотонность; `platform.settings.snapshot_changed` |
| Runtime-регистрации | Принято | Каталоги-данные и `*:catalog:sync` в release job |
| Укрупнение remote API | Принято | Утверждённый каталог операций вместо зеркал PHP-портов |
| Files capability tickets | Отложено | Требования Vaulter; K2 и visibility callbacks остаются |
| Government projections | Принято | `analytics.school_facts.published`; `school.facts.read` только rebuild |
| 8 ключевых контуров | Принято | `CONTOUR-0N_*` + component/application-тесты; системный compose-прогон отложен |
| Наблюдаемость/надёжность | Минимум | Readiness, JSON correlation/redaction, outbox metrics; OTel/SLO/дашборды отложены |
| Supply chain | Минимум | Actions full SHA, audit, secret scan, dependency review; подпись/provenance/admission отложены |
| Университеты/регионы | Non-goal | UUID и отсутствие hardcoded endpoints уже выполнены |

Дополнительно по D13 Notifications сохраняет разрешение получателей у себя через
укрупнённые запросы; producer-side intents не вводятся. Обоснования вариантов
и полный принятый набор решений находятся в ADR-007.

# Правила выделения сервиса

Нужно не менее трёх подтверждённых измерениями условий: отдельный профиль
масштабирования, SLO, security boundary, независимая команда, темп релизов,
значимый выигрыш blast radius, крупный API, редкие cross-boundary transactions,
низкая change coupling, собственная эксплуатационная ответственность.

Выделение откладывается, если модули постоянно меняются вместе, требуют немедленных
ответов соседа или общих транзакций, не имеют отдельной команды/production workload
либо выделение создаёт только HTTP-копию PHP-интерфейса. Для отдельной database
предварительно заменяются K1/K2.

# Запрещённые решения

- Общий Laravel root или общий Composer lock для всех deployables.
- Межсервисный SQL вне узких K1/K2 и технического транспорта, межсхемные FK/VIEW/JOIN,
  общие бизнес-Eloquent models и импорт чужого Infrastructure.
- Platform как владелец всех бизнес-правил, Identity как второй владелец School.
- Удалённый endpoint на каждый repository method, HTTP в транзакции/под SQL-lock,
  синхронное уведомление в бизнес-транзакции, скрытая remote-команда в listener.
- Автоповтор команды после timeout/lost reply, трактовка `unknown` как отказа,
  повторное списание или release неизвестного платного эффекта.
- Полномочия из event payload, AI как владелец доменной истины,
  копирование авторизации в BFF и service locator вместо порта.
- Удаление/перенос операции или события без cutover-записи в том же коммите;
  ослабление гейтов, рост Deptrac baseline, новые `continue-on-error`.
- Skeleton-сервис, новые chassis или Kafka/Kubernetes/service mesh без триггера;
  универсальная модель School + University и массовый перенос Eloquent-моделей.

# Репозиторий

```text
apps/<id>/                         14 Laravel composition roots; service.json
modules/<service>/<Module>/         21 Composer-пакет, каталог = владелец
modules/school/Clubs/               Clubs\, edufy/clubs
modules/content/Tutoring/           Tutoring\, edufy/tutoring
packages/{kernel,runtime,wire,outbox,testing}/
contracts/<owner>/http/v1/          operations.json + request/response schemas
contracts/<owner>/events/<name>/    v<N>.schema.json
contracts/_shared/                 E1 и общие transport-схемы
contracts/_cutover/adr-007.json     одноразовый pre-launch реестр
architecture/schemas/              схемы каталогов
architecture/generated/            производные dependencies.json, modules/<Module>.json
architecture/manifests/            владение и действующие manifests
architecture/archive/2026-10-a-wave/ завершённые миграционные материалы
docs/03_Dev/integrations/            требования внешних пакетов
docs/03_Dev/design/processes/        CONTOUR-0N_<name>.md
tools/bin/context-pack              сборка контекста из источников
```

В `architecture/archive/2026-10-a-wave/` переносятся
`architecture/ledger/{hybrid-progress,code-links,data-links,closed-iteration-debt}.json`
и неиспользуемые
`architecture/manifests/{contracts,foundation-crosswalk,kernel,packages,requirement-transitions,baseline-findings}.json`.
`test-migration.json`, `table-ownership-baseline.json`, `data-ownership.json`,
`modules.json`, `profiles.json`, `capabilities.json` остаются. Корневой `tests/`
служит источником test-migration ledger; тесты запускаются через `tools/bin/test`.

Сохраняются `workspace check` (W1–W10), `workspace manifest --write|--check`,
`contracts check|compat|doubles`, `tools/bin/gate <base> [--suites] [--full] [--only=a,b]`,
`tools/bin/test module|service|ledger`, `tools/tests/service-suites.sh <s>`,
`tools/tests/db-clean-install.sh`, `tools/tests/k1-canonical-reference.php`,
`tools/tests/k2-binding.php`, `tools/tests/outbox-transport.sh`.
`tools/bin/isolation <s>` применяется вместе с `tools/tests/isolation-gate.php`:
одной isolation недостаточно, она может вернуть exit 0 при findings.

Сохраняются `packages/wire` (`WireClient`, `HandlerRegistry`, `WireKernel`,
`PostgresIdempotencyRegistry`), `packages/outbox` (`OutboxWriter`, `PolicySnapshot`,
`ReadsPolicySnapshot`), `packages/kernel` (`TenantContext`, `TenantKey`, registries),
`packages/runtime` (`Service`, `/up`, `CapabilityUnavailable`).
Семантика outcome/idempotency/unknown — в [`contracts/README.md`](../../../contracts/README.md).

# План перехода

Сначала фиксируются ADR-007, этот документ и требования к внешним пакетам, затем
машинные схемы и cutover-механизм. API укрупняются и привязываются к owners;
Clubs/Tutoring перемещаются на месте, старый путь удаляется при проверке нового.
Следом проверяются данные, settings, каталоги, проекции, восемь контуров,
минимальная наблюдаемость и supply chain. Готовность каждой части доказывается
своими структурными и поведенческими проверками.

## Pre-launch cutover

Внешних потребителей и production-сообщений нет. Удаление draft/active операций,
перенос/удаление событий и удаление academy/learning допускаются `contracts compat`
только через `contracts/_cutover/adr-007.json` по
`architecture/schemas/cutover.schema.json`. Запись и реальное удаление/перенос —
в одном коммите; запись без реального удаления — ошибка `contracts check`.
Обновление compat baseline не заменяет реестр.

## Отложено с триггерами

| Что | Триггер возврата |
|---|---|
| Дополнительные Edge-* BFF сверх admin/student и `/api/mobile/v1/*` | Первый реальный клиент с отдельным циклом релизов или отдельные security/latency требования |
| Отдельная database/кластер на cell; schema на модуль; запрет FK внутри cell | Измеренный конфликт ресурсов или требование изоляции/PITR; предусловие — замена K1/K2 |
| Выделение Analytics/Messenger/Tutoring/Marketplace/Clubs/Library/Audit | ≥3 измеренных условия из раздела «Правила выделения сервиса» |
| Новые chassis-пакеты (`observability`, `azguard-bridge`, …) | ≥2 независимых потребителя с отдельным lifecycle |
| Domain без Eloquent | Конкретный агрегат, где ORM мешает тестированию/конкурентности |
| OpenTelemetry collector, SLO-числа, дашборды, алерты, нагрузка, failure injection, restore/region drills | Первый staging/production deploy |
| SLSA provenance, подпись образов, admission policy, публикация SBOM | Первый production release pipeline |
| Multi-region, `home_region` | Требование второго региона |
| University-модули | Отдельное продуктовое решение |
| Kafka, Kubernetes, service mesh, Backstage | Измеренная необходимость / несколько команд |
| Producer-side notification intents | Отдельный план после запуска |
| Analytics-входы как event-проекции (кроме Government feed) | Нагрузка или требование свежести |
| Files capability tickets | План интеграции Vaulter |
| `ChatomMessengerDriver`, интеграции Billium/Vaulter/Agent Tools/Tenant | Готовность пакета по `docs/03_Dev/integrations/*` |
| Поддержка `http/v2` в `tools/bin/contracts check/compat` | Первый v2-контракт |
| Системный multi-service compose-прогон контуров | Первая staging-среда |

# Условия стабильного ядра

Каждый факт имеет одного владельца, модуль — паспорт и производный manifest,
приложение — явный состав. Generated OpenAPI/AsyncAPI и dependency graph
воспроизводимы; контекст собирается из источников. Remote API не копирует repository
methods; нет запрещённого SQL и HTTP в транзакциях; команды имеют идемпотентные
outcomes, consumers выдерживают duplicates. Секции архитектурного оценщика
[`php tools/tests/target-architecture.php`](../../../tools/tests/target-architecture.php)
проходят по мере реализации; структурный гейт запускается как `tools/bin/gate main`.

Структурные гейты выполняются на каждом пункте; опасные зоны (идемпотентность,
авторизация/scope новых query, settings, K1/K2, деньги, outbox/inbox, crisis)
получают тесты сразу, каждая новая операция — producer-тест.
Широкие suites — в validation фазы. Тесты БД идут только через docker compose
tools с `TEST_RUN_ID` на одноразовой `_test`-базе; dev-база и `.env` не используются.

Production-like load, restore proof, SLO/telemetry, signed images и системные
end-to-end contours остаются отдельными доказательствами при соответствующих
триггерах. Завершение текущего перехода не объявляет эти отложенные работы выполненными.

## Окончательный вид

21 bounded context, 12 owner-cells и два BFF (admin и student); одна PostgreSQL со schema
на owner и явными K1/K2; крупные owner API, асинхронные факты и локальные projections;
пять chassis-пакетов; машинный каталог без дублирования источников. Модульные
границы позволяют позднее менять эксплуатационную группировку по измерениям,
сохраняя модель и явное владение.
