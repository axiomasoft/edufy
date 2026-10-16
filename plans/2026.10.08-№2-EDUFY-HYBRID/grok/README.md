# Передача разработки Grok Code — редакция 4

> Режим исполнения изменён владельцем 2026-10-16: текущий вход —
> [orch/README.md](../orch/README.md), очередь — orch/QUEUE.json/STATE.json.
> Этот файл сохраняет исходные задачи и технические ограничения. Grok-only
> routing, one-unit-per-user-session, ручная пауза перед C6.2/D4.1 и blanket
> cadence тяжёлых прогонов заменены правилами orch/README.md и orch/CHECKS.md.
> Один worker исполняет одну часть; координатор автоматически продолжает весь
> разрешённый план через групповые независимые review. Acceptance не ослабляется.

Дата: 2026-10-09. Это **единственная текущая исполнительная инструкция** для
всего остатка гибридной программы. Реализует Grok, независимую проверку
результата делает Codex. Публикация продукта и production deploy не входят.

Редакция 4 меняет **механизм** изоляции по
[ADR-006](../../../docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md):
вместо одного Laravel root с компилятором замыкания исходников — отдельное
тонкое Laravel-приложение на сервис в `apps/<service>/` над модулями-пакетами
`modules/<service>/<Module>/`. Цели, карта владельцев, данные и протоколы
плана №2 не меняются. Общий стандарт, по которому строится структура:
[Service_Monorepo_Standard.md](../../../docs/03_Dev/Service_Monorepo_Standard.md).

## 1. Откуда продолжать

Ветка `feat/edufy-hybrid-2026-10-08`, работай от её HEAD. Порядок чтения:
`AGENTS.md` → `plans/ACTIVE.md` → этот файл → `../status.json` →
текущая итерация в `01-A.md`/`02-B.md`/`03-C.md`/`04-D.md`. Для протоколов —
`../contracts.md` (кроме R1, заменённого ADR-006) и `wire.md`; для поправок —
`../architecture-verification.md` (V1–V7). По модулю — его `CONTEXT.md`.

Не являются заданиями: `execution/**` (LIVE, leases, STOP, cheap-models,
прежние A2 detail/review), `artifacts/**`, `waves/*.md` (только контекст фаз),
прежние редакции этого пакета в Git.

## 2. Фиксированные решения (не пересматривать)

1. Один Git-репозиторий. **15 сервисов = 15 приложений** `apps/<service>`
   (14 владельцев + `admin` BFF) по `architecture/manifests/profiles.json`.
   21 модуль распределён ровно один раз; страны/школы/кружки — данные.
2. Модуль — Composer path-пакет в `modules/<service>/<Module>/` и принадлежит
   только своему сервису. Приложение требует только свои модули и `packages/*`.
   Бизнес-код между сервисами не переиспользуется и не копируется.
3. `packages/*` — технический chassis (`kernel`, `runtime`, `testing`, позже
   `wire`, `outbox`) без доменных понятий; не требует модулей.
4. Внутри сервиса — PHP-вызовы через `Contracts/` модуля. Между сервисами —
   versioned HTTP и события по схемам `contracts/<owner>/`; adapter пишет
   consumer в своём модуле. Общих PHP-пакетов бизнес-DTO нет.
5. Одна PostgreSQL 16: schema и LOGIN-роли на сервис, отдельный migrator.
   Бизнес-SQL исключения только K1 (Identity canonical reference) и K2 (Files
   binding). Нет межсервисных FK/view/JOIN, broad grants, foreign ORM.
6. Outbox/inbox/audit — локально в транзакции владельца; транспорт — schema
   `integration` с узкими функциями; RabbitMQ/Kafka/Kubernetes не вводить.
7. Образ на сервис из одного `docker/app.Dockerfile` (`ARG SERVICE`), в build
   stage только свои каталоги; роль процесса — команда контейнера.
   `APP_RUNTIME`, receipts, launch controller, native authority, source
   compiler **выводятся из эксплуатации** и не дорабатываются.
8. Government владеет jurisdiction; школьная копия не авторизует. Commerce
   владеет деньгами; AI — durable intent/reserve/capture/release. Mandatory
   prescreen до exposure; optional AI не блокирует crisis.
9. Library/Tutoring — честные каркасы; University не создаётся. SocKit
   (FOUNDATION P5.5) устанавливается настоящий — доступ у Grok есть; fake
   driver в production запрещён и не закрывает C5.2.
10. Существующие use cases получают transport boundary; новый продукт,
    переписывание UI и новые кабинеты не входят.

Если шаг требует решения вне этого списка (новая межсервисная связь, новое
SQL-исключение, перенос модуля между сервисами, бизнес-понятие в chassis) —
остановись на этом шаге, запиши вопрос в `iteration.md` и продолжай другую
независимую итерацию. Не выбирай архитектуру сам.

## 3. Состояние на входе редакции 4 (история, 2026-10-09)

Текущее состояние — только `../status.json` (`next_iteration`, `iterations.<ID>.status`) и голова `../handoff.md`.


| Есть | Нет / не считается выполненным |
|---|---|
| A1: 21 модуль → 15 сервисов, ledger `architecture/ledger/{code,data}-links.json`, data ownership, budgets, FOUNDATION crosswalk | Ни одного `apps/<service>`; модули ещё в `Modules/`, один root |
| `packages/kernel` (classmap) и `packages/contracts/*` (переходные PHP-интерфейсы) | Composer-пакеты chassis/модулей |
| `docker/php/Dockerfile` с базой `serversideup/php:8.5-fpm-nginx@sha256:1859…` | Образы сервисов, роли БД, owner migrations |
| Прежний A2: `app/Runtime`, `scripts/hybrid`, manifests composition/launches/artifacts — **legacy** | 0/15 сервисов изолировано; A3–D4 не выполнялись |

Числа прежнего A2 (0/15 closures, 0/56 pairs, 0/112 boots) — история
отменённого механизма; новые acceptance-числа задаются итерациями ниже.

## 4. Итерации и порядок

| Документ | Итерации (по порядку) | Итог |
|---|---|---|
| [01-A.md](01-A.md) | P0, A2.1, A2.2, A2.3, A2.4, A2.5, A3.1, A3.2, A4.1, A4.2, A5.1, A5.2 | Workspace, 15 изолированных приложений, БД/роли, тестовые контуры, контракты и CI |
| [02-B.md](02-B.md) | B1.1, B1.2, B2.1, B2.2, B3.1, B3.2, B4.1, B4.2, B5.1 | Транспорт, Identity/K1, Files/K2, Platform, Notifications |
| [03-C.md](03-C.md) | **C5.1**, C1.1, C1.2, C2.1, C2.2, C3.1, C3.2, C4.1, C4.2, C4.3, C5.2, C6.1, C6.2 | Продуктовые владельцы; Moderation первым |
| [04-D.md](04-D.md) | D1.1, D2.1, D2.2, D3.1, D3.2, D4.1 | Репетиции, отказы, нагрузка, релизы, восстановление |

Всего **40 итераций**. Выполняй строго в этом порядке, кроме явно
разрешённого: пока ждёшь review в точке §6, можно выполнять следующую
итерацию той же волны, если её зависимости не включают ожидающую.
Следующая волна начинается только после принятия предыдущей (Codex) **или явного
GO владельца**, записанного в `../status.json` → `owner_authorization`
(так начаты B и C).
Справочники: [wire.md](wire.md) (с A5), [commands.md](commands.md),
[review.md](review.md), [unfinished-notes.md](unfinished-notes.md).

## 5. Рабочий цикл одной итерации

1. **Старт.** `git status`, `git rev-parse HEAD`; посторонние изменения не
   трогай. Перепиши `grok/iteration.md` по шаблону §8 (один текущий файл).
2. **Реализация.** Выполни шаги итерации по порядку только в её путях.
   Новые классы — в существующих слоях модуля по его паттернам и `CONTEXT.md`.
   Adapter принадлежит consumer, схема — владельцу.
3. **Ledger.** Каждая затронутая запись `architecture/ledger/code-links.json`/
   `data-links.json` получает disposition в `architecture/ledger/hybrid-progress.json`
   (создаётся в A2.3): `kernel`, `local`, `api`, `event`, `K1`, `K2`, `removed`,
   `pending:<iteration>`, `blocked:<reason>` + путь фактического кода/теста.
   Исторические записи A1 не правь ради PASS; новая найденная связь получает ID.
4. **Проверки.** Запускай только то, что требует изменение, — матрица в
   [plan-audit.md](plan-audit.md#матрица-проверок); по ходу работы
   `tools/bin/gate` (impact-scoped, без suites) или прямой `tools/bin/test module
   <M> --suite <s>` для правимого модуля; `tools/bin/gate --dry-run` показывает, что
   будет запущено. Плюс специфичные проверки итерации из её раздела. Мутации БД/файлов —
   только через TestResourceGuard и одноразовый `TEST_RUN_ID`. Skip, пустой
   discovery, fake и лабораторный стенд не дают business/integration PASS.
5. **Ошибки.** Исправь причину, повтори затронутую проверку. После двух
   одинаковых неудач запиши точную причину и смени способ в тех же границах.
   Недоступный внешний вход (пакет, credentials, registry) — `blocked` с
   именем входа; продолжай независимую работу.
6. **Фиксация.** Обнови `iteration.md`, `grok/results/<ID>.json` (≤1 MiB, только
   counts/digests/exit codes/краткие excerpts), `../status.json`, `../handoff.md`.
   До review статус итерации `ready_for_review`, после — `done`.
7. **Commit/push.** Итерация может состоять из нескольких логических commits
   (правило владельца 2026-10-11: push после каждого готового куска); каждый
   push — с зелёным `tools/bin/gate` (exit 0; `--suites` при изменении поведения
   сервиса), **последний push итерации — после одного `tools/bin/gate --full`**.
   Docs/plan-only commit: gate сам выбирает быстрый путь (только JSON), см.
   [stability.md](stability.md). Обычный fast-forward push, сверка
   удалённого SHA. Не force-push, не merge в main, не deploy.
8. **Уборка (правило владельца, 2026-10-11).** После каждой итерации (или группы шагов
   внутри неё): `php tools/bin/doctor disk` (до) → `php tools/bin/doctor prune --projects`
   (Edufy-labelled test containers/images/volumes, старые `edufy/base:<id>`, dangling) →
   build cache (`docker builder prune -f` — только build cache, разрешено владельцем 2026-10-11, см. §7) → временные clones (`/tmp/edufy-*`,
   `storage/hybrid/lockcheck-*`) и старые логи gate (`storage/hybrid/gate*/` кроме последнего
   прогона) → `php tools/bin/doctor disk` (после). Свободное место до/после — в отчёте итерации.
   Pinned upstream images, `edufy/base:runtime`, `edufy/tools:local` и чужие объекты не трогать.

9. **Экономия ресурсов агента (правило владельца 2026-10-11).**
   - Один полный `gate --full` на итерацию; промежуточно — impact-scoped `gate`,
     `--only=<s>` или прямые `tools/bin/test`. Никогда два gate/suites параллельно
     на одном box (общий диск и Docker).
   - Шаг gate ограничен `EDUFY_GATE_STEP_TIMEOUT` (1800 с, suites/db ×2); timeout =
     FAIL (exit 124) — разбирай причину, а не перезапускай вслепую. Другие долгие
     команды запускай с `timeout`.
   - Checkpoint: `storage/hybrid/<ID>/progress.md` (ignored) — сделанные шаги,
     коммиты, последний gate run, следующий шаг; обновляй после каждого куска,
     при возобновлении читай его первым, не повторяй зелёное.
   - Вывод короткий: `tail`/exit/counts, полные логи — в `storage/hybrid/gate/<run>/`.
   - CI после push опрашивай раз в ~5 минут (`gh run view`/`mg.sh`), не чаще.
   - Уборка §5.8 и `doctor disk` — после каждой итерации; свободное место в отчёте.
   - DB clean install (2026-10-15): в `gate --only` шаг `db` идёт, только если diff против
     запушенного ref (`@{push}`) задевает миграции, `database/`, каталоги `apps/<svc>/bootstrap/catalog/data-ownership.json` (не capabilities/modules),
     `apps/<svc>/composer.lock` выбранных сервисов или глобальные входы схемы (`packages/`, `tools/bin/db`,
     data-ownership.json); иначе лог `db: skipped, no schema changes`. `--full` (финальный pre-push) — всегда.
   - Локальные тесты сервиса (2026-10-15) — только `php tools/bin/test <service> [filter]` с хоста: синхронизирует
     path-пакеты в `apps/<svc>/vendor` (rsync; изменённый composer.json пакета → composer install) и гоняет integration
     всех модулей сервиса на одноразовом PostgreSQL. Прямой `tools/bin/test module` без синка даёт устаревший vendor.

Generated stages, vendor, Docker/OCI, scan output — только в ignored
`storage/hybrid/<ID>-<run>/` или в каталогах, перечисленных в `.gitignore`.
Каталог `../artifacts/` игнорируется целиком: **новые результаты туда не
писать** — они не попадут в Git и review. Не использовать `git add -f`.

### Шаг 0 и постоянные обязанности (обязательно, 2026-10-15)
Перед первой единицей любого пункта — Step 0 из [units.md](units.md): подсчёт строк `pending:<ID>` и группировка по
корневой причине (чужие модели в общих хелперах, отсутствующие двойники, выключенные цепочки capability, отсутствующие
контракты); порядок единиц: общие причины → функциональность → закрытие; список нужных двойников/контрактов заранее;
честные оценки. Постоянно: наблюдение (диск, зависшие процессы, длительность gate, журнал сбоев); после каждой единицы —
одна строка оптимизационного разбора в perf-plan.md; каждый сбой — сразу в отчёт с системным исправлением.
Сводный чек-лист уроков волны C — units.md § «Wave C lessons checklist».

### Правило сессии (2026-10-15)

One unit per session ≤25 min; `--full` runs detached (`nohup`, log to `storage/hybrid/gate/`), never awaited in-session;
next session reads its result. Список единиц — [units.md](units.md).
Решение владельца 2026-10-16: `/workspace` относился к окружению Grok bot.
Путь отдельного detached worktree задаёт [execution-config.json](execution-config.json):
`full_gate.worktree` относительно корня актуального основного репозитория.
На текущей машине это `/home/vostrikov/projects/edufy-fullgate`; создание `/workspace`
и изменение разрешений окружения не нужны. Старое требование фиксированного пути
заменено этим конфигом; остальные требования full gate сохраняются.

Перед запуском вычисли абсолютный путь из конфига, проверь `git worktree list
--porcelain` и процессы с этим cwd: живой gate/worktree не удалять, второй gate
не запускать. Добавь worktree командой `git worktree add --detach <configured-path>
<implementation-sha>` и скопируй `.private` **из актуального основного репозитория**
в `<configured-path>/.private`. Это должна быть копия каталога, не symlink:
контейнеры монтируют только worktree. `tools/vendor` установит сам gate.
Из detached worktree запусти `nohup bash tools/bin/gate <base> --full` с логом в
`storage/hybrid/`, сохрани PID и наблюдай результат по действующим разрешениям
сессии. Только завершённый PASS считается PASS. После чтения/разбора результата
сохрани доказательства в основном репозитории и убери завершённый worktree
через `git worktree remove --force <configured-path>`.

## 6. Независимое review (Codex)

Решение владельца 2026-10-14 (PA2): review C6.2 и D4.1 проводит Codex на локальном компьютере владельца по review.md; на этих гейтах агент готовит пакет review и промпт Codex и останавливается. Входные документы короткие: история — `handoff-history.md`, `status-history.json` (PA3); impact мапит `architecture/**` на сервис-владельца, полный набор — если владелец не определён (PA1).

Точки: **A2.3** (workspace/шаблон до массовой работы), **A2.5** (физическая
изоляция 15 сервисов), **A5.2** (конец A), **B5.1**, **C6.2**, **D4.1**.
Grok не выставляет себе `done` в этих точках. Протокол и лимит циклов —
[review.md](review.md).

## 7. Переносимость и внешние входы

- Абсолютные пути машины Codex, `/opt/azguard`, `/opt/chatom`, старые
  stage3/inputs-8e2ebb и удалённый scratch не являются входами.
- Private пакеты AzGuard (`azguard-core`, `azguard-context`) и Chatom
  получаются по закреплённому commit (P0). AzGuard нужен identity, school,
  government, moderation; Chatom — community; SocKit — community (C5.2).
  **У Grok есть доступ ко всем сторонним и private пакетам** (подтверждено
  владельцем 2026-10-09), поэтому отсутствие пакета не является ожидаемым
  blocker: получи пакет, закрепи точный commit/версию и продолжай. `blocked`
  допустим только при фактическом отказе доступа с текстом ошибки.
- Секреты только из окружения/CI; в Git, логах и образах их нет.
- Docker: удалять только объекты с labels своей итерации; global prune
  (`docker system|image|container|volume prune`) и смена default builder
  запрещены; исключение — `docker builder prune -f` в уборке §5.8. Три остановленных BuildKit-контейнера Codex
  (`grok/cleanup.json`) не трогать.

## 8. Шаблон `iteration.md`

```markdown
# <ID> — <название>
base: <sha>  head: <sha>  status: in_progress | ready_for_review | done | blocked
paths: <фактически изменённые>
ledger: <ID/диапазоны и dispositions>
checks: | команда | exit | counts (pass/fail/skip) |
not_run: <что не запускалось и почему>
blocked: <вход, кто может дать>
decisions_needed: <вопросы вне §2, если есть>
rollback: <как откатить>
```

## 9. Покрытие исходных требований

Аудит `audits/2026-10-08-audit-1.md` (27 разделов) оценён в `../evidence.md`.
Механизм композиции раздела 6 выбран в пользу его варианта 2 («тонкие
entrypoints с общими библиотеками»), усиленного отдельными `composer.json`.

| Разделы аудита | Где исполняется |
|---|---|
| 1–6 исходники, уровни, карта, kernel, repo | A1 (done), P0, A2.1–A2.3 |
| 7 providers/caches/lifecycle | A2.3–A2.5, D3.1 |
| 8 владение/DB/атомарность | A3.1–A3.2, B1–B3, D2.1 |
| 9 Government | C1.2, C2.1–C2.2 |
| 10 School/Academy/University, `school_id` | C1.1, C3.1–C3.2, B4.1 (typed scopes) |
| 11 Docker/сеть/образы | P0, A2.3, A2.5, D3.1–D3.2 |
| 12 local/API/events | A5.1, wire.md, B1, все C |
| 13–15 транспорт/outbox/порядок | B1.1–B1.2; RabbitMQ осознанно отложен (ADR-005/006) |
| 16 tenant/auth/service-to-service | B2.1, A3.2, wire.md, D2.1 |
| 17–18 admin, workers, scheduler | C6.2; B1/B5/C2/C4/C5; D3.2 |
| 19 нагрузка и измерения до/после | A2.2 (baseline legacy), A2.5 (boot per service), D2.2 |
| 20 миграции/релизы/rollback | A3.1, D3.1–D3.2 |
| 21 Files/Notifications/Billing/AI | B3, B5.1, C4.1–C4.2 |
| 22–24 правила, CI, агенты | A5.2, D1.1, Standard §10–12, этот цикл, review.md |
| 25–27 этапы, готовность, открытые вопросы | вся A–D, ledger, D4.1 |

Поправки: **V1/V2** — структурно A2.3–A2.5 и D3.1; **V3** — A4.1; **V4** —
B2.1; **V5** — A3.2, B2.2, B3.2, D2.1; **V6** — B1, B5.1, C4.2, D2.1;
**V7** — A3.2, D2.2, D3. 33 обязательства FOUNDATION —
`architecture/manifests/foundation-crosswalk.json`; исторические статусы не
переписываются, итог сверяется в D4.1.
