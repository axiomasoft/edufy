# Edufy — Гайдлайны для AI-агентов

## 1. Дисциплина, область правок и безопасность

- Отвечай кратко на русском, опираясь только на проверенные факты из кода, контрактов и фактических прогонов.
- **S00 (Scope & Evidence)**: перед правками сверяйся с [plans/ACTIVE.md](../../plans/ACTIVE.md) и [plan/EXECUTION.md](../../plan/EXECUTION.md). Фиксируй конкретные команды и коды выхода; никогда не заявляй, что проверка прошла, не запустив её на текущем дереве.
- **Неприкосновенные деревья**: никогда не коммить, не откатывай и не перезаписывай `.private/` и несвязанные пользовательские изменения.
- **Безопасность БД и тестов (S18)**: не запускай `migrate:fresh` на dev/shared БД, не ослабляй проверки, не добавляй `markTestSkipped`, не оставляй упавшие или пропущенные тесты.
- **Уборка временных ресурсов**: удаляй созданные задачей контейнеры, сети и тестовые БД (`tools/bin/test-reaper --older-than=120m`, `tools/bin/prune-local-state`) даже после неуспешных запусков. Логи живых сьютов храни в `storage/hybrid/`.

## 2. Архитектура сервисного монорепозитория

- **Apps-per-service (ADR-006/007/008)**:
  - 14 Laravel-приложений в `apps/<service>/`: 12 owner-сервисов с собственной PostgreSQL-схемой и 2 schema-less BFF (`admin`, `student`).
  - 21 доменный модуль в `modules/<service>/<Module>/`.
  - Контракты в `contracts/<owner>/` (OpenAPI 3.1 / AsyncAPI 3.0).
  - Нейтральное шасси в `packages/{kernel,sdk,wire,outbox,runtime,testing}/`.
- **Границы модулей (NamingLint N4 & Deptrac)**:
  - В `modules/<service>/<Module>/src/` разрешены только каталоги `Domain`, `Application`, `Infrastructure`, `Presentation`, `Contracts` плюс `<Module>ServiceProvider.php` и опционально `<Module>ModuleManifest.php`. Не создавай корневые `src/DTO/` или `src/Enums/`.
  - Направление слоёв (`tools/deptrac/layers.yaml`): `Domain` → `[Contracts]`; `Contracts` → `[Domain]`; `Application` → `[Domain, Contracts]`; `Infrastructure`/`Presentation` могут зависеть от внутренних слоёв и `ExternalBusinessPackages`.
  - Между модулями одного сервиса (`tools/deptrac/modules-*.yaml`) разрешены импорты только из `<Peer>\Contracts\*`. Кросс-сервисные PHP-импорты запрещены (`tools/bin/isolation`).
- **Нейтральность шасси (S17)**: в `packages/*/src/` запрещены продуктовые литералы и доменные зависимости; предикаты области видимости параметризуются.
- **Миграции (S21)**: `packman.schema.auto_load_migrations === false`; vendor-миграции не загружаются автоматически — все изменения схемы владеющий сервис оформляет собственными миграциями и регистрирует в `architecture/manifests/data-ownership.json`.

## 3. Инженерные инварианты (S01–S16)

- **Wire, идемпотентность и внешние эффекты (S01–S06)**:
  - S01: неблокирующие транзакционные блокировки и replay fences на Wire.
  - S02: каноникализация подписанного JSON по RFC 8785 (JCS), отказ на дубликатах ключей; не использовать не-backed `UnitEnum` в JCS.
  - S03: монотонные дедлайны и обязательное потребление `#[\NoDiscard]` возвращаемых значений.
  - S04: никакой внешний I/O (HTTP, S3, Wire) внутри транзакций БД.
  - S05: сохраняй намерение (intent) до удалённого эффекта и сверяй результат по operation ID.
  - S06: ограждай (fence) воркеры outbox и сохраняй неопределённые исходы для сверки.
- **PostgreSQL 19 и изоляция арендаторов (S07–S09)**:
  - S07: PostgreSQL 19, фиксированные роли (`_owner`, `_migrator`, `_maintenance`, `_runtime`), закреплённый `search_path` у `SECURITY DEFINER`.
  - S08: проверяй привязку арендатора, выставляй локальные GUC (`SET LOCAL`) и соблюдай InitPlan RLS.
  - S09: запрещены сессионные advisory locks и zero-seed хеши.
- **Контейнеры, безопасность и доказательства (S10–S16)**:
  - S10: неизменяемые least-privilege контейнеры в 4-Net Zero-Trust (`tools/bin/prod-doctor --strict-compose`).
  - S11: fail-closed при проверке identity proof и рекурсивная проекция полей границы (недоверенные DTO не несут `actor_id`, `school_id`, `tenant_id`, `permissions`).
  - S12: retention/custody/PITR hold блокирует удаление данных до явного разрешения.
  - S13: все проверки gate и сравнение с одобренными N-1 контрактами (`contracts compat`, `oasdiff`).
  - S14: 9 AST-коллекторов и свежие полные факты по каждой ячейке.
  - S15: владение определяется из манифестов (`service.json`, `data-ownership.json`, `private-packages.json`).
  - S16: проверка OCI-аттестаций и криптографическая привязка live-доказательств.

## 4. Типизация (PHP 8.6, Enums, DTO)

- В каждом PHP-файле обязателен `declare(strict_types=1);`.
- **DTO и Value Objects**: `final readonly class` с типизированными promoted-свойствами и валидацией инвариантов в конструкторе. Размещай в `Domain/ValueObjects/`, `Contracts/` или каталоге фичи внутри `Application/`.
- **Enums**: используй `string`-backed `enum` (PascalCase кейсы, `snake_case` значения); `int`-backed — только для упорядоченных шкал. Размещай в `Domain/Enums/`, `Contracts/` или consumer-портах `Application/Ports/<Owner>/`. Дублируй константные значения синхронно со схемой владельца.
- **PHP 8.6 и деньги**: типизируй константы класса (`const string`, `const array`), используй `readonly class` для неизменяемых носителей данных, добавляй `#[\NoDiscard]` на чистые доменные калькуляторы, Value Objects и решения политик. Для денег, цен, тарифов и квот запрещён `float` — используй только `int` minor units или точную десятичную строку.
- **Границы сериализации**: маппинг DTO/Enum ↔ `array` выполняй на границах `Presentation/Internal/*` и `Infrastructure/Clients/*` (Wire N/N-1), а также у шва `StateMachinePort`.

## 5. Тестирование (Pest 5.5 + PG 19)

- Используй PHP `8.6`, PostgreSQL `19` и **Pest 5.5** (`describe()`, `it()`, `expect()`, datasets).
- Основные команды:
  - `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]`
  - `tools/bin/suite --batch <tuples.json>`
  - `php tools/bin/test module <Module> --suite <unit|application|integration>`
  - `make test-tools && make test-docker`
- Все БД-тесты изолируются через `TestResourceGuard` (одноразовая БД с маркером `edufy-test-run:<id>` и локальное хранилище запуска). `TestDatabaseBaseline` / `RefreshTestDatabase` / `CommittedDatabase` восстанавливают мигрированный снимок через `TRUNCATE + COPY + setval` вместо повторного `migrate:fresh`.
- Для параллельных запусков Pest `--parallel` каждый воркер использует изолированную БД `edufy_<id>_w<token>_test` (`TokenDatabase`). В CI всегда передаётся `--no-tia`.
- Не переименовывай существующие `*Test.php` в модулях без обновления `architecture/ledger/test-migration.json` (`php tools/bin/test ledger` обязан показывать `violations 0`).
- Laravel Artisan-команды запускай из каталога нужного сервиса (`apps/<service>/artisan`), а не из корня.

## 6. Команды, манифесты и CI

- Генерация/проверка сервисов: `tools/bin/new-service --all --force`, `tools/bin/new-service --check`.
- Приватные пакеты: `php tools/bin/fetch-private --check` (включая единые версии в `apps/*/composer.lock` по W7).
- Структурные проверки: `php tools/bin/sync-cells --check`, `php tools/bin/workspace check`, `php tools/bin/contracts check`, `php tools/bin/contracts export --check`, `php tools/bin/naming-lint --strict`, `php tools/bin/docs-check`.
- Архитектура и статика: `make deptrac`, `make phpstan-l9`, `tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan.neon`, `make arch-check`, `tools/bin/isolation <service>`.
- Пре-пуш и CI: `tools/bin/gate` (локально) и единственный required check **CI gate** в `.github/workflows/tests.yml` (подробнее в [docs/development/ci.md](../../docs/development/ci.md)).
