# Задание агенту (task envelope) — шаблон с реальными командами

Статус: действующий с 2026-10-09. Основание: [Service_Monorepo_Standard.md](Service_Monorepo_Standard.md) §12,
[ADR-006](ADR/ADR-006_apps_per_service_monorepo.md). Один конверт = одна задача в одном сервисе. Всё, что выходит за
`allowed_paths`/`may_touch_if_required`, и всё из `adr_required_if` — остановка и вопрос владельцу, а не решение агента.

## 1. Конверт

```yaml
task:
  id: <ticket/iteration id>
  service: school                       # ровно один сервис apps/<service>
  module: Journal                       # модуль modules/<service>/<Module>; пусто = только apps/<service>
  goal: <одно предложение: что меняется в поведении>
  allowed_paths:                        # меняются свободно
    - modules/school/Journal/**
  may_touch_if_required:                # меняются только с объяснением в отчёте
    - contracts/school/**               # владелец: схема; совместимость N/N-1 обязательна
    - apps/school/service.json          # provides/consumes, процессы
    - apps/school/composer.json         # + composer.lock тем же коммитом (W6)
  forbidden:                            # всегда
    - modules/<другой сервис>/**, apps/<другой сервис>/**
    - packages/** (chassis: только отдельной задачей с ADR)
    - чужие таблицы/ORM/SQL, межсервисные FK/view, broad grants
    - architecture/ledger/{code,data}-links.json (история A1)
    - dev .env, dev БД, deploy
  db_objects: [school.jrn_*]            # только своя schema; миграции — в этом модуле
  contracts_preserved:                  # что не должно сломаться для N-1 потребителей
    - contracts/school/http/v1
    - contracts/school/events/*/v1
  checks: see §2                        # реальные команды; skip/no-tests/fake ≠ PASS
  adr_required_if:
    - новая межсервисная связь (HTTP/событие/SQL-capability)
    - перенос модуля между сервисами
    - бизнес-понятие в packages/*
    - изменение схемы владельца без совместимости (нужен v2 или breaking_changes с итерацией)
  rollback: git revert <commit>; миграции — down только в одноразовой БД; контракт — revert схемы до N-1
```

## 2. Проверки (запускать в tools-контейнере, PHP 8.5)

```bash
export EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g)
T="docker compose -f docker/compose.tools.yaml"
ID=task_$(date -u +%H%M%S)                                   # TEST_RUN_ID ^[a-z][a-z0-9_]{0,31}$

# 0. Что затронуто (на хосте, нужен git): сервисы и модули, которые CI проверит
php tools/bin/impact origin/main HEAD

# 1. Структура и lock (всегда)
$T run --rm -T --entrypoint php tools tools/bin/workspace check
$T run --rm -T --entrypoint php tools tools/bin/workspace manifest --check

# 2. Изоляция сервиса (0 чужих классов, cda без находок)
$T run --rm -T --entrypoint bash tools -c "php tools/bin/isolation school --out=storage/hybrid/task && php tools/tests/isolation-gate.php storage/hybrid/task/school.json"

# 3. Тесты: все контуры сервиса (boot, component, unit/application/integration каждого модуля)
$T -p edufy-task --profile db up -d --wait pgsql
$T -p edufy-task --profile db run --rm --no-deps -T -e TEST_RUN_ID=$ID --entrypoint bash test tools/tests/service-suites.sh school
#    или точечно: ... test module Journal --suite application

# 4. Контракты (если менялись contracts/** или service.json)
$T run --rm -T --entrypoint php tools tools/bin/contracts check
$T run --rm -T --entrypoint php tools tools/bin/contracts export --check
git archive origin/main contracts | (mkdir -p storage/hybrid/task/base && tar -x -C storage/hybrid/task/base --strip-components=1)
$T run --rm -T --entrypoint php tools tools/bin/contracts compat --base-dir=storage/hybrid/task/base
$T run --rm -T -e TEST_RUN_ID=$ID --entrypoint php tools tools/bin/contracts doubles --owner=school

# 5. Слои и стиль
$T run --rm -T --entrypoint bash tools -c 'cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress'
$T run --rm -T --entrypoint bash tools -c 'tools/vendor/bin/pint --test && tools/vendor/bin/pint --test $(grep -l "^<?php" tools/bin/*)'   # весь код (pint.json)

# 6. Если затронуты миграции/роли: чистая установка всех схем (одноразовая БД)
#    bash tools/tests/db-clean-install.sh   (см. .github/workflows/tests.yml job db-clean-install)

# Уборка: только свой compose-проект
$T -p edufy-task --profile db down -v
```

Те же проверки выполняет CI (`.github/workflows/tests.yml`): `impact` выбирает сервисы, `isolation`/`service-suites`
— только выбранные, `workspace`, `contracts` (check + export --check + compat N/N-1 + doubles), `quality` (deptrac + static-arch + pint
всего кода), `test-contours` (resource guard), `ci-negatives` — всегда. Ни один обязательный job не имеет
`continue-on-error`.

## 3. Отчёт агента

1. Изменённые границы: пути, `service.json` (provides/consumes), контракты (`compat` вывод), объекты БД, регистрации.
2. Миграции: только своя schema; совместимость с уже установленными базами; откат.
3. Идемпотентность и неопределённый исход (для новых команд wire: `operation_id`, retention, reconcile).
4. Tenant/security: scope, авторизация (fail-closed), секреты не в Git/логах.
5. Проверки: команда → exit → counts. no-tests/skipped/deferred перечислить отдельно, не как PASS. Что не запускалось и почему.
6. Межсервисные связи: актуальные `service.json` и `contracts/**/operations.json` (`ports[]`, включая
   `unavailable_adapter`); производная проверка `contracts check` и отсутствие дрейфа `contracts export --check`.
   Тесты — в `architecture/ledger/test-migration.json`, проверка `tools/bin/test ledger`.
7. Откат: `git revert <sha>`; для контракта — восстановить N-1 схему; для миграции — только новой миграцией вперёд в
   установленных базах.

## 4. Откат

| Что | Как |
|---|---|
| Код модуля/приложения | `git revert <sha>` (один коммит на задачу) |
| `composer.json` + lock | revert обоих файлов вместе; `workspace check` (W6) |
| Контракт | revert схемы; `contracts compat` против предыдущего релиза = 0 breaking |
| Миграция в установленной базе | новая миграция вперёд; `down` — только в одноразовых БД тестов |
| CI-правило | revert workflow вместе с правилом; isolation/resource gates не снимаются |
