# Edufy: статический анализ стоимости test/gate harness

Дата: 2026-10-30. Область — только Edufy; Chatom/AgenTools и прочие upstream-проекты не меняются.
Метод: чтение shell/PHP/Compose и сохранённых отчётов. Тесты, gates, команды Docker,
профилирование работающих процессов и изменение harness **не выполнялись**.
Срез исходного приложения — `d430cf820c9c`; номера строк относятся к прочитанному дереву.

## Вывод

Накладные расходы не сводятся к «Docker каждый раз поднимается с нуля». Полный gate уже
переиспользует tools-container и PostgreSQL внутри одного запуска. Повторяющиеся узкие
`suite`/local calls устроены иначе. Подтверждены многократные проверки vendor/source bytes,
повторная подготовка fixture owners, отдельные базы и процессы для suites, overlap application
и integration. Их долю во времени текущего полного gate без новых измерений установить нельзя.

Приоритет: измеримый профиль → batching адресных запусков → сокращение дублированной подготовки
с сохранением freshness/isolation → только затем DB lifecycle/параллелизм, если профиль оправдает.

## Что действительно выполняет код

| Путь | Подтверждённая работа | Источник |
|:--|:--|:--|
| `suite service Module suite` | Берёт общий heavy lock, sync/check app и fixture owners, создаёт уникальный Compose project; DB кроме unit; на выходе down -v | `tools/bin/suite:35`, `:41`, `:48`, `:80`, `:90` |
| `test service [filter]` | Pint изменённых файлов, offline sync service + всех объявленных fixture owners; один PG project; новый test-container для каждого module/filter | `tools/bin/lib/test-local.php:17`, `:23`, `:42`, `:49`, `:58`, `:70` |
| `gate` static tools | Один долгоживущий tools-container, свежие команды через docker exec; fallback через compose run | `tools/bin/gate:111` |
| `gate` service suites | Одна PG инстанция на gate; последовательный service loop; отдельный test-container на service | `tools/bin/gate:478`, `:507` |
| Каждый service suite | Boot, component, container sweep, затем unit/application/integration всех модулей; отдельный TEST_RUN_ID на tuple | `tools/tests/service-suites.sh:19`, `:41`, `:44` |
| Модульный tuple | Vendor preflight, run storage, CREATE DATABASE/расширения для DB-suite, process harness, trace, DROP DATABASE/cleanup | `tools/bin/test:675`, `:683`, `:713`, `:719` |
| Component tuple | Fresh DB, provision, owner migrations; component advisory lock удерживается до завершения теста и cleanup | `tools/bin/test:1005`, `:1027`, `:1059`, `:1070` |
| Owner-boundary tuple | Preflight каждого выбранного owner, test-only cluster check, advisory lock, provision, migrations, canonical accounts/runtime apps | `tools/bin/test:793` |
| Filtered boundary | Сначала отдельный Pest/PHPUnit `--list-tests-xml`, затем выбранные fixtures и сам test process | `tools/bin/test:735`, `:745` |
| DB clean install | Все owner schemas; catalog/grants negatives; school reset; reset/remigrate каждого выбранного owner | `tools/tests/db-clean-install.sh:35`, `:45`, `:59`, `:79` |

Application discovery исключает Unit/Integration, integration исключает только Unit:
одни Feature cases выполняются в обоих режимах (`tools/bin/test:652`). Это **разные гарантии**:
application использует module dependency closure/narrowed providers, integration — весь service
(`:687`). Одинаковый файл или test name не доказывает взаимозаменяемость прогонов.

## Vendor, hashing и invalidation

1. `vendor-sync.php:17` проверяет marker hash composer.lock; отсутствие vendor/marker либо
   изменение lock возвращает install-needed. `:38` выполняет rsync path packages; изменение
   package composer.json требует install, изменение структуры — dump-autoload.
2. `suite:80` сериализует install/sync общим `.suite-install.lock`; затем `vendorCheck`
   использует `rsync -anc --delete` для checksum-проверки каждого path package
   (`tools/bin/lib/vendor-sync.php:94`, `:113`). Это ещё один обход после sync.
3. `testVendorSync` проверяет installed metadata против lock и package metadata. Для каждого
   mirrored package строит SHA256 source tree и vendor tree, копирует только различия
   (`tools/bin/lib/test-vendor.php:24`, `:46`, `:89`, `:184`). Нет timestamp/cross-checkout cache.
4. Этот preflight повторяется в каждом module/service PHP invocation и для fixture owners
   (`tools/bin/test:675`, `:799`, `:990`, `:1037`). Предшествующий shell sync не отключает его.
5. Offline dump-autoload вызывается только при структурных изменениях/pending marker;
   `--no-plugins --no-scripts`, network disabled (`test-vendor.php:100`, `:140`).
   Это уже полезная оптимизация; нельзя описывать каждый preflight как composer install.
6. Full gate действительно удаляет mirrored edufy/axiomasoft и устанавливает зависимости
   при первом setup app (`gate:465`). Следующие calls того же запуска могут использовать
   setup, только если совпадают source **и complete installed-tree** fingerprints (`:455`).
   Installed fingerprint читает весь vendor и bootstrap/cache (`:382`), source fingerprint
   включает path sources, app tree, service manifests и harness inputs (`:397`).
7. Повторные `install_app` происходят для isolation, каждой service/fixture-owner группы
   и DB clean install (`gate:475`, `:480`, `:518`). Уже есть reuse install, но полное hashing
   остаётся. `.edufy-lock.sha256` сам по себе не удостоверяет актуальность исходного PHP.
8. После тестов `inputDigest` снова SHA256-хэширует module/service/apps/packages inputs
   (`tools/bin/test:907`, `:935`). Integration включает все модули service; `packages` повторяется.
   Digest — часть provenance, удалять его ради скорости нельзя.

**Гипотеза, не измеренный вывод:** при коротких cases повторная проверка больших деревьев
может доминировать над assertions; warm filesystem cache меняет стоимость. Пока нет breakdown,
нельзя выбирать между hash/copy/Composer/container/migration как главным bottleneck.

## Что уже оптимизировано

- Docs-only fast path обходится без Docker; item-base/impact, --only и --suites-for ограничивают
  промежуточные проверки без подмены full acceptance (`gate:160`, `:193`, `:184`).
- Tools image собирается только при отсутствии; Compose pull_policy=never, Composer cache
  на bind mount; PostgreSQL data на tmpfs, без опубликованных портов
  (`gate:234`; `docker/compose.tools.yaml:25`, `:37`, `:111`).
- Gate tools reuse включён по умолчанию; одна PG обслуживает service suites и DB step.
  Второй `up --wait` перед DB не означает вторую инициализацию уже работающей инстанции.
- Full install reuse ограничен текущим invocation; запись удаляется перед mutation и при cleanup.
  Неуспешная/прерванная установка не создаёт reusable proof (`gate:452`, `:463`, `:127`).
- Unit suite не поднимает PostgreSQL (`suite:40`); real owner fixtures выбираются по фильтру,
  а не добавляются всегда (`test:708`). Отбор учитывает методы/datasets через настоящий framework.
- Module source sync переносит только отличающиеся bytes; package manifest drift не вызывает
  скрытого network install в test runner. Composer symlink, если корректен, уже обслуживается
  без копирования (`test-vendor.php:81`), но gate fresh mirror — отдельная гарантия.

## Locks, DB isolation и предел безопасного batching

Heavy lock использует `git-common-dir/edufy-heavy.lock`, наследуемый FD200 и проверку inode
(`tools/bin/lib/heavy-run.sh:3`). Gate и suite держат его на весь запуск. Ожидание этого lock
нельзя путать с выполнением тестов. По коду test-local не вызывает heavy_lock; это не основание
параллелить его с изменяющим shared vendor gate.

Каждый DB tuple имеет собственный database name/marker и storage lock (`test:175`, `:219`).
Это сохраняет isolation, но повторяет DB creation, migrations и cleanup. Сам PG уже общий.
Roles/login passwords глобальны для PostgreSQL cluster: owner fixtures генерируют пароли всех
roles и provision вызывается под `COMPONENT_LOCK` (`test:803`, `:806`). Lock owner fixtures
освобождается после setup (`:856`), component держит его и во время tests (`:1070`). Поэтому
простое распараллеливание DB tuples в одном cluster может менять credentials у работающих
соседей. Это статический риск будущего изменения, не утверждение о воспроизведённом сбое.

Допустимый первый batching: **один ограниченный запуск/Compose project, последовательные tuples,
свежие PHP child processes, отдельные run DB/storage и прежние selectors/results**. Это убирает
лишний startup на группе адресных запусков без объединения runtime apps. Warm database/template
reuse — отдельная более рискованная задача; нельзя сохранять чужие schema/grants/data/functions.

## Сохранившиеся сведения о времени

Ниже вычислена только разность сохранённых `trace.window` timestamps; это не новый benchmark.

| Исторический файл | Cases | Окно runner |
|:--|--:|--:|
| `audits/target-architecture/p410-wire-proof-20261028/proof.json` | 2 | 1.698 s |
| `audits/target-architecture/p411-facts-20261028/replay-result.json` | 24 | 4.158 s |
| `audits/target-architecture/p46-school-census-20261028/census-regression-tests.json` | 2 | 5.997 s |

`trace.revision=null`; выборки различаются, не сравнивать как speedup. Окно начинается внутри
PHP runner, до collectTrace; `finished` выставляется до inputDigest и cleanup (`test:935`).
Следовательно, оно **не покрывает** внешний Compose lifecycle, весь hashing/teardown и не
показывает раздельно setup/assertions. Raw gate19 отсутствует, `storage/hybrid/gate/` пуст.
Комментарии gate про «~5 s start vfs» (`:112`) и «~40 s per app» (`:317`) — исторические оценки
авторов, не измерения текущей машины. Текущий Docker storage driver этим анализом не установлен.

## Пакеты оптимизации: только проект, без запуска

| ID / порядок | Изменение в Edufy | Риск и обязательная валидация при последующем исполнении |
|:--|:--|:--|
| HP0 — сначала | Структурные spans: heavy/vendor/advisory wait, image/container/PG startup, sync/hash/install/autoload, discovery, provision/migrations, cases, trace и cleanup; pin HEAD/image/env/selectors | Низкий риск; часы monotonic, no secrets; сумма spans согласуется с внешним wall time, interrupted/failed записаны; selftest instrumentation |
| HP1 — после HP0 | Batch нескольких точных service/module/suite/filter tuples в одном run-owned project; переиспользовать tools/test container, но свежий PHP на tuple | Средний; equivalence selected cases/assertions/status, owner-only отдельно от owner-boundary; crash/interrupt cleanup, уникальные DB/storage, ambient env не наследуется между tenants |
| HP2 — после HP0 | Объединить дублированную подготовку vendor на уровне immutable run snapshot; один проверенный manifest обслуживает child invocations того же запуска | Средний/высокий; не вводить env-флаг «trust vendor». Source/vendor mutation, add/delete, manifest/lock/autoload change, missing package, symlink/hardlink, partial install должны invalidировать/отказывать; fresh full comparator остаётся |
| HP3 — после HP0/HP1 | Для узкого filter заранее определять нужный fixture-owner set и не sync всех owners service; batch однородных selectors без потери отдельных результатов | Средний; один framework selection oracle, methods/datasets/negative regex/no-tests fail-closed; сравнить owners/roles/schema/cases с текущим runner; общий service sweep сохраняет полный набор |
| HP4 — только если миграции доминируют | Run-local DB template/seed для эквивалентного owner/profile/migrations/grants набора, отдельный clone на tuple; cold lane остаётся | Высокий; доказать schema/function/trigger/RLS/K2/role/extension/catalog equality, isolation negatives, no inherited rows/connections; template invalidation по всем DDL/fixture inputs; clean-install не заменять template |
| HP5 — только после lock/resource evidence | Ограниченный параллелизм независимых workers с отдельными PG clusters и vendor snapshots либо доказанной role isolation | Высокий; измерить RAM/disk/IO/lock waits; исключить shared-password rotation и vendor mutation, abort cleanup, resource caps. Не убирать heavy lock первым шагом |

Приёмка ускорения: одинаковый кандидат и environment, cold/warm режимы названы явно,
одинаковый набор cases и критические isolation negatives; сравнение внешнего wall time и spans
нескольких сопоставимых запусков. Любой процент ускорения появляется только после измерений.
Кэшируется подготовка, **не успешный verdict** изменённого поведения. Runtime tests для этих
изменений нужны из-за влияния на достоверность проверок, но сейчас они не выполняются.

## Запрещённые shortcuts

- Удалить freshness/checksum/trace либо доверять только composer.lock/mtime/git HEAD при dirty tree.
- Обозначить --only/item/suites-for как полный gate; пропустить all-deferred/no-tests как PASS.
- Выкинуть application или integration только потому, что совпадают test names.
- Слить owner-only с companion-owner fixture DB или использовать общий application container с чужими providers.
- Отменить marker/dev-DSN/test-only-cluster guards, подключить dev DB, вынести PG roles в общий долгоживущий cluster без isolation.
- Убрать heavy/advisory/vendor locks и компенсировать flaky failures повторными прогонами.
- Считать существующий `--keep` безопасным warm DB reuse: createDatabase всё равно пересоздаёт помеченную БД;
  keep сохраняет диагностику, не подтверждает эквивалентность следующего запуска.

Организационно first action — HP0 design/измерительный план, затем HP1/HP3 по полученным данным.
HP2/HP4/HP5 выбираются только при доказанном выигрыше; изменения upstream-пакетов для этого не нужны.
