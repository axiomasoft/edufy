# Стабильность исполнения — причины падений A/B и меры (2026-10-11)

Разбор перед волной C: почему итерации A/B регулярно падали или краснели в CI после push,
и что закреплено в инструментах. Код мер — `tools/bin/gate`, `tools/bin/doctor`,
preflight в `tools/bin/image build`.

## Причины (по убыванию вреда)

| # | Причина | Доказательства | Мера |
|---|---|---|---|
| 1 | **Диск общего box заполняется.** Docker на `vfs`: каждый слой — полная копия, образ сервиса ≈6 GiB; каждая пересборка base тегирует новый `edufy/base:<id>`, старые не удаляются; чужие проекты (AzGuard/Chatom) держали контейнеры/тома | A2.5 (handoff: vfs build cache заполнил диск), B1.1 (роли из образов только 4/14 сервисов — «кончилось место»), 2026-10-11: overlay 126G, 0 свободно, `/var/lib/docker/vfs` 87G, 6 устаревших тегов base; `git fetch` падал `cannot lock ref` (запись ref на полный диск) | `tools/bin/doctor disk` (порог `EDUFY_MIN_FREE_GB`, по умолчанию 15, exit 75), preflight в `image build` и в начале/перед suites в `gate`; `tools/bin/doctor prune` удаляет только объекты с labels Edufy (остановленные контейнеры, dangling, устаревшие `edufy/base:<id>`, тома проектов `edufy-*`; `--service-images`, `--projects` — явно) |
| 2 | **Локально ≠ CI: устаревшие зеркала path-пакетов** в `apps/<s>/vendor`. Reference path-пакета в lock — хэш `composer.json`, а не исходников, поэтому `composer install` не обновляет копию изменённого модуля/chassis | gate run 1 на неизменённом `32f3ac01`: isolation 12/15 FAIL локально (`Edufy\Kernel\Tenancy\TenantKey` unknown), при зелёном mirror CI; после удаления зеркал — PASS. handoff A3.1: «editing modules/ requires re-sync» | `gate` удаляет `vendor/edufy`, `vendor/axiomasoft` перед install — как свежий checkout CI |
| 3 | **CI-проверки впервые исполнялись после push**, а локально — только scoped. Actions на axiomasoft не стартовали с 2026-10-03 (billing), долг накопился к B5.1 | mirror runs 38137432845 (15/23 fail), 72d82c68 (18/20), 38142682020 (19/19): lock independence, isolation shadow deps (CDA), deptrac +11, negatives с устаревшей диагностикой, нет fetch Chatom, fixture-owner apps | `tools/bin/gate` перед каждым push: те же команды и тот же PHP 8.5 image, что jobs workspace/locks/contracts/ledger/quality/negatives/isolation (+`--suites`) по impact |
| 4 | **Дрейф lock-файлов**: неограниченный `composer update` подтягивал новые upstream релизы; pin `edufy/wire` дал churn 15 locks | B5.1-ci-fixes: paratest 7.26.0→7.26.1 в lock-independence; A5.1-10 | lock-independence обновляет только `edufy/*`, `axiomasoft/*` (B5.1); gate: `composer validate --strict` по impacted apps + independence при изменении composer.* |
| 5 | **Проверки, молча не проверявшие ничего / устаревшие negatives** | A5.2: static-arch с A2.2 смотрел в несуществующий `Modules/`; A2.4: workspace-negatives все errored; B5.1: N9/N10/B7 ждали старый diagnostic | gate гоняет ci-negatives + workspace-negatives при изменении `tools/`, `.github/`, `docker/` |
| 6 | **Окружение и прерывания**: readiness Postgres по сокету раньше TCP, `*.invalid` резолвится в proxy (зависание), прерванные прогоны (approval card, правка скрипта во время прогона, лимиты сессии), SSH clone | B5.1-ci-contours (exit 255 bfixgovsplit), A4.1 (198.18.0.1), B5.1-ci-fixes environment_failures | gate: свой Compose project `edufy-gate-<run>`, `down -v` по trap даже при прерывании; остатки прерванных прогонов — `doctor prune --projects` |
| 7 | **Pint** на изменённых файлах краснел после push | 333e7efe (массовый reformat), pint-коммиты A/B | gate: `pint --test` по изменённым PHP и `tools/bin/*` |
| 8 | **Gate не покрывал job «DB clean install»** (provision + migrate всех схем + `db verify` V1–V6) | C5.1: gate PASS, suites ×15 green, но mirror run 38164174402 красный — новая таблица `mod_prescreen_verdicts` без записи в `data-ownership.json` (V1). Suites мигрируют по одному сервису и catalog не сверяют | fix 8ad83d51; gate шаг 12 `db` (`tools/tests/db-clean-install.sh` с тем же env, что CI) при изменении миграций, `data-ownership.json`, `tools/bin/db`, `packages/*` |

## Порядок работы (с C5.1)

1. Перед итерацией: `php tools/bin/doctor disk`; при нехватке — `php tools/bin/doctor prune` (и `--service-images` после image-циклов).
2. Перед каждым push: `tools/bin/gate` (база — merge-base с upstream); для изменений поведения сервиса — `tools/bin/gate --suites`; финальный push итерации — один `tools/bin/gate --full`. Docs-only — быстрый путь gate. Красный шаг исправляется по причине, не обходится; timeout шага (exit 124) — разбор зависания, не повтор.
3. Push: `bash storage/hybrid/mg.sh push mirror HEAD:feat/edufy-hybrid-2026-10-08`; fetch тоже через `mg.sh` (зеркало private, анонимный fetch даёт 403). Сверить удалённый SHA, дождаться зелёного ci-gate.
4. После image-циклов: `php tools/bin/doctor prune --service-images`.
| 10 | **Gate висел 3 ч** (C1.2): полный gate по 15 сервисам без лимита, повторялся на каждом куске | C1.2, сообщение владельца о расходе токенов | per-step timeout, `--full` один раз за итерацию, `--only`/`--dry-run`, docs fast path (plan-audit 2026-10-14) |
| 9 | **Flake larastan boot в isolation**: `testbench-core/laravel/bootstrap/cache/packages.php` отсутствует в `tools/vendor` | C1.1 gate g2206423792966: isolation-ai FAIL (general error, 0 errors), повтор того же шага отдельно — OK | пока повтор шага; если повторится — gate прогревает/пересоздаёт testbench cache перед isolation (предложение P15) |

Gate не заменяет CI: ci-gate остаётся единственным required check; gate лишь не даёт пушить то, что CI гарантированно покрасит.
Не автоматизировано: build cache (README §7 запрещает global prune; на 2026-10-11 он 0.3 GiB).

## PHPStan parallel worker crash (2026-10-15)
- Symptom: isolation/isolation-gate fails with general error "Child process error (exit code 1): while running parallel worker" and no file findings (seen in ai, community, school; e.g. negatives control g042830891130).
- Fix: `tools/bin/isolation` retries PHPStan once single-process (`parallel.maximumNumberOfProcesses: 1`) only when every reported problem is a crashed worker and there are zero file findings (`isolationWorkerCrash`). Real findings or other general errors are never retried. The retry is printed on stderr and stored as `phpstan.retry` in the isolation report.

## Gate DB step on --only (2026-10-15)

Симптом: каждый `gate --only` гонял `db_clean_install` (~11 мин из ~17), т.к. diff против базы итерации всегда содержит
миграции ветки. Фикс в `tools/bin/gate` (`db_needed`): для `--only` schema-входы считаются против запушенного ref
(`@{push}`, CI его уже проверил) и только для выбранных сервисов (через `tools/bin/impact`); глобальные входы
(packages/, tools/bin/db, clean-install script, data-ownership.json) запускают шаг всегда. `--full` — всегда.
Проверка `--dry-run`: tools-only diff → `db: skipped`; временная миграция commerce при `--only=commerce` → db,
при `--only=academy` → skipped; `--full` → db.
Уточнение (2026-10-15): из каталогов `apps/<svc>/bootstrap/catalog/` триггер — только `data-ownership.json`; `capabilities.json`/`modules.json` db не запускают.

## Docker storage driver (2026-10-15)
vfs → fuse-overlayfs (overlay2 impossible on the overlay root). Container start 4 s → 0.5 s, 30 GB vfs data removed.
dockerd runs as `sudo dockerd` with `/etc/docker/daemon.json` `{"storage-driver":"fuse-overlayfs","group":"box"}`;
after a dockerd restart rebuild `edufy/tools:local` (`docker compose -f docker/compose.tools.yaml build tools`).

## Unavailable capability chains (2026-10-15)
U3/U5/U6 each needed 5–40 test runs to discover capabilities one by one. `tools/bin/capabilities path <svc> <start>`
walks the static call graph (OwnerAdmission::require ids, resolve/app/property/static edges, interface → impls,
Unavailable adapter ids, DB::table owners) and `--enable` flips the owner set once. Check: for
commerce.reservations.capture it lists exactly the 8 capabilities U3/U3c discovered over 8 runs.
