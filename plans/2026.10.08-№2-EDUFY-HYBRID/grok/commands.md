# Команды и интерфейсы исполнения

Все команды — из Git root, в tooling-контейнере (P0) или на хосте с PHP 8.5.
Generated output — только в ignored каталогах. Таблица разделяет то, что
**существует в HEAD сейчас**, и интерфейсы, которые **создаёт итерация**.
Не объявляй создаваемую команду работающей до её реализации и negatives.

## Существует сейчас (до A2.5; legacy root)

```bash
git status --short --branch && git rev-parse HEAD
composer test                          # root suite; меняет только test DB через TestResourceGuard
MODULE=Journal php scripts/test-module.php   # legacy runner, заменяется в A4.1
php vendor/bin/deptrac analyse --fail-on-uncovered --no-cache
php vendor/bin/phpstan analyse --memory-limit=1G
php vendor/bin/pint --test
bash scripts/check-psr4-uniqueness.sh
docker compose -f docker/compose.tools.yaml run --rm tools ...   # tooling-контейнер (P0)
```

`scripts/hybrid/*`, `app/Runtime` preflight, `primary-launch.py`,
`artifacts.py`, `source-coverage.py`, `build-native-authority.py` — **legacy**
(ADR-006). Их не запускать как проверки новой схемы и не дорабатывать;
удаляются в A2.5.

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
| `tools/tests/module-independence.sh` (в compose `test`) | A4.2 | Journal ∥ Government, 2× Journal, trace, negatives |
| `php tools/bin/test contract <owner> [--previous]` | A5.1 | схемы vN/vN−1, doubles, provider/consumer |
| `php tools/bin/impact <base-sha>` | A5.2 | выбор jobs CI по путям |
| `php tools/bin/install` | A2.5/D4.1 | идемпотентная установка: migrate + reference data + bootstrap владельцев |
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

## Пример проверки образа (после A2.5)

```bash
php tools/bin/image build government
php tools/bin/image inventory government   # пакеты ⊆ разрешённых, нет чужих namespaces
php tools/bin/image run government --role http      # /up через FPM/nginx
php tools/bin/image run government --role worker    # queue:work --once --stop-when-empty
```

PostgreSQL target, очереди, кеши и storage задаются TestResourceGuard/
disposable launcher, не dev `.env`. Не копируй шаблоны в CI до реальной
реализации и negatives. Exact test IDs и counts — в `iteration.md`/`results/<ID>.json`.
