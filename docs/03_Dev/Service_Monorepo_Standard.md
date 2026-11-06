---
parent: "[[Edufy]]"
type: standard
tags: [architecture, monorepo, services, laravel, composer, standard]
created: 2026-10-09
decision: ADR-006
---

# Стандарт: независимые сервисы в одном репозитории (Laravel/PHP)

Переиспользуемый шаблон для Edufy и следующих проектов. Решение и его
основания — [ADR-006](ADR/ADR-006_apps_per_service_monorepo.md). Пример
значений ниже взят из Edufy; для другого проекта меняются только имена.

## 1. Термины

| Термин | Значение | Пример |
|---|---|---|
| Domain | Крупная предметная область | School, Commerce, Community |
| Bounded context | Граница одной модели и терминологии; устойчива при изменении состава cells | Academic Journal |
| Service cell (сервисная ячейка) | Один или несколько модулей, собираемых и развёртываемых вместе; единица релиза, представленная одним `apps/<id>` | `school`, display_name `school-core` |
| Сервис | В этом стандарте — service cell; owner владеет данными и правами БД, BFF не имеет бизнес-схемы | `government` |
| Приложение | Каталог `apps/<service>` — тонкий composition root сервиса | `apps/government` |
| Модуль | Кодовая реализация bounded context; единица ответственности разработчика/агента, Composer-пакет | `modules/school/Journal` |
| Process role (роль процесса) | Способ запуска приложения из того же образа; не отдельная cell или владелец | http, worker, scheduler, realtime, console |
| Chassis | Технические пакеты без бизнес-правил, общие для всех сервисов | `packages/kernel` |
| Контракт | Схема межсервисной операции/события; данные, не код | `contracts/school/http/v1/` |
| BFF | Сервис без собственной бизнес-схемы, вызывающий API владельцев | `apps/admin` |
| Экземпляр | Страна, школа, кружок — данные, не сервис и не каталог | — |

В Edufy состав cells принят в [ADR-007](ADR/ADR-007_service_cells_target_architecture.md):
12 owner-cells и один admin BFF, всего 13 приложений. Технический service id
сохраняется; имя аудита хранится в `service.json.display_name`. Миграция — console
job с migrator-ролью БД. Module, application, service cell и process role не
взаимозаменяемы. Полная цель — [20_TARGET_ARCHITECTURE.md](design/20_TARGET_ARCHITECTURE.md).

## 2. Структура репозитория

```text
apps/<service>/               тонкое Laravel-приложение сервиса (без бизнес-кода)
  composer.json composer.lock собственный граф зависимостей
  artisan service.json        manifest состава/процессов/контрактов
  bootstrap/app.php           3–10 строк через packages/runtime
  bootstrap/providers.php     явный список providers модулей и пакетов
  config/                     только отличия сервиса; секреты — env
  public/index.php            только у сервисов с HTTP
  tests/Boot tests/Component  проверки целого сервиса
modules/<service>/<Module>/   доменный модуль; ровно один владелец = родительский каталог
  composer.json CONTEXT.md    имя edufy/<module-kebab>, extra.edufy.service
  src/{Domain,Application,Infrastructure,Presentation,Contracts,Policies}
  src/<Module>ServiceProvider.php
  database/migrations         объекты только schema своего сервиса
  routes/ resources/ config/
  tests/{Unit,Application,Integration}
packages/<name>/              chassis: kernel, runtime, testing, wire, outbox
contracts/<producer>/         http/vN/*.schema.json, http/vN/operations.json,
                              events/<name>/vN.schema.json; _shared/ — envelope/errors
architecture/                 data ownership, ledger ссылок, генерируемые сводки
docker/                       базовый образ, app.Dockerfile, compose (dev/system)
tests/System/                 сквозные проверки нескольких сервисов (compose)
tools/                        отдельный composer-проект QA + tools/bin/*
docs/ plans/ audits/
```

Корень репозитория — workspace, а не приложение: в нём нет `app/`,
`bootstrap/`, `routes/` и общего `vendor/` продукта.

Для BFF с локальной presentation-логикой `service.json.app_providers` явно перечисляет
`App\…ServiceProvider`. Штатный `new-service` генерирует production PSR-4 `App\` → `src/`
и provider list; бизнес-модули/модели остаются у owners. Owning boot/component и isolation
включают эту presentation-логику. Schema-less component может объявить companion owner
fixtures в `tests/owner-boundaries.json`; SQL самого BFF при этом остаётся disabled.

## 3. Правила зависимостей

| Кто | Может требовать | Не может |
|---|---|---|
| `apps/<s>` | все модули `modules/<s>/*`, `packages/*`, сторонние пакеты | модули других сервисов, другие apps |
| `modules/<s>/<M>` | модули `modules/<s>/*`, `packages/*`, сторонние пакеты | модули других сервисов, apps |
| `packages/*` | другие `packages/*`, сторонние пакеты | modules, apps, бизнес-термины |
| `contracts/*` | ничего (это данные) | PHP-код |
| `tests/System` | HTTP/SQL доступ к запущенным сервисам | autoload кода сервисов |

- Модуль принадлежит ровно одному сервису. Перенос модуля — `git mv` между
  каталогами сервисов и ADR, никогда не «подключение ещё в одно приложение».
- Одинаковое бизнес-правило не копируется: у него один владелец, остальные
  вызывают его API/событие. Совпадение формы DTO в разных consumer не дубликат.
- В `packages/*` нет `school`, `invoice`, `ministry` и других понятий домена.
  Признак ошибки — изменение chassis ради одного сервиса.
- Сторонние пакеты подключает каждый сервис сам; версии выровнены (см. §10).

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
    "edufy/kernel": "dev-main",
    "edufy/runtime": "dev-main",
    "edufy/government": "dev-main"
  },
  "require-dev": { "edufy/testing": "dev-main" },
  "repositories": [
    { "type": "path", "url": "../../packages/*", "options": { "reference": "config" } },
    { "type": "path", "url": "../../modules/government/*", "options": { "reference": "config" } }
  ],
  "extra": { "laravel": { "dont-discover": ["*"] } },
  "config": { "sort-packages": true, "optimize-autoloader": true }
}
```

Модуль — обычный пакет; `repositories` в нём не действуют, их задаёт приложение:

```json
{
  "name": "edufy/journal",
  "type": "library",
  "require": { "php": "~8.5.0", "laravel/framework": "^13.8",
               "edufy/kernel": "dev-main", "edufy/school-org": "dev-main" },
  "autoload": { "psr-4": { "Journal\\": "src/" } },
  "autoload-dev": { "psr-4": { "Journal\\Tests\\": "tests/" } },
  "extra": { "edufy": { "service": "school" } }
}
```

- Версия внутреннего пакета не должна зависеть от имени Git-ветки: задать её
  явно (`options.versions` path-репозитория или поле `version`), иначе lock
  меняется на каждой ветке. Выбранный способ проверить на реальном Composer.
- Локально path-пакеты симлинкуются (быстрая правка). В CI и Docker —
  `COMPOSER_MIRROR_PATH_REPOS=1` (не писать `"symlink": true` в repository —
  это перекрывает переменную).
- Lock не фиксирует содержимое path-пакетов. Идентичность релиза:
  `service + Git SHA + sha256(apps/<s>/composer.lock) + digest базы + digest образа`.
- Private пакеты — VCS/registry с точным commit либо закреплённый commit в
  tracked manifest и скрипт получения; никаких плавающих веток и путей вне репо.

## 5. `service.json`

Единственный ручной manifest состава сервиса; сводки в `architecture/`
генерируются из него и `composer.json` модулей (ручных копий нет).

```json
{
  "id": "government",
  "kind": "owner",
  "modules": ["Government"],
  "db": { "schema": "government", "sql_capabilities": [] },
  "processes": {
    "http": {},
    "worker": { "queues": ["government.reports", "government.projections"] },
    "scheduler": {},
    "console": {}
  },
  "provides": { "http": ["v1"], "events": ["government.jurisdiction_changed"] },
  "consumes": {
    "http": [{ "owner": "school", "version": "v1", "operations": ["aggregates.read"] }],
    "events": [{ "owner": "school", "name": "school.aggregate_published", "versions": [1] }]
  }
}
```

`kind`: `owner` или `bff`. `sql_capabilities` — только явные исключения
(в Edufy K1/K2). Процессы не перечисленные здесь не запускаются.

## 6. Приложение и процессы

```php
<?php // apps/government/bootstrap/app.php
return Edufy\Runtime\Service::configure(basePath: dirname(__DIR__), id: 'government')->create();
```

`packages/runtime` задаёт общие умолчания: health `/up`, JSON-ошибки,
`CapabilityUnavailable` → 503 с кодом, `withEvents(discover: false)`, общие
connection/logging/queue defaults. Сервис хранит в `config/` только отличия.

| Роль | Команда контейнера | Правило |
|---|---|---|
| http | FPM/nginx образа | только маршруты своих модулей |
| worker | `artisan queue:work --queue=<service.json>` | только свои очереди |
| scheduler | `artisan schedule:work` | одна активная реплика или lease; задачи идемпотентны |
| realtime | `artisan reverb:start` | только у объявившего сервиса |
| console | `artisan <command>`; migrate — release job | migrator credentials только здесь |

Кеши config/routes/events строятся **в контейнере сервиса** при старте из его
env; общих томов `bootstrap/cache` нет. Миграции при старте не выполняются.

## 7. Образ

```dockerfile
ARG BASE_IMAGE            # закреплён по digest
FROM ${BASE_IMAGE} AS build
ARG SERVICE
USER root
WORKDIR /repo
COPY packages/ packages/
COPY contracts/${SERVICE}/ contracts/${SERVICE}/
COPY modules/${SERVICE}/ modules/${SERVICE}/
COPY apps/${SERVICE}/ apps/${SERVICE}/
ENV COMPOSER_MIRROR_PATH_REPOS=1
RUN composer -d apps/${SERVICE} install --no-dev --no-scripts --prefer-dist \
      --classmap-authoritative --no-interaction \
 && php apps/${SERVICE}/artisan package:discover

FROM ${BASE_IMAGE} AS runtime
ARG SERVICE
COPY --from=build --chown=www-data:www-data /repo/apps/${SERVICE}/ /var/www/html/
COPY --from=build --chown=www-data:www-data /repo/contracts/${SERVICE}/ /var/www/html/contracts/
```

Чужие модули не копируются в build stage, поэтому их нет и в final stage.
`--classmap-authoritative` дополнительно запрещает поиск классов вне classmap.
Labels: Git SHA, service, lock hash, base digest. Секретов и `.env` в образе нет.

## 8. Данные

- Один кластер PostgreSQL допустим (schema-per-service). Изоляцию даёт не
  schema, а роли: runtime LOGIN сервиса не владеет таблицами, не имеет DDL,
  чужих SELECT/DML и членства в чужих ролях; migrator — отдельная роль.
- Нет межсервисных FK, view, JOIN. Ссылка на чужой объект — ID + проверка
  через API/событие владельца. Исключения (Edufy: K1, K2) — именованные
  SQL-функции владельца с EXECUTE для перечисленных ролей и тестами.
- Outbox/inbox/audit пишутся в schema владельца в одной транзакции с
  изменением. Технический транспорт — отдельная schema с узкими функциями.
- Cache/session/queue/scheduler-lock/temp — префикс или schema сервиса.
- Вынос сервиса в отдельный кластер возможен, когда нет SQL-исключений к
  нему; поэтому каждое исключение — долг, который фиксируется в ADR.

## 9. Взаимодействие

| Случай | Механизм |
|---|---|
| Модули одного сервиса | PHP-вызов через `Contracts/` модуля-поставщика |
| Нужен ответ владельца сейчас | Внутренний HTTP по `contracts/<owner>/http/vN` + adapter consumer |
| Свершившийся факт | Событие из outbox владельца, схема `contracts/<owner>/events` |
| Строгий инвариант в одной транзакции | Только задокументированная SQL-capability владельца |

Consumer-adapter живёт в модуле consumer (`Infrastructure/Clients/<Owner>/`),
endpoint/publisher — в модуле владельца (`Presentation/Internal/`). Общий HTTP
клиент/сервер middleware (аутентификация сервиса, idempotency, таймауты,
ошибки) — `packages/wire`. До реализации владельца consumer возвращает
`CapabilityUnavailable`, а не читает чужие таблицы.

Wire-схемы — [contracts/README.md](../../contracts/README.md); `service.json` `provides` = операции/события владельца, `consumes` ⊆ `provides`
владельцев; каждая межсервисная связь ledger размечена (`hybrid-progress.json` → `runtime_links.current`). Gate —
`php tools/bin/contracts check` и `doubles` (CI job `contracts`); неизвестная/неразмеченная связь — ошибка CI.

## 10. Проверки (обязательны в CI, без `continue-on-error`)

| Проверка | Что ловит |
|---|---|
| `tools/bin/workspace check` | нарушения §3, модуль у двух сервисов, устаревший lock, расхождение версий сторонних пакетов без исключения |
| PHPStan в контексте каждого `apps/<s>` | ссылку на класс чужого сервиса (он не загружается) и прочие ошибки |
| composer-dependency-analyser на модуль | использование необъявленного пакета (shadow dependency) |
| Deptrac | направление слоёв внутри модуля |
| Boot каждой роли из образа + снимок регистраций | потерянный/лишний provider, route, listener, schedule, morph, policy |
| Инвентаризация образа | пакет или файл другого сервиса в образе |
| Контрактные тесты N и N−1 | несовместимость wire-схем при раздельном релизе |
| Ресурсный guard тестов | dev DSN, чужой run, пустой discovery как «зелёный» |

Impact-выбор по путям: изменение `modules/<s>/**` или `apps/<s>/**` → сервис
`s`; `contracts/<o>/**` → владелец `o` и consumer из `service.json`;
`packages/**` → все сервисы; неизвестный путь → полный набор.

## 11. Тесты

| Уровень | Где | Состав | Доказывает |
|---|---|---|---|
| unit | `modules/<s>/<M>/tests/Unit` | без framework boot | доменные правила |
| application | `.../tests/Application` | Testbench: provider модуля + объявленные модули сервиса, PostgreSQL | use case модуля |
| integration | `.../tests/Integration` | все миграции сервиса, FK включены | инварианты между модулями сервиса |
| component | `apps/<s>/tests/Component` | целый сервис, роли БД, doubles других сервисов | поведение сервиса |
| boot | `apps/<s>/tests/Boot`, образ | каждая роль | состав и запуск |
| contract | producer + adapter consumer | схемы vN/vN−1 | совместимость |
| system | `tests/System` | реальные сервисы в compose | цепочки, отказы, нагрузка |

Doubles проверяются против схемы владельца. Skip/пустой набор — отдельный
статус, не PASS. Тестовые ресурсы уникальны на `TEST_RUN_ID`.

## 12. Задание агенту

```yaml
task:
  service: school
  module: Journal
  allowed_paths: [modules/school/Journal/**]
  may_touch_if_required: [contracts/school/**, apps/school/service.json]
  db_objects: [school.jrn_*]
  contracts_preserved: [school/http/v1, school.aggregate_published@1]
  checks: [tools/bin/test module Journal, tools/bin/isolation school]
  adr_required_if: [new cross-service call, new SQL capability, module move, chassis change]
```

Отчёт: изменённые границы/контракты/объекты БД/регистрации, совместимость
миграций, идемпотентность, tenant/security влияние, реально выполненные и
невыполненные проверки, откат.

Полный шаблон с реальными командами проверки и отката —
[Agent_Task_Envelope.md](Agent_Task_Envelope.md). Impact-выбор —
`tools/bin/impact <base> [<head>]`, совместимость схем — `tools/bin/contracts compat`.

## 13. Новый сервис или модуль

1. `tools/bin/new-service <id>` создаёт `apps/<id>` из шаблона, `service.json`,
   compose-профиль, schema/роли в provisioning; `tools/bin/new-module <service> <Name>`
   — пакет модуля с provider, тестами, CONTEXT.md.
2. Сервис без модулей запускается и проходит boot (health, пустые регистрации).
3. Межсервисная потребность сначала оформляется схемой в `contracts/<owner>`.

## 14. Когда развивать дальше

- Отдельная БД сервиса — при измеренном конфликте ресурсов/требовании
  изоляции и отсутствии SQL-capability к нему.
- Брокер сообщений — при измеренной нехватке PostgreSQL-транспорта или
  потребности в долговременном replay; outbox остаётся источником.
- Отдельный репозиторий — когда сервис ведёт отдельная команда с
  собственным циклом релизов; пакетная граница уже готова.

## 15. Запрещено

- Подключать модуль другого сервиса «временно», включать все providers ради
  boot, общий `vendor/` или общий том кешей для нескольких сервисов.
- Переносить бизнес-логику в `packages/*` или в «Platform», чтобы обойти границу.
- Читать/писать чужую schema, создавать широкие view, межсервисные FK.
- Объявлять skip/fake/пустой discovery успешной проверкой; ослаблять CI gate.
- Публиковать общий PHP-пакет бизнес-DTO для нескольких сервисов.
