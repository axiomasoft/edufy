# CI

Основной workflow проверок — `.github/workflows/tests.yml`. Для защиты ветки `main` требуется одна обязательная проверка: **CI gate** (`ci-gate`).

## Граф задач

1. **`changes`** — запускает `tools/ci/plan.py plan` (поверх `tools/bin/impact`), вычисляет минимальный набор задач, затронутые сервисы и миграции, публикует `plan.json`.
2. **`preflight`** — выполняется параллельно с `changes`: `tools/tests/ci-contract.py`, `target-architecture.php`, `docs-check` + `docs-check.sh`, `actionlint`, SHA-256 верифицированный `gitleaks` и `zizmor`.
3. **`dependencies`** — один раз ставит `tools/vendor` (PHP 8.6 + кэш Composer + кэш `.private/`), выполняет `composer audit --locked` по всем 14 `apps/*` и `tools/` в одной задаче и пакует `tools/vendor` в `tools-runtime-<sha>` (`zstd`).
4. **Параллельные быстрые проверки** (`workspace`, `lint`, `phpstan`, `arch-quality`):
   - `workspace` — W1–W11 (`workspace check`, `manifest --check`, негативы, `lock-branch-independence.sh`, hardening Compose).
   - `lint` — `pint --test --parallel` (весь код + `tools/bin/*`), `make lint-php`, `tools/ci/shellcheck-all.sh`.
   - `phpstan` — `tools/phpstan/phpstan-l9.neon` (Level 9, кэш PHPStan).
   - `arch-quality` — Deptrac 4 (`layers.yaml` + `module-boundary-ratchet.php`), `static-arch --self-audit`, `sync-cells`, `plan-check`, `naming-lint --strict`, `manifest-compile`, `providers-check`, Pest 5.5 tooling/arch тесты, `prod-doctor --strict-compose`.
5. **`fast-gate`** — ранний fail-fast шлюз до запуска тяжёлых PG19 и матричных раннеров.
6. **Контракты, схема, тесты и безопасность** (после `fast-gate`):
   - `contracts` — N/N-1 `compat`, `export --check`, `oasdiff`, `doubles`, `packages/wire` Pest 5.5 suite.
   - `schema-squawk` — проверка изменённых PG19 миграций через Squawk (`.squawk.toml`, `pg_version = "19.0"`).
   - `db-clean-install` — чистая установка 12 owner-схем на PG19 (`tmpfs`), параллельный `composer install` (`xargs -P 4`), `outbox-transport.sh`.
   - `test-contours` — нативный PHP 8.6 + PG19 (`tmpfs`) + Redis: пакеты шасси (`kernel`, `runtime`, `testing`, `sdk`), `test ledger`, `test-runner.sh`, `module-independence.sh`.
   - `isolation` (матрица по затронутым сервисам) — `tools/bin/isolation` + `isolation-gate.php`.
   - `service-suites` (матрица по затронутым сервисам) — `EDUFY_TEST_PARALLEL=auto EDUFY_TEST_NO_TIA=1 bash tools/tests/service-suites.sh <svc>` (для `files`/`school` используется кэшированный `test-vaulter`), сводка JUnit и топ-10 медленных файлов через `tools/ci/summary.py`.
   - `ci-negatives` — проверка намеренных поломок (`tools/tests/ci-negatives.sh`).
   - `docker-security` — сборка `edufy/tools:local` с Buildx GHA cache и скан Trivy.
7. **`ci-gate`** — финальный шлюз (`if: always()`): проверяет `tools/ci/plan.py gate` и `tools/tests/ci-gate.php`.

## Ручные глубокие проверки

`.github/workflows/deep-checks.yml` (`workflow_dispatch`):
- `flaky` — анализ JUnit-артефактов (`tools/ci/flaky-report.py`).
- `mutation` — запуск Pest mutate по выбранному `<service>/<module>`.
- `test-file` — точечный прогон модуля на PG19 с опциональным `--filter`.
- `full-gate` — полный `tools/bin/gate HEAD --full`.

## Ускорение тестов

- `TestDatabaseBaseline` (`packages/testing/src/Postgres/TestDatabaseBaseline.php`) сохраняет и восстанавливает многосхемный снимок PG19 через `TRUNCATE + COPY + setval` вместо повторного `migrate:fresh` на каждом `CommittedDatabase`/`RefreshTestDatabase` тесте.
- `TokenDatabase` изолирует параллельных Pest/ParaTest воркеров в `edufy_<runId>_w<token>_test` с маркером `edufy-test-run:<runId>`.
- `service-suites.sh` исключает дублирующий прогон `application` для single-module сервисов без `tests/Integration/`.
- В CI всегда задаётся `EDUFY_TEST_NO_TIA=1` (`--no-tia`).

## Локальные команды

```bash
python3 -B tools/tests/ci-contract.py
bash tools/ci/shellcheck-all.sh
make workspace-check && make deptrac && make phpstan-l9 && make arch-check
make test-tools && make test-docker
tools/bin/gate HEAD --full
```
