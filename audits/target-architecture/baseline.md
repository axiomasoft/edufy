# Baseline целевой архитектуры (P1.1)

- commit: `09e7cfea567bc5d35ad74f3237442ff6ece225be`
- date: 2026-10-19T16:36:11+00:00
- tools image: `edufy/tools@sha256:9059101371bbe872fa582220bab523206f998f1686f7c27b87ed86ab4f5e9572`
- php (в контейнере tools): `PHP 8.5.8 (cli) (built: Jul 14 2026 01:27:34) (NTS)`
- docker: `Docker version 29.8.2, build 7fc2dff`

Результаты статических проверок и версии окружения сохранены из предыдущей записи baseline оркестратора. Результаты всех 15 сервисов сверены с существующими отчётами `service-suites-<service>.json` и JSON отдельных контуров. Сборка, статические проверки и реальные suites исполнителем повторно не запускались.

## Проверка обёртки исполнителем

- `bash -n tools/bin/suite` — exit 0.
- `python3 /tmp/edufy-p11-suite-tests.py > /tmp/edufy-p11-suite-tests.log 2>&1` — exit 0, 12 тестов. Скрипт скопирован во временное дерево; Docker, vendor-sync и owner discovery заменены fixtures. Проверены оба режима, help, usage, фильтр одним аргументом, сохранение exit-кодов, установка owner apps, fallback composer, ошибки установки и pgsql, очистка при ошибках и HUP/INT/TERM. Отдельная проверка сверяет baseline с исходными JSON, а таблицы и версии окружения — с baseline.json.
- Acceptance V1–V5 и реальные suites исполнителем не запускались.

## Статические проверки

Результаты ниже сохранены из предыдущей записи baseline; исходные логи статических проверок в доступных артефактах не найдены. Исполнитель не подтверждал их повторным запуском.

| check | exit | summary |
|---|---|---|
| workspace check | 0 | OK |
| workspace manifest --check | 0 | OK; no changes |
| contracts check | 0 | operations=223 owners=14 events=49 errors=0 |
| contracts doubles | 0 | operations x 6 scenarios: 223 each, http_calls=1638 errors=0 |
| deptrac | 0 | analyse --no-progress: без нарушений (см. таблицу в логе прогона) |
| static-arch | 0 | 44 rules, 0 failed, 0 errors |
| ledger | 0 | legacy files 615, moved 401, obsolete 19, pending 148, replaced_by 47; violations 0 |

## Сервисы

`passed`, `failed`, `no_tests` и `skeleton` — количества контуров из `service-suites-<service>.json`. `skipped` — сумма пропущенных PHPUnit-тестов из JSON отдельных контуров; во всех отчётах она равна нулю. `no-tests` и `skeleton` не учитываются как PASS.

| service | passed | failed | skipped | no_tests | skeleton |
|---|---|---|---|---|---|
| platform | 8 | 0 | 0 | 0 | 0 |
| identity | 5 | 0 | 0 | 1 | 0 |
| files | 7 | 0 | 0 | 1 | 0 |
| notifications | 8 | 0 | 0 | 0 | 0 |
| moderation | 5 | 0 | 0 | 1 | 0 |
| ai | 6 | 0 | 0 | 0 | 0 |
| commerce | 8 | 0 | 0 | 1 | 0 |
| school | 19 | 0 | 0 | 1 | 0 |
| government | 7 | 1 | 0 | 0 | 0 |
| academy | 6 | 0 | 0 | 0 | 0 |
| learning | 5 | 0 | 0 | 0 | 1 |
| content | 6 | 0 | 0 | 0 | 3 |
| community | 7 | 0 | 0 | 2 | 0 |
| public | 3 | 0 | 0 | 3 | 0 |
| admin | 3 | 0 | 0 | 0 | 0 |

Падения сохранены без исправлений: `government`, `module Government integration owner-boundary`, 171 тест, 3 failures. Один сбой — `ReviewerAdmissionOwnerTest` (ожидались две interactive references, получено ноль); два — `ReviewerPreparationOwnerTest` (строка 596: ожидалось 403, получено 503; строка 700: не сработал ожидаемый признак). Источник: `storage/hybrid/suite/s1949581547609/suite-s1949581547609_8.json` и соседний `.log`.

## Отдельные контуры

`tests` и `failures` взяты из JSON соответствующего запуска; `failures` включает PHPUnit failures и errors. Container sweep проверяет разрешение классов, а не PHPUnit-тесты: `tests` равен `null` в JSON (здесь —), `failures` — длина его списка ошибок. Строка container использует `container-sweep-<service>.json`; остальные строки в порядке исходного отчёта используют `suite-<run>_<номер>.json`. Пустые no-tests/skeleton имеют 0 тестов и 0 failures.

### platform

Источник: `storage/hybrid/suite/s1911261303819/service-suites-platform.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service platform boot | passed | 3 | 0 | 0 |
| service platform component | passed | 7 | 0 | 0 |
| service platform container | passed | — | 0 | 0 |
| module Platform unit | passed | 4 | 0 | 0 |
| module Platform application owner-only | passed | 3 | 0 | 0 |
| module Platform application owner-boundary | passed | 100 | 0 | 0 |
| module Platform integration owner-only | passed | 3 | 0 | 0 |
| module Platform integration owner-boundary | passed | 100 | 0 | 0 |

### identity

Источник: `storage/hybrid/suite/s1918211384012/service-suites-identity.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service identity boot | passed | 3 | 0 | 0 |
| service identity component | passed | 7 | 0 | 0 |
| service identity container | passed | — | 0 | 0 |
| module Identity unit | no-tests | 0 | 0 | 3 |
| module Identity application | passed | 90 | 0 | 0 |
| module Identity integration | passed | 90 | 0 | 0 |

### files

Источник: `storage/hybrid/suite/s1921141400418/service-suites-files.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service files boot | passed | 3 | 0 | 0 |
| service files component | passed | 7 | 0 | 0 |
| service files container | passed | — | 0 | 0 |
| module Files unit | no-tests | 0 | 0 | 3 |
| module Files application owner-only | passed | 27 | 0 | 0 |
| module Files application owner-boundary | passed | 5 | 0 | 0 |
| module Files integration owner-only | passed | 27 | 0 | 0 |
| module Files integration owner-boundary | passed | 5 | 0 | 0 |

### notifications

Источник: `storage/hybrid/suite/s1922451417917/service-suites-notifications.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service notifications boot | passed | 3 | 0 | 0 |
| service notifications component | passed | 8 | 0 | 0 |
| service notifications container | passed | — | 0 | 0 |
| module Notifications unit | passed | 12 | 0 | 0 |
| module Notifications application owner-only | passed | 3 | 0 | 0 |
| module Notifications application owner-boundary | passed | 44 | 0 | 0 |
| module Notifications integration owner-only | passed | 3 | 0 | 0 |
| module Notifications integration owner-boundary | passed | 44 | 0 | 0 |

### moderation

Источник: `storage/hybrid/suite/s1924141431391/service-suites-moderation.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service moderation boot | passed | 3 | 0 | 0 |
| service moderation component | passed | 7 | 0 | 0 |
| service moderation container | passed | — | 0 | 0 |
| module Moderation unit | no-tests | 0 | 0 | 3 |
| module Moderation application | passed | 105 | 0 | 0 |
| module Moderation integration | passed | 105 | 0 | 0 |

### ai

Источник: `storage/hybrid/suite/s1926471463849/service-suites-ai.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service ai boot | passed | 3 | 0 | 0 |
| service ai component | passed | 7 | 0 | 0 |
| service ai container | passed | — | 0 | 0 |
| module AiCore unit | passed | 12 | 0 | 0 |
| module AiCore application | passed | 475 | 0 | 0 |
| module AiCore integration | passed | 475 | 0 | 0 |

### commerce

Источник: `storage/hybrid/suite/s1939021512443/service-suites-commerce.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service commerce boot | passed | 3 | 0 | 0 |
| service commerce component | passed | 7 | 0 | 0 |
| service commerce container | passed | — | 0 | 0 |
| module Billing unit | no-tests | 0 | 0 | 3 |
| module Billing application | passed | 162 | 0 | 0 |
| module Billing integration | passed | 162 | 0 | 0 |
| module Marketplace unit | passed | 2 | 0 | 0 |
| module Marketplace application | passed | 80 | 0 | 0 |
| module Marketplace integration | passed | 80 | 0 | 0 |

### school

Источник: `storage/hybrid/suite/s1941541521958/service-suites-school.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service school boot | passed | 3 | 0 | 0 |
| service school component | passed | 8 | 0 | 0 |
| service school container | passed | — | 0 | 0 |
| module SchoolOrg unit | passed | 7 | 0 | 0 |
| module SchoolOrg application | passed | 35 | 0 | 0 |
| module SchoolOrg integration | passed | 35 | 0 | 0 |
| module Contingent unit | passed | 11 | 0 | 0 |
| module Contingent application | passed | 147 | 0 | 0 |
| module Contingent integration | passed | 218 | 0 | 0 |
| module Timetable unit | no-tests | 0 | 0 | 3 |
| module Timetable application | passed | 15 | 0 | 0 |
| module Timetable integration | passed | 52 | 0 | 0 |
| module Journal unit | passed | 10 | 0 | 0 |
| module Journal application owner-only | passed | 4 | 0 | 0 |
| module Journal application owner-boundary | passed | 164 | 0 | 0 |
| module Journal integration owner-only | passed | 4 | 0 | 0 |
| module Journal integration owner-boundary | passed | 164 | 0 | 0 |
| module Analytics unit | passed | 6 | 0 | 0 |
| module Analytics application | passed | 37 | 0 | 0 |
| module Analytics integration | passed | 37 | 0 | 0 |

### government

Источник: `storage/hybrid/suite/s1949581547609/service-suites-government.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service government boot | passed | 3 | 0 | 0 |
| service government component | passed | 7 | 0 | 0 |
| service government container | passed | — | 0 | 0 |
| module Government unit | passed | 45 | 0 | 0 |
| module Government application owner-only | passed | 3 | 0 | 0 |
| module Government application owner-boundary | passed | 171 | 0 | 0 |
| module Government integration owner-only | passed | 3 | 0 | 0 |
| module Government integration owner-boundary | failed | 171 | 3 | 1 |

### academy

Источник: `storage/hybrid/suite/s2018011721628/service-suites-academy.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service academy boot | passed | 3 | 0 | 0 |
| service academy component | passed | 7 | 0 | 0 |
| service academy container | passed | — | 0 | 0 |
| module Clubs unit | passed | 9 | 0 | 0 |
| module Clubs application | passed | 116 | 0 | 0 |
| module Clubs integration | passed | 116 | 0 | 0 |

### learning

Источник: `storage/hybrid/suite/s2020201801119/service-suites-learning.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service learning boot | passed | 3 | 0 | 0 |
| service learning component | passed | 7 | 0 | 0 |
| service learning container | passed | — | 0 | 0 |
| module Tutoring unit | skeleton | 0 | 0 | 0 |
| module Tutoring application | passed | 6 | 0 | 0 |
| module Tutoring integration | passed | 6 | 0 | 0 |

### content

Источник: `storage/hybrid/suite/s2020391807032/service-suites-content.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service content boot | passed | 3 | 0 | 0 |
| service content component | passed | 7 | 0 | 0 |
| service content container | passed | — | 0 | 0 |
| module ContentStudio unit | passed | 1 | 0 | 0 |
| module ContentStudio application | passed | 233 | 0 | 0 |
| module ContentStudio integration | passed | 233 | 0 | 0 |
| module Library unit | skeleton | 0 | 0 | 0 |
| module Library application | skeleton | 0 | 0 | 0 |
| module Library integration | skeleton | 0 | 0 | 0 |

### community

Источник: `storage/hybrid/suite/s2030221926150/service-suites-community.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service community boot | passed | 3 | 0 | 0 |
| service community component | passed | 7 | 0 | 0 |
| service community container | passed | — | 0 | 0 |
| module Social unit | passed | 6 | 0 | 0 |
| module Social application | passed | 8 | 0 | 0 |
| module Social integration | passed | 8 | 0 | 0 |
| module Messenger unit | passed | 40 | 0 | 0 |
| module Messenger application | no-tests | 0 | 0 | 3 |
| module Messenger integration | no-tests | 0 | 0 | 3 |

### public

Источник: `storage/hybrid/suite/s2030581932144/service-suites-public.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service public boot | passed | 3 | 0 | 0 |
| service public component | passed | 7 | 0 | 0 |
| service public container | passed | — | 0 | 0 |
| module Showcase unit | no-tests | 0 | 0 | 3 |
| module Showcase application | no-tests | 0 | 0 | 3 |
| module Showcase integration | no-tests | 0 | 0 | 3 |

### admin

Источник: `storage/hybrid/suite/s2031161935504/service-suites-admin.json`.

| label | verdict | tests | failures | exit |
|---|---|---|---|---|
| service admin boot | passed | 3 | 0 | 0 |
| service admin component | passed | 7 | 0 | 0 |
| service admin container | passed | — | 0 | 0 |
