---
parent: "[[Edufy]]"
type: adr
tags: [edufy, adr, architecture, services, cells, contracts]
created: 2026-10-19
status: accepted
supersedes-part-of: ADR-006 (состав сервисов)
---

# ADR-007: service cells и целевая архитектура Edufy

## Статус

**Accepted — 2026-10-19.** Частично заменяет
[ADR-006](ADR-006_apps_per_service_monorepo.md) в части состава сервисов:
14 приложений вместо 15 (12 owner-cells и два BFF: admin и student), Clubs переходит из academy в school, Tutoring —
из learning в content. Модель apps-per-service, физическая изоляция Composer
и образов, правило «каталог модуля = владелец», K1/K2 и outbox/inbox сохраняются.
Самодостаточное описание цели —
[20_TARGET_ARCHITECTURE.md](../design/20_TARGET_ARCHITECTURE.md).

## Контекст

Исходный [audits/arch.md](../../../audits/arch.md) предлагает 21 bounded context,
12 owner-cells, крупные remote API и асинхронное распространение фактов.
Синтез исходного аудита и независимых проверок GPT-6 Astra и Grok 4.7 подтверждает
это направление, но выявляет несовместимость части предложений с протоколами Edufy.

Структура ADR-006 уже соответствует аудиту примерно на 70%; кодовая база около
208 тыс. строк имеет работающие гейты. Пересборка в новом дереве дороже миграции
на месте. Технические service id запрещают дефисы; K1/K2 требуют общей database;
contracts check/compat/doubles уже используют operations.json и JSON Schema.
Ручной второй каталог создаст дрейф. Часть remote API буквально повторяет PHP-порты;
привязка таких зеркал по HTTP дороже их укрупнения, особенно для skeleton-сервисов.

До запуска нет внешних потребителей и production-сообщений. Это позволяет один
явный pre-launch cutover без бессрочного сохранения переходных владельцев и API.
Требования к будущим внешним пакетам фиксируются отдельно от их реализации.

## Решение

1. **D1 — гибридная миграция на месте.** Работа выполняется в текущих каталогах.
   Единственные переносы модулей — Clubs и Tutoring через `git mv`; старый путь
   удаляется в том же пункте, где новый привязан и проверен.
2. **D2 — 12 owner-cells и два BFF.** Технические id сохраняются; имена аудита
   записываются в `service.json.display_name`. Service cell — единица совместной
   сборки, развёртывания и релиза, представленная одним `apps/<id>`; process role —
   способ запуска того же приложения, а не отдельный владелец.

   | display_name | service id | kind | Модули |
   |---|---|---|---|
   | platform-control | `platform` | owner | Platform |
   | identity | `identity` | owner | Identity |
   | school-core | `school` | owner | SchoolOrg, Contingent, Timetable, Journal, Analytics, Clubs |
   | community | `community` | owner | Social, Messenger |
   | trust-safety | `moderation` | owner | Moderation |
   | notifications | `notifications` | owner | Notifications |
   | files | `files` | owner | Files |
   | content-learning | `content` | owner | Library, ContentStudio, Tutoring |
   | ai | `ai` | owner | AiCore |
   | commerce | `commerce` | owner | Billing, Marketplace |
   | government | `government` | owner | Government |
   | public-showcase | `public` | owner | Showcase |
   | edge-staff | `admin` | bff | — |
   | edge-student | `student` | bff | — |

   `apps/admin` и `apps/student` имеют `modules: []` и `db.schema: null`;
   оба BFF запускают только `http` и `console` и не владеют доменными данными.

3. **D3 — каталог модуля показывает владельца.** Целевые пути —
   `modules/school/Clubs` и `modules/content/Tutoring`. Namespaces `Clubs\`,
   `Tutoring\` и Composer-имена `edufy/clubs`, `edufy/tutoring` не меняются.
4. **D4 — данные.** Одна PostgreSQL 16, одна database, schema на owner.
   Межсхемных FK/VIEW/JOIN нет. Внутри schema FK допустимы между модулями
   с объявленным Composer require. K1/K2 сохраняются; K2 EXECUTE получают
   `school_runtime` и `government_runtime`, `academy_runtime` исчезает.
   Отдельная database на cell, schema на модуль и запрет FK внутри cell отложены
   до измеренной потребности и замены K1/K2. Таблицы `idt_*` Contingent остаются
   в school; таблицы Clubs сохраняют имена `org_club_*`.
5. **D5 — один источник контрактов.** `operations.json` + JSON Schema 2020-12 —
   источник. `php tools/bin/contracts export --write` генерирует OpenAPI 3.1
   (`contracts/<owner>/http/v1/openapi.generated.json`) и AsyncAPI 3.0
   (`contracts/<owner>/events/asyncapi.generated.json`); `--check` проверяется
   в CI. Timeout/idempotency отражаются расширениями `x-edufy-*`.
6. **D6 — события без версии в имени.** `name` =
   `<module_short>.<aggregate>.<past_participle>`, версия — целое поле `version`
   конверта E1 и `v<N>.schema.json`. Несовместимое изменение добавляет
   `v<N+1>.schema.json` рядом. `contracts/_shared/event.schema.json` не меняется.
7. **D7 — машинный каталог.** Ручной источник — `service.json` и существующие
   manifests; без `service.yaml`, `module.yaml` и `architecture/catalog`.
   Добавляются `architecture/schemas/{service,module,cutover,notification-categories,platform-settings-catalog,platform-lifecycle-catalog}.schema.json`,
   производные `architecture/generated/{dependencies.json,modules/<Module>.json}`
   и `tools/bin/context-pack`.
8. **D8 — пять chassis-пакетов.** `kernel`, `runtime`, `wire`, `outbox`, `testing`.
   Наблюдаемость — в `packages/runtime`; tenancy/авторизация — порты к будущим
   Tenant/AzGuard. Новые chassis-пакеты сейчас не создаются.
9. **D9 — pre-launch cutover.** Единственное разрешение на удаления/переносы
   контрактов — реестр, описанный в разделе Cutover; смена compat baseline
   не заменяет запись в реестре.
10. **D10 — внешние пакеты: швы и требования.** Billium, Vaulter, chatom,
    AzGuard, Tenant, Agent Tools не интегрируются в рамках этого перехода.
    Требования — `docs/03_Dev/integrations/<package>.requirements.md`.
    Billing/Files/Messenger внутри не перерабатываются, кроме сужения внешней
    поверхности commerce. Готовность интеграций определяется
    [документами integrations/](../integrations/README.md).
11. **D11 — проверка по риску.** Структурные гейты обязательны на каждом пункте;
    тесты идемпотентности команд, авторизации/scope новых query, settings, K1/K2,
    денег, outbox/inbox и crisis пишутся сразу. Каждая новая операция имеет
    producer-тест. Широкие suites выполняются в validation фазы. Тесты БД —
    через docker compose tools, `TEST_RUN_ID` и одноразовую `_test`-базу;
    dev-база и `.env` не используются.
12. **D13 — Notifications потребляет бизнес-события.** Получатели разрешаются
    через `school.audience.resolve`, `identity.guardianship.read`,
    `school.parent_visibility.check`. Producer-side intents с recipients
    отложены до отдельного плана после запуска.
13. **D14 — staff и student edge.** `admin` (kind `bff`, display_name `edge-staff`)
    и `student` (kind `bff`, display_name `edge-student`) — два BFF.
    Остальные BFF появятся при реальном клиенте с отдельным циклом
    релизов или отдельными security/latency требованиями.
14. **D15 — вывод миграционных ledger-ов из гейтов.** `tools/bin/contracts check`
    вместо ручной разметки `architecture/ledger/hybrid-progress.json → runtime_links`
    проверяет, что каждый `ports[]` операции указывает на существующие интерфейс
    и метод, а каждый `Infrastructure/Unavailable/*` адаптер указан в
    `ports[].unavailable_adapter` существующей операции.
    `hybrid-progress.json`, `code-links.json`, `data-links.json`,
    `closed-iteration-debt.json` из `architecture/ledger/` и неиспользуемые
    `architecture/manifests/{contracts,foundation-crosswalk,kernel,packages,requirement-transitions,baseline-findings}.json`
    переносятся в `architecture/archive/2026-10-a-wave/`.
    `test-migration.json`, `table-ownership-baseline.json`, `data-ownership.json`,
    `modules.json`, `profiles.json`, `capabilities.json` остаются.
15. **D16 — Files capability tickets отложены.** Протокол описывается в
    `docs/03_Dev/integrations/vaulter.requirements.md` и реализуется вместе с
    Vaulter; K2 и visibility callbacks сохраняются. Ticket не заменяет
    атомарность K2.

Нормативные правила взаимодействия: не более двух последовательных owner-hop
на пользовательский запрос, без A→B→A; HTTP и внешние вызовы запрещены в
DB-транзакции и под SQL-lock. Записывающие команды идемпотентны по `operation_id`;
timeout/lost reply означает `unknown`, без автоматического повтора. События —
transactional outbox, at-least-once и inbox-дедупликация, порядок только по ключу
агрегата. AI создаёт proposal, доменный факт пишет владелец после повторной
авторизации; Moderation решает санкцию, владелец capability применяет её по событию.

## Отклонения от audits/arch.md

| Раздел audits/arch.md | Решение | Правило в Edufy |
|---|---|---|
| Уровни domain/bounded context/module/application/service cell/process role | Принято | Термины в глоссарии; service cell = единица развёртывания = `apps/<id>` |
| 21 bounded context | Принято | 21 модуль; skeleton-статус отмечается (Tutoring, Library) |
| 12 service cells | Принято по составу | academy→school, learning→content; технические id сохраняются, имена аудита → `display_name` |
| Имена platform-control, school-core, trust-safety, content-learning, public-showcase | Отклонено как id | Дефис недопустим в service id, schema, ролях, producer |
| Edge-слой из 5–6 BFF | Частично реализован | `admin` и `student` (bff); остальные BFF по триггеру |
| Дерево `modules/academy/Clubs`, `modules/learning/Tutoring` | Отклонено | Каталог = владелец: `modules/school/Clubs`, `modules/content/Tutoring` |
| Logical DB на cell, запрет FK через границу модуля | Отложено/отклонено | Одна DB, schema на owner, K1/K2, FK внутри schema по объявленным зависимостям |
| OpenAPI/AsyncAPI как источник | Изменено | `operations.json` + JSON Schema 2020-12 — источник; OpenAPI 3.1/AsyncAPI 3.0 генерируются |
| Суффикс `.v1` в именах событий | Отклонено | `name` без версии + `version`, как в конверте самого аудита |
| Chassis из 10 пакетов | Отклонено | `kernel`, `runtime`, `wire`, `outbox`, `testing`; Tenant/AzGuard — внешние пакеты |
| `service.yaml`/`module.yaml`, `architecture/catalog` | Изменено | Расширенный `service.json`, JSON Schemas, генерируемые `architecture/generated/*` |
| Domain без Laravel/Eloquent | Изменено | Для нового кода, без массового переноса существующих моделей |
| Двоевластие school membership | Уточнено | Contingent `idt_*` уже в School; удаляются фасад Identity и маршрутизация через него |
| Settings snapshots | Принято с исправлением | Существующий `packages/outbox/src/PolicySnapshot.php`: покрытие ключей, ревизия, монотонность; `platform.settings.snapshot_changed` |
| Runtime-регистрации | Принято | Категории уведомлений, настройки, lifecycle — каталоги-данные и `*:catalog:sync` в release job |
| Укрупнение remote API | Принято | API по сценарию потребителя, а не зеркало PHP-порта |
| Capability tickets Files | Отложено | Требования Vaulter; K2 сохраняется |
| Government на projections | Принято | `analytics.school_facts.published` и локальные входы; `school.facts.read` только для rebuild |
| Ключевые процессы (8 контуров) | Принято | `CONTOUR-0N_*`, component/application-тесты; системный compose-прогон отложен |
| Наблюдаемость/надёжность | Минимум | Readiness, JSON-логи с correlation/redaction, метрики outbox; OTel/SLO/дашборды отложены |
| Supply chain | Минимум | Actions по full SHA, composer audit, secret scan, dependency review; подпись/provenance/admission отложены |
| Университеты, регионы | Non-goal | UUID, отсутствие hardcoded endpoints уже выполнены |

## Cutover

Реестр — `contracts/_cutover/adr-007.json`, схема —
`architecture/schemas/cutover.schema.json`. Это одноразовый **pre-launch**
переход: внешних потребителей и production-сообщений нет.

Удаление draft и active операций, перенос/удаление событий и удаление владельцев
academy/learning допускаются `contracts compat` только при записи в реестре.
Удаление или перенос любой операции/события фиксируется в том же коммите, что
и фактическое изменение. Запись без реального удаления — ошибка `contracts check`.
Нельзя обойти совместимость сменой baseline или оставить старый путь после
привязки и проверки нового. Этот ADR фиксирует правило; сами переносы, удаления
и реестр вводятся отдельными изменениями реализации.

## Рассмотренные варианты

| Вариант | Итог и основание |
|---|---|
| Полная пересборка в staging-каталоге | Отклонена: около 70% структуры уже подходит; Astra оценивает пересборку в 400–800 ч против 140–260 ч гибрида, Grok — более 1000 агенто-часов |
| Оставить 15 приложений, Clubs переносить позже | Отклонён: 13 school-операций нужны только Clubs и становятся локальными; skeleton learning не даёт самостоятельного продукта |
| Принять имена аудита как service id | Отклонён: дефисы ломают ограничения id/schema/ролей/producer; `display_name` передаёт имя без смены протокола |
| Немедленно создать 5–6 BFF и отдельные database | Отложен: нет самостоятельных клиентов и измеренного конфликта ресурсов; database требуют замены K1/K2 |
| Ручные OpenAPI/AsyncAPI, YAML manifests и новый каталог | Отклонён: дублируют действующие источники и гейты; производные материалы генерируются |
| Укрупнить только уже привязанные remote API | Отклонён: около половины зеркал ещё не привязано; укрупнение до привязки дешевле. Ориентир каталога — 223→86 операций, files/content/public не перерабатываются |
| Десять chassis-пакетов и собственные интеграции | Отклонён: дублирование пяти пакетов и конкуренция с будущими внешними пакетами владельца |
| Сразу перенести 44 notification-маппинга в producers | Отложен: отдельная крупная работа без влияния на корректность до запуска |

## Последствия

- 21 bounded context сохраняет модель и namespace; 14 приложений задают
  эксплуатационные границы. Состав образа по-прежнему определяется Composer
  и `modules/<service>`, а не runtime guard.
- Удалённые API укрупняются, каталоги заменяют runtime-регистрации,
  Government читает локальные проекции; скрытые sync-зависимости уменьшаются.
- K1/K2 и общая PostgreSQL остаются явным ограничением независимости данных.
  Exactly-once и полная независимость database не заявляются.
- Deptrac работает как ratchet без роста baseline. Существующие Eloquent-модели
  в Domain допустимы; массовая перестройка слоёв не является частью решения.
- Pre-launch исключения совместимости проверяемы через реестр; отсутствие
  внешних consumers не разрешает удалять контракты без записи.
- Внешние интеграции, production-наблюдаемость, supply chain усиления и
  выделение новых сервисов имеют явные триггеры в целевом документе.

## Наблюдаемая приёмка

Архитектурный оценщик — [`php tools/tests/target-architecture.php`](../../../tools/tests/target-architecture.php):
секции проверяются по мере реализации; отсутствие PASS будущей секции не означает,
что документ уже реализован. Структурный гейт — `tools/bin/gate main`;
точечная проверка реализованной секции —
`php tools/tests/target-architecture.php --section=<id>`.

Наблюдаемые результаты перехода: 14 приложений с составом из таблицы; Clubs и
Tutoring только у новых владельцев; K2 grants только для school/government;
валидный cutover-реестр без фиктивных записей; воспроизводимые generated-контракты
и каталог; отсутствие HTTP внутри транзакций; доказанные опасные зоны и восемь
контуров на уровне component/application. Production load, restore, SLO и системный
multi-service compose-прогон требуют отдельных доказательств при своих триггерах.

## Реализация

Числа сняты с дерева; состав приложений и операций синхронизирован 2026-11-08.

| Объект | Число | Где смотреть |
|---|---:|---|
| Приложения | 14 | каталоги `apps/*`, включая `apps/student` (`edge-student`) |
| Модули | 21 | каталоги `modules/*/*` |
| Операции | 103 | поле `id` в `contracts/*/http/v1/operations.json`, включая `content.passages.read` |
| События | 54 | каталоги `contracts/*/events/<name>` |
| Записи cutover | 173 | `contracts/_cutover/adr-007.json`: 168 `operations` и 5 `events` |

`content.passages.read` — 103-я HTTP-операция, query владельца `content` для
чтения фрагментов материалов через порт AiCore; student BFF не становится владельцем контракта.

У трёх событий рядом лежат `v1.schema.json` и `v2.schema.json`
(`moderation.appeal.resolved`, `moderation.sanction.issued`,
`platform.settings.snapshot_changed`) — всего 57 файлов схем. В реестре отдельно
перечислены снятые владельцы `academy` и `learning` (`owners_removed`).

`commerce.credit_gate.reserve` и `commerce.credit_gate.release` в живом каталоге
операций отсутствуют. Обе записи cutover заменяют их на
`commerce.reservations.reserve` и `commerce.reservations.release`.

В записи реализации 2026-10-28 все 17 секций оценщика
(`selftest`, `foundation-docs`, `transition-tools`, `cells`, `school-core`,
`school-clubs-showcase`, `identity`, `settings`, `platform-registries`,
`notifications`, `moderation`, `ai`, `commerce`, `government`, `contours`,
`ops-supply-chain`, `passports`) проходили. Паспорта (`modules/*/*/CONTEXT.md`)
и артефакты восьми контуров реализованы; структурная проверка не доказывает runtime/release
приёмку. На 2026-10-30 полный gate и GitHub CI не подтверждены, gate 19 прерван
на `suites-ai`; итоговая приёмка архитектурного baseline остаётся открытой.
