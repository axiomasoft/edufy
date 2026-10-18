---
parent: "[[Edufy]]"
type: spec
tags: [edufy, testing, quality]
created: 2026-06-10
updated: 2026-09-24
---

# Test Strategy — Edufy

Цель тестирования — доказать бизнес-результат при конкретной ревизии и
изолированном target. Нормативная единица учёта —
[SCENARIO_CATALOG.md](design/processes/SCENARIO_CATALOG.md): SC-ID связывает
требование, owner, тест или gap, команду и evidence. Матрица
`99_PROCESS_COVERAGE.md` описывает полноту **дизайна FSM** и не заменяет
runtime evidence. Недетерминированное качество AI измеряет `Eval_Design`;
здесь проверяется детерминированный код, включая harness с fake LLM/VLM/STT.

## 1. Текущее измеренное состояние (P0, 2026-09-23)

- На ревизии P0 локальный PHP target был `make test-preflight`, затем `make test ARGS="..."`.
  `scripts/test-artisan.php` запускается в контейнере `app`; фактическая
  serial цель P0: `APP_ENV=testing`, PostgreSQL `edufy_test`, disk `testing`.
  Использовать `make test-artisan ARGS="migrate:status"` для read-only DDL
  диагностики; эта цель входит через `scripts/run-test-artisan.php`.
  `--parallel` не включать до P2.1 resource-isolation evidence.
- P0 baseline: `phpunit.xml` регистрировал Unit, Feature и Arch: 356 файлов/1 633
  test IDs, а `tests/Architecture` был вне suite. P3.3 добавил Integration и
  зарегистрировал оба architecture-каталога; актуальный состав измеряет P4.3.
- P0.2: точечные Unit/Arch/Transfer/Identity файлы GREEN; transfer
  16 tests/63 assertions, exit 0. Полная Arch suite дважды RED, exit 2,
  из-за stale D246 path в `ClubVettingContractsTest.php`.
- Текущий CI — [`.github/workflows/tests.yml`](../../.github/workflows/tests.yml)
  на GitHub Actions, матрица PHP 8.4/8.5, PostgreSQL pgvector. `Execute tests`
  blocking. Deptrac/PHPStan/Pint имеют `continue-on-error: true`; P0.2 измерил
  соответственно exit 0/1 (37 `edufy.tableOwnership.dynamic`)/0. Поэтому
  диагностические шаги пока advisory, даже если локально вернули ошибку.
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
гипотезы, не действующие gates. P3.3 измеряет состав, длительность и
дефекты suites, P5 связывает SC-ID с проверками, P7 принимает пороги только
после coverage/mutation baseline и проверки полезности.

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
person/B2C данных или доставку consumer. P3.1 заполняет эту матрицу
выборочно, P3.2 проверяет commit/relay/retry, P5 расширяет каталог до
остальных процессов.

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
детских ПД. P2.1 обязан доказать fail-closed DB/storage/Redis/queue/cache
изоляцию двумя одновременными run IDs до параллельного режима. При каждом
тесте, который мутирует БД/файлы, использовать выделенный `TEST_RUN_ID` и
`make test-preflight`; команда сверяет фактическую БД `edufy_<id>_test`.
Laravel `--parallel` пока явно отвергается: process-token ресурсы ещё не
доказаны.

### P2.1 — test resource runbook (2026-09-24)

Из корня репозитория, при запущенных `app` и `pgsql`:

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

### P3.3 — модульный запуск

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

После `make test-env-create TEST_RUN_ID=<id>` используйте
`TEST_RUN_ID=<id> make test-module MODULE=<Name>`. Имя принимается только из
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

### P4.3 — registry-wide discovery и паспорта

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

## 5. CI и будущие gates

> **Impact-scoped blocking CI:** `.github/workflows/tests.yml` начинается с job `impact`
> (`php tools/bin/impact <base> --github-output`: изменённые пути → сервисы; `packages/`, `tools/`, `docker/`, `.github/`,
> `architecture/`, `contracts/_shared` и любой неизвестный путь → все 15; docs/plans → ничего; ошибка git/ref → exit 2,
> job красный). По выбранным сервисам — blocking `isolation` и `service-suites` (`tools/tests/service-suites.sh`: boot +
> component + каждый модуль × unit/application/integration; `no-tests`/`skeleton` видны отдельно и никогда не считаются
> passed); всегда — `workspace`, `contracts` (+ `contracts compat` против N−1 из базы diff), `quality` (deptrac-ratchet
> `tools/deptrac/baseline.yaml`, правила `tools/tests/static-arch/`, pint всего кода по корневому `pint.json` — после
> разового массового форматирования, решение владельца 2026-10-09), `db-clean-install`,
> `ci-negatives` (`tools/tests/ci-negatives.sh`: каждая намеренная поломка краснит свой gate). Никакого
> `continue-on-error` в обязательных шагах. Абзац ниже — исторический (до гибридного плана).

Сейчас GitHub Actions запускает `php artisan test` как blocking step;
Deptrac, PHPStan, Pint advisory. P7.1 после owning repairs делает их
blocking и проверяет **намеренным нарушением**, что каждый ненулевой exit
краснит workflow. Перед этим P3.3 регистрирует `tests/Architecture`, чинит
stale D246 carrier и проверяет truthful selector exit; P4 разбирает 37
PHPStan ошибок ownership. P7 измеряет coverage, mutation и длительность на
фиксированной ревизии/runner, затем принимает бюджет. Никакие старые
«~10 c / ~1 мин / ~3 мин» или проценты из прежнего GitLab YAML не являются
текущими обещаниями.

Flaky тест не переводится в GREEN повтором без причины: записать seed,
окружение, повторяемость, owner и явный срок исправления. Временный
quarantine — видимый `deferred with reason/return condition`, а не скрытый
skip в обязательном SC-ID. Для consent/privacy, денег и прав обязательно
проверять отрицательные исходы и отсутствие побочных записей.
