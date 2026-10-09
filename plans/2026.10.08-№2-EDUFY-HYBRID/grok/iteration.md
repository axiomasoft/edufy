# A4.1 — тестовые контуры модуля и сервиса, tools/bin/test, завершение ledger
iteration: A4.1  base: a9fff49b5c7d2563cf6cc2f989b9385fcb9c4a55  head: (commit A4.1, см. status.json iterations["A4.1"] / git log)  status: ready_for_review
previous: A3.2 ready_for_review (head a9fff49b записан в status.json). A2.5 gate по-прежнему отложен владельцем (DEVIATION).
paths:
  tools/bin/test (module unit|application|integration, service boot|component, ledger), tools/bin/lib/test-ledger.php,
  tools/tests/test-runner.sh (N1–N12 негативы, P1–P4); packages/testing/src/{ServiceTestCase.php, ServiceComponentTestCase.php,
  TestResourceGuard.php (режим без БД 127.0.0.1:1, service-role identity, bootstrap caches в run storage)}, packages/testing/tests;
  tools/bin/new-service (mockery/faker dev, Component suite, tests/Component) → apps/*/{composer.json,composer.lock,phpunit.xml,tests/Component};
  docker/compose.tools.yaml (service `test`), docker/Makefile, .github/workflows/tests.yml (job test-contours), docs/03_Dev/Test_Strategy.md;
  architecture/ledger/test-migration.json (a4_1.files, 427); grok/{iteration.md,results/A4.1.json}; status.json; handoff.md
resources: БД edufy_<TEST_RUN_ID>_test (COMMENT edufy-test-run:<id>, владелец = login запуска), storage apps/<s>/storage/framework/testing/runs/<id>
  с маркером под flock; cleanup удаляет только ресурсы с маркером своего запуска. Отказ (exit 2): DB_URL/DATABASE_URL, не pgsql:5432,
  чужой DB_DATABASE, БД без маркера запуска, чужой/живой маркер storage, модуль с зависимостью на модуль другого сервиса,
  component на кластере с не-тестовыми БД. Пустой discovery = no-tests (exit 3), --allow-empty только для skeleton.
suites: unit = tests/Unit без БД; application = apps/<s> с providers = chassis + модуль + его closure того же сервиса; integration = весь сервис
  (все миграции, FK как установлены); boot = phpunit Boot; component = provision + migrate + приложение под <schema>_runtime (6 тестов:
  providers, чужие модули не загружаемы, роль/схема, установленные таблицы читаются, DDL/migrations → 42501, /up).
ledger: test-migration a4_1 — 451 legacy файлов: moved 12, pending 410, replaced_by 10, obsolete 19; `tools/bin/test ledger` 0 violations.
  Файлы со статусом pending:*/blocked исключаются из module suites и выводятся как deferred (не считаются passing).
checks (exit/counts): test-runner.sh 0 (16/16, a41neg4); service boot ×15 0 (15/15); service component ×15 0 (15/15); module r6 (moved) 0 (9 suites,
  43 tests) + SchoolOrg integration 3 (no-tests, всё deferred); module r5 63 suites: 15 passed / 4 failed / 44 no-tests; ledger 0;
  packages/testing 11 + pgsql 1; runtime 11; isolation ×15 0; workspace check/manifest --check/negatives 0 (14 pass); php -l, pint 0.
not run: module suites в CI (A5.2, A4.1-5); job test-contours на GitHub (только push); полный повтор 63 suites после финального ledger.
decisions: A4.1-1…7 в results/A4.1.json. next: A4.2.
