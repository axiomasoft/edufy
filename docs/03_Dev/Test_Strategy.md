---
parent: "[[Edufy]]"
type: spec
tags: [edufy, testing, quality]
created: 2026-06-10
updated: 2026-10-30
---

# Test Strategy — Edufy

Цель тестирования — доказать бизнес-результат при конкретной ревизии и
изолированном target. Нормативная единица учёта —
[SCENARIO_CATALOG.md](design/processes/SCENARIO_CATALOG.md): SC-ID связывает
требование, owner, тест или gap, команду и evidence. Матрица
`99_PROCESS_COVERAGE.md` описывает полноту **дизайна FSM** и не заменяет
runtime evidence. Недетерминированное качество AI измеряет `Eval_Design`;
здесь проверяется детерминированный код, включая harness с fake LLM/VLM/STT.

## Действующая политика выбора проверок — 2026-10-30

Для каждой правки сначала определить изменённое поведение, owning module/service и
затронутые consumers, затем выбрать минимальный набор, который проверяет этот риск.
Новый дефект, изменение входов или непокрытый сценарий расширяют проверку. Число файлов
и название этапа сами по себе не требуют повторять весь gate.

Один связный результат проверяйте одним заранее выбранным последовательным batch.
Сохраняйте прошедшие результаты, если проверенное поведение и его зависимости не изменились;
после исправления повторяйте затронутые и ранее упавшие сценарии. В ledger/отчёт записывайте
команду, ревизию или hash проверенного кандидата, окружение, счётчики, исключения и ссылку
на сохранённый raw/JUnit с hash. Полные логи не копируются в Git по умолчанию: храните их
в доступном run storage или другом предусмотренном хранилище на нужный срок. Если контракт
требует долговременный артефакт, используйте его установленное хранилище. Пустой, пропущенный
или недоступный результат не является PASS. Живой лог пишите вне синхронизируемого пакета.

| Уровень | Когда выбирать | Необходимый результат |
|:--|:--|:--|
| Документация | Проза, организация, ссылки без изменения исполняемого поведения | Проверка ссылок/структуры/JSON по затронутому формату; runtime tests не нужны |
| Локальное поведение | Расчёт, guard или действие одного модуля | Адресный unit либо application сценарий, включая изменённые отрицательные исходы |
| Граница владельца | Авторизация, persistence, consumer adapter, schema/event или внешнее действие | Проверка настоящей границы и текущих прав, контракта, commit/rollback/retry по риску; затронутые consumer scenarios |
| Интеграционный checkpoint | Готовая связная поставка, изменённая композиция или несколько owners | Service/boundary проверки и конкретный сквозной сценарий; применимые результаты локальных проверок сохраняются |
| Release/архитектурное closure | Кандидат на предусмотренную планом итоговую приёмку | Требуемые full gate, CI, clean DB, image/boot/release evidence по принятому scope; не на каждый пункт реализации |

Риск определяет уровень, а не наоборот: для изменения SQL-lock, PostgreSQL policy/grants,
tenant visibility, денежных reservation/capture/release, outbox/inbox, dedup и recovery
обязательны соответствующие проверки на настоящей изолированной PostgreSQL. Unit fake
не доказывает эти свойства. Для auth нужны allowed/denied/revoke cases на фактическом
entrypoint; для денег и внешних effects — unknown/lost reply и отсутствие второго эффекта;
для outbox — commit, повтор доставки и восстановление. Один подходящий тест может
покрывать несколько уровней; дублировать его формально во всех suites не требуется.

### Действующие команды

Основной host wrapper для одного module contour:

```bash
tools/bin/suite <service> <Module> <unit|application|integration> --filter=<regex>
```

`--filter` необязателен. `tools/bin/suite <service>` запускает все service contours,
поэтому для локальной правки предпочтителен явный module/suite. Wrapper готовит
текущие vendor mirrors и run-owned ресурсы; unit не поднимает PostgreSQL.

Для серии до 16 адресных module tuples доступен общий setup:

```bash
tools/bin/suite --batch /path/to/tuples.json
```

Файл — JSON-массив, например:

```json
[
  {"service":"commerce","module":"Billing","suite":"application","filter":"BillingReadWireTest"},
  {"service":"commerce","module":"Billing","suite":"integration","filter":"BillingReadWireTest"}
]
```

Все tuples проверяются до setup. Один run-owned Compose project/PG обслуживает последовательные
свежие PHP children; у каждого свой `TEST_RUN_ID`, DB и storage. Unit-only batch не поднимает PG.
Результаты: `storage/hybrid/suite/<run>/tuple-N.json` и `batch.json`. Только согласованный
`0:passed` с выполненными tests считается PASS; missing/skipped/no-tests/status mismatch дают
ненулевой общий exit. Ошибка tuple не скрывает результаты остальных; сигнал прекращает серию.
Cleanup failure также даёт ненулевой exit. Application/integration и owner-only/boundary остаются
разными tuples. Подготовка fixture vendors пока сохраняет прежний service union; выбранные owners
внутри child определяет штатный framework discovery, freshness проверяется заново на каждом tuple.

Внешняя подготовка `suite` использует общий строгий PHP sync, включая regular-file metadata;
прежний rsync checksum после него и свежая проверка каждого child сохранены. Это не vendor cache.
Ссылки вместо metadata/lock-файлов и отсутствие composer.lock приводят к отказу до install.

`suite` пишет monotonic start/end spans в `storage/hybrid/suite/<run>.timing.jsonl`.
`EDUFY_TIMING_FILE` может задать другой путь относительно корня репозитория. Spans вложены и
перекрываются: их нельзя складывать как полный wall. Непарный start означает incomplete.
Внешний wall измеряется вызывающей стороной; benchmark и raw samples доступны в
[отчёте реализации](../../audits/2026-10-30-validation-performance/implementation-results.md).
Там же — границы локального измеренного ускорения, без обещания ускорения CI.
Preflight сообщает images/vendor/lock metadata, UID и host write access до PG setup;
container write failures остаются отказом. `EDUFY_HEAVY_LOCK_TIMEOUT` задаёт ограничение ожидания
heavy/vendor lock в секундах (по умолчанию 60); отказ heavy admission — exit 75, чужой run сохраняется.

Каждый `suite` резервирует собственную Docker bridge сеть с явным свободным `/24`, поэтому
исчерпание стандартных address pools не требует удаления существующих сетей. Host нужны
Python 3.8+ и `ip` (iproute2); Compose — от 2.24.4. Pool по умолчанию `10.244.0.0/16` можно заменить
через `EDUFY_SUITE_NETWORK_POOL` (канонический RFC1918 IPv4 `/16`–`/24`). Перед выделением
проверяются Docker IPAM и все host IPv4 route tables, кроме default `/0` и эквивалентной пары
`0.0.0.0/1` + `128.0.0.0/1` с одинаковыми параметрами маршрутизации; недоступный inventory,
исчерпание pool и неизвестные ошибки приводят к отказу. Docker атомарно резервирует subnet;
конфликт выделения допускает до восьми попыток с новым inventory. Проверка не резервирует
адреса в отключённых VPN и не исключает последующее изменение host routes.
Как и при обычном default route, выбранная локальная `/24` имеет приоритет над VPN default
на время теста; для конкретных маршрутов VPN пересечение по-прежнему запрещено.

Сеть применяется одинаково к Composer, unit, PG и всем batch children. Receipt
`storage/hybrid/suite/<run>/network.json` сохраняет ID, случайный token и subnet. После обычного
завершения, ошибки или HUP/INT/TERM удаляются Compose project и только сеть с этим ID/token;
чужие сети не принимаются и не очищаются. Cleanup failure сохраняет отказ и receipt.
SIGKILL/отказ Docker может оставить собственные ресурсы: это требует проверки receipt,
а не глобального `network prune`. Ни `.env`, ни настройки Docker daemon не меняются.

Воспроизводимый audit benchmark: `benchmark.py <new-series> paired --batch-file <tuples.json> --rounds 3`
в `audits/2026-10-30-validation-performance/`. Пары выполняются AB/BA/AB, host caches не очищаются;
полный wall canonical команды и накладные расходы самого audit сохраняются отдельно.
`summarize.py --compare <series>:serial <series>:batch --out <new-report.json>` проверяет retained
canonical outputs без зависимости от ignored storage. V3 отклоняет incomplete trace, повторные
run resources, missing/failed/zero results и изменившиеся scoped inputs/image IDs/user.
Перезапись evidence запрещена. Исторические V2 samples остаются diagnostic-only.

Нижележащий runner работает в подготовленном tools environment с app vendor,
требуемыми расширениями и `TEST_RUN_ID`:

```bash
php tools/bin/test module <Module> --suite <unit|application|integration> --filter=<regex> --out=<result.json>
php tools/bin/test service <service> --suite <boot|component> --out=<result.json>
```

Module runner передаёт filter в PHPUnit/Pest. **Service boot/component runner filter
не применяет**: добавление `--filter` не сужает такой запуск, хотя общий parser принимает
параметр. Host shorthand `tools/bin/test <service> [filter]` — другой режим: integration
для всех modules service с этим filter, а не один module или boot/component.
Root `tests/` остаётся источником migration ledger; root `php artisan test`, старый
`make test-module` и Foundation scripts ниже не являются текущими входами.

### Selection до запуска и сохранение доказательств

До дорогого запуска проверить changed paths, базы сравнения и причины выбора services.
`tools/bin/impact <base> [<head>]` анализирует committed diff; `--files=<file>` принимает
явный список. Для промежуточного gate уже поддерживается immutable `--item-base=<SHA>`;
compat base сохраняется отдельно. Нельзя передвигать item base, скрывая непроверенную
часть задачи. Посторонний dirty/untracked diff также учитывается; его не отбрасывают молча.

Текущий impact выбирает service целиком для выполнения gate/CI. Для сравнения выбора доступен
консультативный shadow с reverse dependencies:

```bash
php tools/bin/impact <task-base-SHA> --shadow --scope=task
php tools/bin/impact <PR-base-SHA> <candidate-SHA> --shadow --scope=pr
php tools/bin/impact --shadow --scope=qualification
```

Task включает tracked/untracked worktree; PR читает обе immutable topology из Git. `shadow`
содержит changed paths, reasons/edges, modules/services/contours и ограничения. Используется union
baseline/candidate local dependencies, owner fixtures и contract/event consumers; removed edge
не теряет consumer. Unknown/shared/generated metadata и сомнительная topology расширяют scope.
Исключение native ledger append остаётся строго проверяемым через `--ledger-base`; вся architecture
не считается generated-safe. Существующие top-level outputs и gate/CI не сужаются: shadow пока
помогает исполнителю явно добавить нужные consumer scenarios. При неизвестной зависимости выбирается весь затронутый
consumer service, а для shared/topology/unknown изменения сохраняется широкий fallback.
Наличие `impact.modules` не означает, что gate уже запускает только эти modules.

Full/image/release и массовые service прогоны не выполняются после каждого мелкого
пункта. Их место — предусмотренный интеграционный/итоговый checkpoint; адресный PASS
не заменяет обязательную финальную проверку. Не повторять неизменённый зелёный набор
без нового изменения, дефекта или выявленного пробела. Не удалять required CI checks:
действующий `.github/workflows/tests.yml` и его `ci-gate` сохраняются. Локальный
`gate --full` покрывает вычисленный impact и не тождествен всем jobs CI.

Перед DB checks обязателен guard соответствующего runner: только PostgreSQL test cluster
и помеченные ресурсы запуска. Module/component используют `TestResourceGuard`, уникальный
`TEST_RUN_ID` и БД `edufy_<id>_test`; штатный final `db-clean-install.sh` использует собственные
guards/marker и БД `edufy_clean_<id>`. Различие имён не разрешает обход проверки target.
Dev/prod DB, `.env` и чужие run resources не используются. Параллельность допускается
только поддерживаемым harness с доказанной изоляцией; `--parallel` нельзя добавлять
как способ ускорения без проверки process-token/resources. Текущие ограничения
плана на выполнение тестов и длинных прогонов эта политика не отменяет.

Результат связывается с revision/входами, командой, сценарием, exit и доступным evidence.
`NOT_RUN`, `INTERRUPTED`, `UNKNOWN`, `skipped`, `no-tests`, `skeleton` и deferred
не являются PASS; exit 0 без выполненного требуемого сценария недостаточен.
Fake/contract double подтверждает только заявленный уровень: package, isolated consumer,
host E2E и live-provider evidence различаются. Наличие теста не означает его успешный запуск.

Разбор действующих selectors и дальнейшие изменения:
[аудит выбора и стоимости проверок](../../audits/2026-10-30-validation-performance/README.md),
[задание будущему исполнителю](../../audits/2026-10-30-validation-performance/IMPLEMENTATION-PROMPT.md),
[карта проверок программы](../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md).
Shadow selection и последовательный batch реализованы в этапе 1; CI adoption, vendor verdict cache,
DB templates и parallel отложены. Ниже сохранены полезные принципы SC/evidence и исторические измерения;
помеченные Foundation команды не применяются вместо текущего runner.

## 1. Историческое измеренное состояние Foundation P0 — 2026-09-23

Этот раздел сохраняет evidence прежнего root harness. Команды и описание CI относятся
к ревизии P0, не к текущему запуску apps-per-service.

- На ревизии P0 локальный PHP target был `make test-preflight`, затем `make test ARGS="..."`.
  `scripts/test-artisan.php` запускается в контейнере `app`; фактическая
  serial цель P0: `APP_ENV=testing`, PostgreSQL `edufy_test`, disk `testing`.
  Для read-only DDL диагностики тогда использовался `make test-artisan ARGS="migrate:status"`;
  эта цель входила через `scripts/run-test-artisan.php`.
  `--parallel` был закрыт до P2.1 resource-isolation evidence.
- P0 baseline: `phpunit.xml` регистрировал Unit, Feature и Arch: 356 файлов/1 633
  test IDs, а `tests/Architecture` был вне suite. P3.3 добавил Integration и
  зарегистрировал оба architecture-каталога; актуальный состав измеряет P4.3.
- P0.2: точечные Unit/Arch/Transfer/Identity файлы GREEN; transfer
  16 tests/63 assertions, exit 0. Полная Arch suite дважды RED, exit 2,
  из-за stale D246 path в `ClubVettingContractsTest.php`.
- CI на ревизии P0: GitHub Actions, матрица PHP 8.4/8.5, PostgreSQL pgvector. `Execute tests`
  blocking. Deptrac/PHPStan/Pint имели `continue-on-error: true`; P0.2 измерил
  соответственно exit 0/1 (37 `edufy.tableOwnership.dynamic`)/0. Поэтому
  диагностические шаги тогда были advisory. Это не текущая политика CI; см. §5.
- Время — только wall clock всей make-команды: transfer warm 14.783 s,
  Identity warm 30.946 s, Arch suite warm 36.357 s. Boot/schema/fixture/test
  пока не разложены; эти числа не являются бюджетом или SLA.

## 2. Уровень проверки выбирается по риску

| Уровень | Что доказывает | Типовой выбор |
|:--|:--|:--|
| Unit | Чистые расчёты, guards, форматы и отказы без инфраструктуры | term mark, consent predicate, permission catalog |
| Feature/integration на изолированной БД | Реальные миграции, policy, членство, transaction/rollback, outbox запись | transfer A/B/C, юрисдикция и отзыв, append-only consent |
| Provider/consumer contract | Реальный binding и эффект через owning module/package adapter | Contingent→Clubs/Social/Analytics, Messenger→Chatom, Files→будущий Vaulter |
| E2E/операционный прогон | Маршрут пользователя, multi-process commit, relay/queue и наблюдаемое состояние после доставки | school onboarding, transfer notification, fault/retry |

Unit/integration/E2E **70/20/10** и прежние процентные coverage цели
(domain 90%, application 80%, adapters 60%, UI 40%) — исторические
гипотезы, не действующие gates. В Foundation измерения состава/длительности
относились к P3.3, связь SC-ID — к P5, выбор порогов — к P7 после
coverage/mutation baseline и проверки полезности; эти номера не задают текущую очередь.

## 3. Evidence и статусы SC-ID

Допустимые статусы: `ambiguous requirement`, `not implemented`,
`implemented without evidence`, `test exists not run`, `verified at
revision`, `failing check`, `deferred with reason/return condition`.
`verified at revision` требует точную команду, revision, дату, exit code и
assertion конкретного результата. Test file, design-covered FSM или
`Queue::fake()` не дают этого статуса сами. `failing check` содержит
воспроизводимый ненулевой exit и адрес исправления. Отложенный кейс
содержит причину, owner и условие возврата. При изменении поведения,
теста или среды runtime evidence обновляется, а не наследуется молча.

Тестовое имя привязывается только к фактически проверяемому assertion.
Например, `TransferProcessTest.php` проверяет A/B/C memberships и запись
outbox, но не доказывает судьбу согласий, оценок, школьных секций,
person/B2C данных или доставку consumer. В историческом Foundation P3.1
относился к выборочному заполнению матрицы, P3.2 — commit/relay/retry,
P5 — расширению каталога; текущую очередь задаёт `plans/ACTIVE.md`.

## 4. Моки, данные и безопасность запуска

PostgreSQL и очереди для transactional/consumer утверждений — реальные в
изолированном тестовом target; внешние AI/payment/SMS API — fake/sandbox с
записанными ответами, timeout и ошибками. Собственный `Contracts` mock
доказывает только поведение consumer относительно подставного интерфейса:
для интеграционного claim нужен установленный provider binding, совместимый
payload, commit и наблюдаемый эффект. `Queue::fake()` годится для проверки
намерения enqueue, не доставки.

Laravel factories дают минимальные предпосылки; factory созданной школы не
доказывает production school-create. Не использовать production реплики
детских ПД. Для тестов, которые мутируют БД/файлы, обязательны выделенный
`TEST_RUN_ID`, DB preflight и guarded resources текущего `tools/bin/test`.
Изоляция двух независимых runs не доказывает process-token изоляцию Laravel
`--parallel`; произвольно включать его нельзя.

### История Foundation P2.1 — test resource runbook (2026-09-24)

Следующие команды и evidence сохранены для старого root harness; **не выполнять их
как текущую инструкцию**. Тогда использовались root services `app` и `pgsql`:

```bash
make test-env-create TEST_RUN_ID=p2_isolation_a
TEST_RUN_ID=p2_isolation_a make test-preflight
TEST_RUN_ID=p2_isolation_a make test-artisan ARGS="migrate --force"
TEST_RUN_ID=p2_isolation_a make test-artisan ARGS="migrate:status"
TEST_RUN_ID=p2_isolation_a make test ARGS="tests/Feature/Infrastructure/TestResourceIsolationTest.php"
make test-env-destroy TEST_RUN_ID=p2_isolation_a
```

`migrate:status` на совершенно пустой БД возвращает ошибку «Migration table
not found»; после guarded `migrate --force` он возвращает 0. Без
`TEST_RUN_ID` test/DDL entrypoint завершается до подключения с инструкцией
создать среду. `make artisan`, `db-fresh`, `db-seed` не являются тестовыми
входами. Создание помечает только БД `edufy_<id>_test` и каталог
`storage/framework/testing/runs/<id>`; destroy проверяет оба маркера и не
использует `docker compose down -v`. `LARAVEL_STORAGE_PATH` изолирует и прямые
`storage_path()` вызовы. Default cache/session/queue/mail — array/array/sync/array;
`TEST_CACHE_MODE=database TEST_QUEUE_MODE=database` переключают cache и queue
на ту же run DB. S3 маппится в локальный run disk, Redis и другие внешние
драйверы fail closed.

Фактически проверенные отрицательные входы: `TEST_RUN_ID=p2_isolation_a
DB_URL='postgresql://invalid/edufy' make test-preflight` → `make` exit 2 до
DDL; `docker compose exec -T -e TEST_RUN_ID=p2_isolation_a -e
DB_HOST=127.0.0.1 app php scripts/test-resource-guard.php` → exit 1 до DDL;
`TEST_RUN_ID=p2_isolation_a make test ARGS="--parallel
tests/Feature/Infrastructure/TestResourceIsolationTest.php"` → `make` exit 2;
`python3 scripts/test-resource-negative-fixture.py` → exit 0 с
`CONFIG_CACHE_REJECTED child_exit=255` на отдельном fixture project.
Ни один probe не направлял DDL на dev/prod БД.

Два одновременных run IDs `p2_isolation_a`/`p2_isolation_b` после отдельных
`make test-env-create` и guarded migrations выполнили в двух процессах
`TEST_RUN_ID=<id> bash scripts/test-resource-run.sh probe write`: оба exit 0,
каждый сохранил одинаковое имя файла, database cache key и database queue job
со своим значением. `make test-env-destroy TEST_RUN_ID=p2_isolation_a` → exit 0;
`TEST_RUN_ID=p2_isolation_b bash scripts/test-resource-run.sh probe read` →
exit 0; destroy B → exit 0. Это доказывает изоляцию двух serial runs и
выборочное удаление, но не Laravel `--parallel`.

### Сервисный runner ADR-006 и история Foundation P3.3

> **Сервисный запуск (ADR-006):** модульный и сервисный запуск — `tools/bin/test module <Module> --suite unit|application|integration`
> и `tools/bin/test service <service> --suite boot|component` (код только из `apps/<service>/vendor`, guarded
> PostgreSQL `edufy_<TEST_RUN_ID>_test`, итог passed/failed/skipped/no-tests/skeleton). Контейнерный вход:
> `TEST_RUN_ID=<id> docker compose -f docker/compose.tools.yaml -p edufy-test-<id> --profile db run --rm test module Journal --suite application`.
> Описание ниже (`scripts/test-module.php`, root `phpunit.xml`) — историческое; root harness выведен из эксплуатации при переходе к отдельным приложениям сервисов.
>
> **Trace запуска:** каждый запуск пишет trace в `--out` JSON (`trace`: revision + digest входов, фактические providers и
> composition, endpoint/login/schema, список миграций, драйверы, окно времени). Миграции модуля ссылаются только на
> таблицы своих объявленных зависимостей (`tools/bin/workspace check` W9): FK к таблице соседа ставит модуль, который
> видит обе таблицы. Доказательство независимости — `tools/tests/module-independence.sh` (Journal и Government
> параллельно, два запуска Journal, negatives). Тест-хелпер `Edufy\Testing\AssertsRunIsolation`.
>
> **Wire:** consumer-тест межсервисного порта идёт через настоящий HTTP adapter модуля
> (`Infrastructure/Clients/<Owner>/`) → `Edufy\Wire\Client\WireClient` → `Edufy\Wire\Testing\DoubleServer` (php -S,
> `ContractDouble` = настоящий `WireKernel` владельца со схемами `contracts/<owner>`): шесть сценариев success, reject,
> unavailable, timeout, stale, duplicate. Double не может «пропустить» обмен вне схемы владельца (422/503). Все операции
> владельцев × 6 сценариев — `php tools/bin/contracts doubles`; разметка ledger/`service.json` — `php tools/bin/contracts check`
> (+ `tools/tests/contracts-negatives.sh`). Пилот: `modules/school/SchoolOrg/tests/Unit/Clients/Government/HttpTerritoryReaderTest.php`.

**Историческое описание P3.3 ниже не является текущим selector/CLI.** После
`make test-env-create TEST_RUN_ID=<id>` использовался
`TEST_RUN_ID=<id> make test-module MODULE=<Name>`. Имя принималось только из
машинного JSON-блока `design/19_MODULE_MAP.md`. Selector собирает центральные
Feature/Unit/Integration каталоги, `modules/<service>/<Name>/tests` и явные
cross-cutting ownership paths, затем проверяет каждый файл против фактических
suite в `phpunit.xml`.

`INCLUDE_CONSUMERS=1` добавляет модули с обратным `depends_on` и явно
зарегистрированные event/contract consumer tests. Выведенные пути и причины,
manifest, discovery XML, JUnit и stdout/stderr сохраняются только в storage
текущего run ID. Discovery и исполнение используют один manifest; дубли либо
расхождение test IDs, пустой/неизвестный модуль, warning/risky/failure и
ненулевой child exit делают команду красной. Для неизвестных динамических
связей selector явно рекомендует полный `make test` и не объявляет выбор
полным. `--parallel` остаётся закрыт до process-token isolation.

Внутри manifest порядок детерминирован: сначала transaction-based tests,
затем файлы с `DatabaseMigrations`, чтобы полный сброс схемы не портил
последующую transaction-изоляцию. Измерение P3.3 на PHP 8.5.8/PostgreSQL
16.14: Contingent direct — 196 IDs, 323.990 s; Contingent с consumers — 831 IDs,
546.985 s; Identity direct — 20 IDs, 102.666 s. Все три прогона GREEN по
функции, но цель Foundation §7 `≤ 10 s` для малого модульного набора RED.
Разбиение pure/transaction/DDL/concurrency уровней и бюджеты на фиксированном
CI runner остаются входом P7.

### История Foundation P4.3 — registry-wide discovery и паспорта

Описание ниже относится к старому registry/root selector. Его `INCLUDE_CONSUMERS`,
discovery artifacts и fallback `make test` не поддерживаются автоматически новым runner.
Текущие consumer selection и команды определены в начале документа.

Selector обходит имена только через `ModuleRegistryReader`. Для каждого из 21
модулей он собирает один manifest из центральных `Feature/Unit/Integration`,
`modules/<service>/<Name>/tests` и явно приписанных cross-cutting тестов. Каждый
зарегистрированный test file должен иметь либо conventional module owner,
либо одно явное ownership/global-gate объявление. Global gates остаются в
общих suites и не дублируются в 21 локальном manifest.

Неизвестный модуль, stale/duplicate ownership, unregistered non-empty test
directory и расхождение discovery/runtime/JUnit IDs возвращают nonzero.
Пустой модуль не считается GREEN: runner пишет `selection.json`/
`result.json`, печатает `MODULE_TEST_NO_TESTS` с owner, причиной и P5 gap,
затем возвращает 2. Один test run идентично сравнивает listed,
runtime-event и JUnit ID sets без скрытого retry.

`INCLUDE_CONSUMERS=1` берёт обратные `depends_on` рёбра и точные
документированные binding/event consumers. Для Contingent это включает
Notifications `TransferConsumerContractTest` ровно один раз. Unknown dynamic
relationships остаются явным limitation с fallback на полный `make test`.
Паспорт `modules/<service>/<Name>/CONTEXT.md` фиксирует назначение, термины,
данные, порты, registry-зависимости, инварианты, entrypoints и точную
команду тестов; names/paths/edges в нём сверяет Arch gate.

## 5. Текущий CI и исторические предложения Foundation

> **Impact-scoped blocking CI:** `.github/workflows/tests.yml` начинается с job `impact`
> (`php tools/bin/impact <base> --github-output`: изменённые пути → сервисы; `packages/`, `tools/`, `docker/`, `.github/`,
> `architecture/`, `contracts/_shared` и любой неизвестный путь → все текущие services (13 на 2026-10-30);
> docs/plans/audits → ничего в impact; ошибка git/ref → exit 2,
> job красный). По выбранным сервисам — blocking `isolation` и `service-suites` (`tools/tests/service-suites.sh`: boot +
> component + каждый модуль × unit/application/integration; `no-tests`/`skeleton` видны отдельно и никогда не считаются
> passed); всегда — `workspace`, `contracts` (+ `contracts compat` против N−1 из базы diff), `quality` (deptrac-ratchet
> `tools/deptrac/baseline.yaml`, правила `tools/tests/static-arch/`, pint всего кода по корневому `pint.json` — после
> разового массового форматирования, решение владельца 2026-10-09), `db-clean-install`, `test-contours`,
> `ci-negatives`, `composer-audit`, `secret-scan`, `target-architecture`.
> `dependency-review` is paused in the workflow until the private mirror has GitHub Code Security; the commented job is not a passed review.
> Указанное «всегда» относится к запущенному workflow: его triggers/paths-ignore действуют отдельно.
> Никакого `continue-on-error` в обязательных шагах; итоговый required check — `ci-gate`.
> Эта редакция стратегии не меняет состав jobs или правила их принятия.

**Историческое предложение Foundation:** root `php artisan test` был blocking,
а Deptrac/PHPStan/Pint — advisory; P7.1 должен был сделать их blocking и
проверить **намеренным нарушением**, что nonzero краснит workflow. Это описание
прежней очереди, а не разрешение ослабить сегодняшний CI. Исторические P3.3/P4
касались регистрации `tests/Architecture`, stale D246 и 37 PHPStan ownership
ошибок; P7 — coverage, mutation и длительности на фиксированном runner. Никакие старые
«~10 c / ~1 мин / ~3 мин» или проценты из прежнего GitLab YAML не являются
текущими обещаниями.

Flaky тест не переводится в GREEN повтором без причины: записать seed,
окружение, повторяемость, owner и явный срок исправления. Временный
quarantine — видимый `deferred with reason/return condition`, а не скрытый
skip в обязательном SC-ID. Для consent/privacy, денег и прав обязательно
проверять отрицательные исходы и отсутствие побочных записей.
