# Команды и интерфейсы исполнения

Все команды — из Git root, в tooling-контейнере (P0) или на хосте с PHP 8.5.
Generated output — только в ignored каталогах. Таблица разделяет то, что
**существует в HEAD сейчас**, и интерфейсы, которые **создаёт итерация**.
Не объявляй создаваемую команду работающей до её реализации и negatives.

## Историческое (до A2.5; legacy root) — НЕ ЗАПУСКАТЬ

Root-приложение, `composer test`, `scripts/test-module.php`, root `phpunit.xml`/`phpstan.neon`/`deptrac.yaml`,
`scripts/hybrid/*`, `primary-launch.py`, `artifacts.py`, `source-coverage.py`, `build-native-authority.py` удалены
или помечены LEGACY в A2.5 (ADR-006; review-A M4). Действующие команды — таблица ниже и `tools/bin/*`;
tooling-контейнер: `docker compose -f docker/compose.tools.yaml run --rm tools ...` (P0).

## Создаётся итерациями

| Команда | Итерация | Смысл |
|---|---|---|
| `php tools/bin/fetch-private [--check]` | P0 | клонирует private пакеты по commit из `architecture/manifests/private-packages.json` в `.private/` |
| `composer -d tools install` | P0 | QA-инструменты отдельного проекта |
| `php tools/bin/new-service <id>` / `new-module <service> <Name>` | A2.3 | scaffold по стандарту |
| `composer -d apps/<s> install` | A2.3 | граф зависимостей одного сервиса |
| `php tools/bin/workspace check` | A2.3 | правила зависимостей, locks, выравнивание версий |
| `php tools/bin/workspace manifest --write\|--check` | A2.3 | генерируемые `profiles.json`/`modules.json` |
| `php tools/bin/isolation <s> [--registrations]` | A2.3 | PHPStan в контексте приложения, dependency-analyser, снимок регистраций |
| `php tools/bin/image build\|inventory\|run <s> [--role r]` | A2.3/A2.5 | образ, состав, запуск роли |
| `php apps/<s>/artisan migrate` (migrator env) | A3.1 | миграции только своей schema |
| `php tools/bin/db provision\|matrix` | A3.1/A3.2 | disposable PostgreSQL, роли, матрица grants |
| `TEST_RUN_ID=<id> php tools/bin/test module <Module> --suite unit\|application\|integration` | A4.1 | тесты модуля в контексте его сервиса |
| `TEST_RUN_ID=<id> php tools/bin/test service <s> --suite boot\|component` | A4.1 | тесты сервиса |
| `TEST_RUN_ID=<id> php tools/bin/test package runtime\|testing --suite pgsql` | A-review-fix | DB-suite chassis-пакетов на run-owned БД (tenant guard/metadata cache, guarded ModuleTestCase) |
| `php tools/tests/container-sweep.php <s>` | A-review-fix | `make()` классов Application/Infrastructure/Presentation: OK или `CapabilityUnavailable`; known list пуст |
| `php tools/tests/ci-gate.php` | A-review-fix | агрегирующий required check (job `ci-gate`) |
| `tools/tests/module-independence.sh` (в compose `test`) | A4.2 | Journal ∥ Government, 2× Journal, trace, negatives |
| `php tools/bin/contracts check\|doubles` | A5.1 | схемы vN/vN−1, doubles, provider/consumer |
| `php tools/bin/impact <base> [<head>] [--files=-] [--full] [--github-output]` | A5.2 | изменённые пути → сервисы/модули; неизвестное → все; ошибка → exit 2 |
| `php tools/bin/contracts compat --base-dir=<N-1>` | A5.2 | N/N−1 совместимость схем и примеров |
| `bash tools/tests/service-suites.sh <service>` (в compose `test`) | A5.2 | boot + component + модули × 3 suite; skeleton/no-tests отдельно |
| `bash tools/tests/ci-negatives.sh` | A5.2 | намеренные поломки B1–B9 краснят gates |
| `php tools/bin/install` | A2.5/D4.1 | идемпотентная установка: migrate + reference data + bootstrap владельцев |
| `tools/bin/gate [<base>] [--suites\|--full] [--only=<s,..>] [--dry-run] [--keep-going]` | stability 2026-10-11, plan-audit 2026-10-14 | pre-push gate по impact: disk, workspace, locks, contracts, ledger, pint, deptrac/static-arch, negatives, isolation (re-mirrored vendor), опц. suites, db; docs-only — быстрый путь; таймаут шага; матрица — [plan-audit.md](plan-audit.md) |
| `php tools/bin/doctor disk\|prune [--dry-run] [--service-images] [--projects]` | stability 2026-10-11 | порог свободного места (`EDUFY_MIN_FREE_GB`, exit 75); удаление только Edufy-labelled Docker объектов |
| `docker compose -f tests/System/compose.yaml ...` | B/C/D | сквозные/fault/load проверки |

## Пример цикла работы над одним модулем (после A4.1)

```bash
export TEST_RUN_ID="grok-$(date -u +%Y%m%dT%H%M%SZ)-journal"
php tools/bin/workspace check
php tools/bin/isolation school
php tools/bin/test module Journal --suite unit
php tools/bin/test module Journal --suite application
php tools/bin/test module Journal --suite integration   # V3: схема school с FK
php tools/bin/test service school --suite component
```

## Wire-контракты (после A5.1)

```bash
php tools/bin/contracts check                       # схемы/примеры, provides/consumes, разметка ledger a5_1, Clients-вызовы
TEST_RUN_ID=<id> php tools/bin/contracts doubles    # все операции × 6 сценариев через WireClient → DoubleServer (php -S)
bash tools/tests/contracts-negatives.sh             # 11 negatives
(cd packages/wire && TEST_RUN_ID=<id> vendor/bin/phpunit)
php tools/bin/test module SchoolOrg --suite unit    # пилот consumer-adapter → government.territories.read
```

## Scoped CI локально (после A5.2)

Обычно не нужно: `tools/bin/gate` повторяет эти jobs (база — merge-base с upstream зеркала,
не `origin/main`). Ручные команды — для разбора одного красного шага.

```bash
php tools/bin/impact origin/main HEAD --out=storage/hybrid/ci/impact.json   # какие сервисы затронуты
mkdir -p storage/hybrid/ci/contracts-base && git archive <base> contracts | tar -x -C storage/hybrid/ci/contracts-base
php tools/bin/contracts compat --base-dir=storage/hybrid/ci/contracts-base/contracts
(cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml)  # ratchet: новые нарушения слоёв = fail
php tools/tests/static-arch/run.php                                          # перенесённые tests/Arch правила
tools/vendor/bin/pint --test                                                 # весь код (корневой pint.json)
bash tools/tests/service-suites.sh school                                    # в compose test с disposable PG
bash tools/tests/ci-negatives.sh
```

## Пример проверки образа (после A2.5)

```bash
php tools/bin/image build government
php tools/bin/image inventory government   # пакеты ⊆ разрешённых, нет чужих namespaces
# запуск ролей из образа: `tools/bin/image` не имеет команды run — роли стартуют `docker run` (http: /up 200 через
# nginx+php-fpm; worker: queue:work --once --stop-when-empty; scheduler: schedule:list; console: list), см. results/A2.5.json, A5.2.json
```

PostgreSQL target, очереди, кеши и storage задаются TestResourceGuard/
disposable launcher, не dev `.env`. Не копируй шаблоны в CI до реальной
реализации и negatives. Exact test IDs и counts — в `iteration.md`/`results/<ID>.json`.
