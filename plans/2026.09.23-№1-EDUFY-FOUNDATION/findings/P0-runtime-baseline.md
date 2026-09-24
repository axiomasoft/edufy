# P0.2 — безопасный runtime baseline

**Ревизия:** `a69607c45d16618da218849ffe493099756b7101`  
**Дата:** 2026-09-23  
**Итог:** четыре representative-файла GREEN; полная Arch suite воспроизводимо RED из-за stale plan path; Deptrac/Pint GREEN, PHPStan RED с 37 errors. Это measured baseline, а не утверждение готовности CI.

## Окружение и методика

- Compose project: `edufy`; app image `edufy-app`; container ID prefix `fa622fa8caa7`; PHP 8.5.8.
- Effective DB target: `pgsql:5432/edufy_test`; `APP_ENV=testing`; filesystem disk `testing`, root `storage/framework/testing`; config cache absent. Credentials не выводились.
- `make test-preflight` и `make test-artisan ARGS="migrate:status"` прошли с exit 0. До первого test run: 213 migrations Pending, 0 Ran.
- Каждая test-строка запускалась как точный `make test ARGS="..."`, то есть со встроенным preflight. Время — host wall clock вокруг всей make-команды, с точностью до миллисекунд. Cold/warm — два последовательных запуска на неизменном checkout/container.
- Pest сообщал, что TIA пропущен без ext-pcov/Xdebug. Поэтому TIA-кеш не фильтровал состав.

## Test runtime

| Цель | Точная `ARGS` | Tests / assertions | Cold | Warm | Код выхода cold/warm | Итог |
|:--|:--|:--|--:|--:|:--|:--|
| Unit | `tests/Unit/Journal/Calculation/TermMarkCalculatorTest.php` | 3 / 19 | 1.552 s | 0.528 s | 0 / 0 | GREEN |
| Arch file | `tests/Arch/ModuleRegistryConsistencyTest.php` | 7 / 310 | 0.581 s | 0.574 s | 0 / 0 | GREEN |
| Transfer | `tests/Feature/Contingent/Transfer/TransferProcessTest.php` | 16 / 63 | 16.753 s | 14.783 s | 0 / 0 | GREEN |
| Identity module | `Modules/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php` | 4 / 13 | 36.503 s | 30.946 s | 0 / 0 | GREEN |
| Arch suite | `--testsuite=Arch` | 76 / 1 329 | 41.301 s | 36.357 s | 2 / 2 | **RED: 1 failed, 75 passed** |

Успешные file-runs доказывают exit 0 runner. Arch suite даёт реальный неуспешный exit 2 без внесения фиктивной ошибки. Повтор не изменил вердикт.

### Воспроизводимый Arch defect

```text
FAILED Tests\Arch\ClubVettingContractsTest
file_get_contents(/var/www/html/plans/2026.08.06-EDUFY-BUILD/decisions/D246-club-vetting-contract.md):
Failed to open stream: No such file or directory
at tests/Arch/ClubVettingContractsTest.php:69
```

Тест привязан к архивированному/removed carrier по stale path. Owning continuation: P3 (эталон проверок и модульный запуск), прямой repair seam — `tests/Arch/ClubVettingContractsTest.php` и канонический current decision carrier. P0 только фиксирует baseline.

## Стоимость boot/schema/fixtures

Без изменения runner точное разделение boot/schema/fixtures/test `не проверено`: runner печатает только общую Duration. Наблюдаемые границы:

- pure-ish Unit/targeted Arch занимают ~0.5 s warm при полной Laravel-загрузке из `tests/Pest.php`;
- Transfer стоит 14.8–16.8 s, Identity 30.9–36.5 s; логи не дают честно отделить schema reset от fixtures/test;
- Arch suite стоит 36.4–41.3 s из-за полного набора сканов/проверок; один тест падает быстро на stale path, но random order не сокращает весь run.

Кандидат P3: выделить pure Unit runner и мерить schema/fixture phases отдельно. Это не утверждение о будущем speedup.

## Текущие CI gates

Gate-команды выполнены буквально как в `.github/workflows/tests.yml`, через `docker compose ... exec app`.

| Gate | Wall | Код выхода | Фактический итог | CI сейчас | Owning continuation |
|:--|--:|--:|:--|:--|:--|
| Deptrac | 1.153 s | 0 | 0 violations, 0 skipped, 0 uncovered, 6 481 allowed, 0 warnings/errors | `continue-on-error: true` | P7 делает gate blocking; P4 владеет module-boundary repair |
| PHPStan | 0.949 s | 1 | **37 errors**, все `edufy.tableOwnership.dynamic` | `continue-on-error: true` | P7/P4: triage dynamic table targets и blocking policy |
| Pint | 0.401 s | 0 | PASS, 2 252 files | `continue-on-error: true` | P7 делает gate blocking |

PHPStan excerpt:

```text
Table ownership: <Module> uses a dynamic table target; use a literal table
owned by the module or an owner facade.
🪪 edufy.tableOwnership.dynamic
[ERROR] Found 37 errors
```

Число 37 — текущий замер на этой ревизии; старое число из аудита не переносилось. В CI шаг `Execute tests` blocking и сейча бы упал на Arch defect; три diagnostic gates пока advisory из-за `continue-on-error`.

## Ограничения

- `composer test`, full test suite, parallel, coverage и mutation не запускались по Scope Excluded.
- Внешние сервисы и dev/prod DB не использовались.
- Exact boot/schema/fixture split `не проверено`; добавлять instrumentation в P0 не требовалось.
