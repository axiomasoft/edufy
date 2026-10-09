# Пакет ревью — волна A (A5.2 / конец A), по `grok/review.md`

- **Волна:** A (P0, A2.1–A2.5, A3.1–A3.2, A4.1–A4.2, A5.1–A5.2). Статус: `ready_for_review` (Grok себе `done` не ставит).
- **Base:** `e1fe53d9` (родитель P0; план ADR-006 `2d14039e`). **Head:** коммит A5.2 (`status.json` → `iterations.A5.2.head`).
- Сводка (решения, проблемы, безопасность, непроверенное, чек-лист): `grok/wave-A-summary.md`. Факты по итерации: `grok/results/<ID>.json`.
- Отложенный гейт **A2.5** (DEVIATION, разрешено владельцем) проверяется в этом же ревью.

## 1. Изменённые пути по итерациям

| ID | Коммит | Объём | Основные пути |
|---|---|---|---|
| P0 | fd98017f | 23 файла | tools/{composer.*,bin}, docker/compose.tools.yaml, architecture/manifests/private-packages.json, .github/workflows |
| A2.1 | 16d44417 | 1056 | packages/{kernel,runtime,testing}, Modules/** (renames), tests/**, architecture/ledger/hybrid-progress.json |
| A2.2 | 02fa766c | 2473 | modules/<service>/<Module>/** (git mv + composer.json), tests/**, architecture/ledger/test-migration.json |
| A2.3 | 8562b7fc | 267 | apps/<15>/** (service.json, composer.json/lock), tools/bin/{workspace,manifest,isolation,image,new-service,new-module}, docker/app.Dockerfile |
| A2.4 | d276c8dd | 537 | modules/{ai,commerce,moderation,notifications,identity,files,platform}, apps/*/bootstrap/catalog, packages/runtime |
| A2.5 | f280a3ed | 1044 (−379k строк) | modules/{school,community,content,academy,government,public}, удалены app/, bootstrap/, config/, routes/, scripts/hybrid, architecture/{composition,authority} |
| A3.1 | 6570885d | 148 | modules/*/database/migrations, packages/runtime (схемы, framework-таблицы), tools/bin/db, tools/tests/db-clean-install.sh |
| A3.2 | a9fff49b | 17 | tools/bin/db (роли, grants, matrix, maintenance), packages/runtime (worker hygiene), modules/school (purge-триггер), modules/ai |
| A4.1 | 71a1ab00 | 77 | tools/bin/test, packages/testing, apps/*/tests + phpunit.xml, docker/compose.tools.yaml (test) |
| A4.2 | e9de9952 | 36 | tools/bin/test (trace), packages/testing (AssertsRunIsolation), modules/school (020139/020140), tools/bin/workspace (W9) |
| A5.1 | 144bf02e | 588 | contracts/**, packages/wire, apps/*/service.json (provides/consumes), modules/school (HttpTerritoryReader), tools/bin/contracts |
| A5.2 | head | см. results/A5.2.json | tools/bin/impact, tools/bin/contracts (compat), tools/deptrac, tools/tests/{ci-negatives,service-suites}.sh, tools/tests/{lib,static-arch}, .github/workflows/tests.yml, docs/03_Dev/{Agent_Task_Envelope,Service_Monorepo_Standard,Test_Strategy}.md, contracts/README.md, architecture/manifests/{foundation-crosswalk,requirement-transitions}.json, architecture/ledger/test-migration.json |

Контракты/схемы/`service.json`: созданы в A5.1 (215 операций, 43 события, все draft, `implemented_in` пуст); в A5.2 только README
(compat, provenance). `service.json` 15/15: `provides` = операции владельца, `consumes` ⊆ provided (contracts check).

## 2. Точки проверки (review.md, A5.2 / конец A) и как воспроизвести

| Точка | Где | Команда | Последний результат |
|---|---|---|---|
| Owner schemas + роли (матрица под LOGIN) | A3.1, A3.2 | `bash tools/tests/db-clean-install.sh` | 36/36 (A3.2); матрица 824 проверки, 0 miss; 3 инъекции ловятся |
| V3 integration suite | A4.1 | `tools/tests/service-suites.sh <s>` / `tools/bin/test module <M> --suite integration` | A5.2: 15/15 сервисов, 93 suite: 50 passed, 37 no-tests, 6 skeleton, 0 failed |
| Runner negatives | A4.1, A4.2 | `tools/tests/test-runner.sh`, `tools/tests/module-independence.sh` | 18/18 (+N10b/N10c: пустой discovery без `suites_absent` = failed), 42/42 |
| Полная разметка связей, provides/consumes | A5.1 | `php tools/bin/contracts check`, `contracts doubles`, `contracts-negatives.sh` | 0 ошибок (215 ops, 43 events, 5763 ledger-ссылки размечены + 1 client call = 5764); doubles 1582 вызова 0 ошибок; negatives 20/20 |
| Блокирующий impact CI | A5.2 + A-review-fix | `tools/tests/ci-negatives.sh` | 45/45 (B1 чужой импорт + позитивный контроль + 6 негативов isolation-gate, B2…B7, B8 container sweep, B9 ci-gate) |
| A2.5 (отложенный) | A2.5 | `tools/bin/isolation` ×15 + `isolation-gate.php`; `tools/bin/image build/inventory` | на чистом clone было 14/15 (F3, school); после A-review-fix 15/15 на свежем clone; образы 15/15 и роли 55/56 — A2.5; school перепроверен в A-review-fix |
| Container sweep (F2d) | A-review-fix | `tools/tests/container-sweep.php <s>` ×15 (в `service-suites.sh`) | 15/15 OK, binding 0; `container-sweep.known.json` пуст (R2 выполнено) |

Прочие прогоны A5.2: workspace check OK, manifest --check OK, workspace negatives 15/15, compat vs 144bf02e 215/215 ops + 43/43 events 0 breaking,
deptrac 0 нарушений (1673 в baseline), static-arch 8 правил 0 failed, wire phpunit 13 тестов/819 assertions, ledger violations 0, pint на всём коде — PASS (после коммита массового форматирования).

## 3. Не выполнено / blocked

- GitHub Actions: draft PR #14 (https://github.com/axiomasoft/edufy/pull/14) открыт; run 37988884854 — все jobs завершены за 2 с без runner (steps=[], runner_id=0), так же падает **каждый** run репозитория с 2026-10-03, включая main. Причина на уровне аккаунта/организации (billing / spending limit / политика Actions); текст аннотации токеном не читается (403). Нужен владелец.
- Образы: полный цикл 15 образов + 56 ролей не повторялся после A2.5; в A5.2 — только school: inventory 0 нарушений, роли 4/4, контракты в образе.
- A-review-fix раунд 2: R1/R2/pint/PR решены владельцем 2026-10-09; T5 и T3a выполнены; draft PR и прогон Actions — `results/A-review-fix.json` → `actions`.
- db-clean-install в A5.2 не перезапускался (изменений БД нет); последний — A3.2 36/36.
- Ни один межсервисный endpoint не привязан; бизнес-сценарии — B/C. Ревью Codex по A2.3 не было (принято владельцем).

## 4. Состояние сервисов

15 apps: workspace OK, isolation 0, boot/component зелёные; авторизация identity/school/government fail-closed (B2.1); community без chatom,
роль realtime не стартует (C5.2); **межсервисные** порты → `Unavailable` (fail-closed). Kernel-порты после A-review-fix: `EventBus`/`EventRegistry`/`AuditPort` → runtime `Unavailable` (`pending:B1.1`),
`StateMachinePort` → `Edufy\Runtime\StateMachine\NamedStateMachine` во всех 15 сервисах (R2), sweep known = 0. Tenant/FSM/ancestry SQL guards — chassis (`packages/runtime`), действуют в каждом сервисе со схемой (14; R1/T5), доменные исключения у владельцев.
`structure_ready` = false ×15 до приёмки.

## 5. Ledger

- `hybrid-progress.json` → `runtime_links.a5_1`: каждая межсервисная ссылка размечена api | event | K1 | K2 | removed | blocked; blocked 122
  (AzGuard 74 → B2.1; callbacks 27 → B4.1/B4.2/C4.1/B2.1; чужой SQL 19 → C-владельцы; retention 2 → B4.1). A1-ledger (code-links/data-links) не менялся.
- `test-migration.json`: 454 файла — moved 15, obsolete 19, replaced_by 21, pending 399 (B1.1…D2.1), violations 0; A5.2 добавил раздел `a5_2` (34 файла).

## 6. Откат

- Код: `git revert` коммитов в обратном порядке (A5.2 → … → P0); каждая итерация — один коммит; force push не нужен. A5.2 откатывается
  отдельно без влияния на runtime (tools/CI/docs/ledger).
- БД: все прогоны на disposable PG16; dev .env/dev DB не трогались → откат данных не нужен. Существующие установки не мигрировались.
- Образы/деплой: ничего не публиковалось и не деплоилось; локальные образы итераций удалены после проверки.
- Пины: `superseded_pins` в `private-packages.json` (P0-пины) — для возврата `fetch-private`.

## 7. Результат ревью

Заполняет Codex/владелец: `accepted` / `needs_changes` / `blocked` + предел проверки — в `iteration.md`, `status.json`, `handoff.md`.
