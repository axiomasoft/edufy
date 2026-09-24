# P0.1 — версии и discovery тестов

**Ревизия:** `a69607c45d16618da218849ffe493099756b7101`  
**Дата:** 2026-09-23  
**Итог:** discovery выполнен штатным container runner; 356 файлов зарегистрированы в трёх suite и дают 1 633 test ID. Один файл `tests/Architecture/PestArchitectureTest.php` не входит ни в один suite; при явном пути он даёт 2 test ID.

## Состояние checkout и runtime

- Рабочее дерево изначально было dirty: изменён `plans/ACTIVE.md`, каталог этого плана и три `audits/2026-09-23-audit-*.md` были untracked. Эти файлы не откатывались и не подменялись.
- Хост: PHP 8.4.1. Фактический app container `edufy_app`: PHP 8.5.8.
- `composer.lock` и `composer show` в `edufy_app` совпали: Pest 5.0.4, Pest Laravel plugin 5.0.1, PHPUnit 13.2.6.
- Compose project `edufy`; `app`, `pgsql` и `redis` были running/healthy. App image: `edufy-app`, container ID prefix `fa622fa8caa7`.

## Safety preflight

| Проверка | Результат |
|:--|:--|
| `make test-preflight` | exit 0; Compose project `edufy`; PDO к `pgsql:5432/edufy_test` — `DB_OK` |
| `make test-artisan ARGS="migrate:status"` | exit 0; wrapper загрузил `APP_ENV=testing`, фактическую `edufy_test` и disk `testing`; config cache отсутствует |
| Схема тестовой БД | 213 Pending, 0 Ran; это исходный baseline, не GREEN миграций |

Discovery не мутирует БД. Для P0.2 та же цель доказана, но первый Feature-прогон будет включать cold migration через `RefreshDatabase`.

## Registered → discovered

`phpunit.xml` регистрирует `Unit`, `Feature` и `Arch`. Статический перечень получен точно командой `rg --files tests Modules | rg 'Test\.php$'`.

| Путь | Owner / suite | Static files | Discovered test IDs | Способ | Пропуски |
|:--|:--|--:|--:|:--|:--|
| `tests/Unit` | central / Unit | 8 | 31 | `make test ARGS="--list-tests --testsuite=Unit"`, exit 0 | — |
| `tests/Feature` | central / Feature | 296 | 1 468 | explicit path discovery, exit 0 | — |
| `Modules/Contingent/tests` | Contingent / Feature | 10 | 35 | explicit path discovery, exit 0 | — |
| `Modules/Clubs/tests` | Clubs / Feature | 9 | 17 | explicit path discovery, exit 0 | — |
| `Modules/Identity/tests` | Identity / Feature | 2 | 6 | explicit path discovery, exit 0 | — |
| **Feature aggregate** | registered Feature suite | **317** | **1 526** | `--testsuite=Feature`, exit 0 | — |
| `tests/Arch` | central / Arch | 31 | 76 | `--testsuite=Arch`, exit 0 | — |
| **Registered total** | Unit + Feature + Arch | **356** | **1 633** | `make test ARGS="--list-tests"`, exit 0, 0.75 s | — |
| `tests/Architecture` | central / **no suite** | 1 | 0 в registered discovery; 2 при explicit path | `make test ARGS="--list-tests tests/Architecture"`, exit 0 | Реальный discovery gap: binding в `tests/Pest.php` не регистрирует directory в PHPUnit suite |

Сумма path-level Feature IDs `1 468 + 35 + 17 + 6 = 1 526` равна suite result; модульные тесты не дублируются. Все три модульных каталога, в которых есть `*Test.php`, явно зарегистрированы.

## TIA и воспроизводимость

`tests/Pest.php` включает `pest()->tia()->locally()`. Фактический runner вывел: `Running in TIA mode, however TIA is skipped as it needs ext-pcov or Xdebug.` Поэтому список 1 633 IDs не отфильтрован TIA-кешем. Попытка `--list-tests --everything` записана отдельно: Laravel Artisan wrapper не знает option `--everything`, exit 2; это не test failure и не подмена успешного discovery без этой опции.

## Кандидаты P0.2

| Граница | Файл | Discovery |
|:--|:--|:--|
| Unit | `tests/Unit/Journal/Calculation/TermMarkCalculatorTest.php` | 3 IDs, exit 0 |
| Arch | `tests/Arch/ModuleRegistryConsistencyTest.php` | 7 IDs, exit 0 |
| Transfer | `tests/Feature/Contingent/Transfer/TransferProcessTest.php` | 16 IDs, exit 0 |
| Module Identity | `Modules/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php` | 4 IDs, exit 0 |

## Выход P0.1

- `registered` и `discovered` разделены от static files; каждая цифра получена из runner, а не из namespace.
- Единственное `не проверено` в этом item — какой именно future suite должен владеть `tests/Architecture`; факт текущего пропуска доказан.
- P0.2 получает четыре точных файла и факт cold test schema. P3 получает discovery gap `tests/Architecture`.
