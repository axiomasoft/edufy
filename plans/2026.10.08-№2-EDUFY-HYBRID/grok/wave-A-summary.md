# Волна A — итоговая сводка (P0 … A5.2)

Ветка `feat/edufy-hybrid-2026-10-08`. База волны: `e1fe53d9` (родитель P0; план ADR-006 — `2d14039e`, A1-ledger — `8aed37a0`).
Head волны: коммит A5.2 (SHA — в `status.json` → `iterations.A5.2.head` и `results/A5.2.json`). Пакет ревью: `grok/review-A.md`.
Статус: все итерации кроме A2.3 — `ready_for_review`; A2.3 принята владельцем. `structure_ready` = false для 15/15 сервисов до приёмки волны.
Источники фактов: `handoff.md` (разделы итераций и «Wave A notes»), `grok/results/<ID>.json`, `grok/iteration.md`.

**После независимого ревью (`grok/review-A-verdict.md`, needs_changes)** исправления собраны в итерации `A-review-fix`
(`grok/results/A-review-fix.json`, `grok/iteration.md`); разделы §2–§4 и §7 ниже приведены к факту. Что закрыто, а что нет — в таблице §3 «Находки ревью».

**Повторное ревью r2 (`grok/review-A-verdict-r2.md`, 9e183204):** F1–F7 **closed**; A2.5 accepted; A5.2 и волна A accepted по коду.
needs_changes только из-за **A5.2-5** (зелёный прогон Actions): open, **blocked_external**, причина — биллинг / spending limit аккаунта
(действие владельца). Цифры — r2 §3. **B1.1 не начинать**, пока нет зелёного прогона Tests на PR #14 **и** явного «go» владельца.

**A5.2-5 (2026-10-10):** рабочий репозиторий — приватное зеркало `edufier/edufy` (main). Зелёный полный прогон Tests: https://github.com/edufier/edufy/actions/runs/38025715493 (push 3c9ddbf6, impact full) — 38/38 jobs success, включая isolation ×15, suites ×15 и `ci-gate`; цифры совпали с локальными (service-suites 108/69/33/6/0, ci-negatives 45/0, матрица 824/824). Правок workflow и кода не понадобилось. До B1.1 осталось явное «go» владельца.

## 1. Итерации и коммиты

| ID | Коммит | Итог |
|---|---|---|
| P0 | `fd98017f7cff2bd68e7bad20e97a39573cdf3406` | Пины приватных исходников (`private-packages.json`, `tools/bin/fetch-private`), tools-проект + контейнер, legacy-baseline (root не грузился; на 94bae3c5 1826 тестов: 1785/11 fail/30 error). |
| A2.1 | `16d444177e1ecdcf829262bff8ac6f0f1d8ea6f0` | Шасси `packages/{kernel,runtime,testing}` (40 классов kernel без `class_alias`). Пины обновлены на HEAD: azguard-private `fb89b1b3` (0.6), chatom `8d6b2ac0`. |
| A2.2 | `02fa766cba3a3181136607ce4ef2d8eb56461883` | 21 модуль → `modules/<service>/<Module>` (git mv), каждый — Composer path-пакет; тесты модулей переехали к модулям; ledger тестов. |
| A2.3 | `8562b7fc3340deb78ac581aab02242ca1966ea4f` | 15 `apps/<service>` (`tools/bin/new-service`), `tools/bin/workspace check` W1–W8, `manifest`, `isolation`, `image`, Dockerfile. **Принято владельцем.** |
| A2.4 | `d276c8dd63f8eebd7e8fd14eea7348e3031cfa02` | 7 сервисов изолированы (порты + именованные `Unavailable`-адаптеры, fail-closed), `ServiceCatalog` вместо App\Runtime. |
| A2.5 | `f280a3ed207e387ae4cabca19a732de5d724166d` | Остальные 8 сервисов; изоляция 15/15, 15 образов, 55/56 ролей из образов; legacy root app удалён; `tools/bin/install`. Гейт отложен владельцем до ревью волны (DEVIATION). |
| A3.1 | `6570885d94ba0458800227dc6e692cae1613a75e` | 14 owner-схем, мигратор на сервис, кросс-сервисные FK → id-колонки, `tools/bin/db` (V1–V5), clean install. |
| A3.2 | `a9fff49b5c7d2563cf6cc2f989b9385fcb9c4a55` | Модель ролей (owner/migrator/maintenance/runtime, 57 ролей, 42 LOGIN), матрица прав 824/0 miss, исправлена дыра purge журнала. |
| A4.1 | `71a1ab0074b346562b5cbf795a53da8a8c373501` | `tools/bin/test` (module/service × unit/application/integration/component), ledger тестов полностью размечен. |
| A4.2 | `e9de995244833d8f0ceeb0d67df0b21ba2a38c6a` | Независимые параллельные прогоны (trace, run isolation), раздел миграции 020140, W9. |
| A5.1 | `144bf02e22fb23ef6cf1ccbf1c831461d3ac4979` | `contracts/` (215 операций, 43 события, draft), `packages/wire` (клиент/ядро/doubles), полная разметка межсервисных ссылок. |
| A5.2 | этот коммит | `tools/bin/impact`, blocking scoped CI, `contracts compat` (N/N−1), deptrac-ratchet, перенос tests/Arch, ci-negatives 24/24, task envelope, эта сводка, пакет ревью. |

## 2. Проблемы и как решены

- **Root не грузился уже на P0** (`APP_RUNTIME is required`) → legacy-baseline снят на pre-hybrid `94bae3c5`; root harness удалён в A2.5.
- **AzGuard HEAD 0.6 сломал API** (нет Context/PermissionResolver/HasPermissions) → identity (A2.4), school/government (A2.5) переведены на fail-closed порт авторизации; переписывание — B2.1.
- **Chatom HEAD** запрещает общий storage `school_messenger`/`default` → community работает без chatom (fail-closed драйвер), роль realtime не стартует → C5.2.
- **`workspace-negatives.sh` был устаревшим** (не копировал манифесты; все negatives «ошибались», а не падали) → исправлено в A2.4; «14 pass» из A2.3 вероятно были записаны до добавления манифестов.
- **cda self-shadow** давал ложный зелёный → отфильтрован в `tools/bin/isolation`; этим же найдено: identity использовал `posix_geteuid` без ext-posix (A2.5 → исправлено в A3.1).
- **Route-cache баг в packages/runtime**: в образах `/up` давал 404 → найден только реальным запуском образов (A2.5), исправлен; образы — эталон проверки ролей.
- **search_path игнорировался**: конфиг БД фреймворка жёстко ставит `public` → изоляция схем молча не работала; runtime применяет `DB_SCHEMA` явно (A3.1).
- **Кросс-сервисные побочные эффекты миграций** (settings sync, категории уведомлений, lifecycle) → убраны; на чистой установке их нет до B4.1/B5.1.
- **Неявная связь миграций внутри school** (SchoolOrg → Contingent, Contingent → Journal) → 020140 разделена (A4.2), правило W9.
- **Pest junit** именует class-based тесты display-именем → runner сопоставляет с файлами (A4.2); пустая выборка теперь `no-tests`, а не `failed`.
- **Runtime LOGIN caps исчерпывались** тестами, держащими PDO → ServiceTestCase отключается после теста (A4.1).
- **Резолвер box отвечает на `*.invalid` прокси-IP** → «выключенные» хосты висели; DB → `127.0.0.1:1` (REDIS_HOST всё ещё `.invalid`).
- **Диск**: Docker vfs-кэш сборок заполнил диск (A2.5) → `docker builder prune -af` (только edufy, с разрешения владельца). Сейчас overlay, ~31 ГБ свободно (см. §5).
- **A5.2: перенесённые root tests/Arch были пустыми** (сканировали удалённый `Modules/`) → перенесены в `tools/tests/static-arch` на `modules/`; это выявило 4 находки TenantBypass (закреплены как shrink-only baseline) и переезд реестра исключений в kernel.
- **A5.2: 3 устаревших `pending:A5.1`** в ledger тестов → новое правило ledger (pending только на будущую итерацию), перенесены на D2.1.
- **A5.2: git квотирует не-ASCII пути** (`plans/…№2…`) → impact считал их неизвестными (= все сервисы); `core.quotepath=off` + разбор C-кавычек.
- **A5.2: pint (870 legacy-файлов) и deptrac (1673 нарушения слоёв)** → gate только на изменённых PHP / ratchet-baseline вместо массовой переделки.
- **A5.2: сборка образа school** — первая попытка упала на apt (deb.debian.org 500, nginx.org timeout), вторая прошла; `commands.md` описывал несуществующую `tools/bin/image run` → исправлено.
- Удаление legacy в A2.5 сначала заблокировал Auto-review; выполнено при владельце.

## 3. Безопасность

- **Авторизация fail-closed в identity, school, government** до B2.1 (AzGuard 0.6): любое AzGuard-действие → `CapabilityUnavailable identity.authorization.*`. Безопасно (запрет), но функциональность авторизации отсутствует. Решения A2.4-1 / A2.5-6.
- **Moderation** читал users + гранты AzGuard через реализацию на стороне identity → удалено, порт fail-closed (B2.1).
- **Дыра purge журнала (A3.2, исправлена)**: финализированные ведомости мог удалить любой runtime-сеанс через `set_config('edufy.statement_purge_id', …)`; триггер теперь требует LOGIN `school_maintenance` (negative доказан). Правило: session setting ≠ субъект; проверять будущие `current_setting`-guards.
- **Модель ролей БД (A3.2)**: PUBLIC без прав; чужие SELECT/DML/DDL, SET ROLE, BYPASSRLS — 42501; матрица 824/0 miss; 3 инъекции ловятся.
- **Потеря ON DELETE CASCADE/SET NULL** у удалённых кросс-сервисных FK → возможны «сироты» до событий владельцев (A3.1-5) — целостность данных.
- **Секреты**: production нужны 42 секрета `EDUFY_DB_PASSWORD_<ROLE>` (A3.2-4); в Git/логах секретов нет (токен-скан 0 перед каждым push).
- **TenantBypass (A5.2)**: 4 raw-SQL без tenant-контекста — 3 существовали на старте волны (AiCore ReconcileCreditBijection, EloquentAiTaskCreditScan, Social PromotedWithoutPendingDetector), 1 добавлен в A3.2 (AiCore EnsureTaskPartitions, запрос к каталогу). Закреплены shrink-only baseline (A5.2-6).
- **Остаточный чужой SQL** в 12 местах (19 ссылок) — заблокирован на владельцев (§6).
- **Worker hygiene**: `RESET ALL` + снятие advisory locks перед каждым job (A3.2-7).
- **EnrollmentWriteGuard** освобождает свою миграцию по суффиксу пути (хрупко).
- `billing:ledger:backfill-seq` не может работать из CLI (legacy-дефект, оставлен unavailable).

### Находки ревью (A-review-fix) — что закрыто, что открыто

- **F1 (блокер, закрыт в раунде 2 по R1).** Раньше `TenantSqlGuard`, `StateMachineSqlGuard`, `SettingsAncestrySqlGuard` регистрировались только в
  `PlatformServiceProvider`; в 13 сервисах raw SQL к таблицам со `school_id` никто не проверял, реестры исключений модулей никто не читал (регрессия
  относительно монолита, в первой редакции сводки не записана). Теперь generic guard, metadata cache, generic ancestry-lease guard и регистрация FSM-guard
  живут в `packages/runtime` и включаются `RuntimeServiceProvider` в каждом сервисе со схемой (14; на время `MigrationsStarted…MigrationsEnded` приостановлены).
  Доменные ветки — в модулях-владельцах (exemptions / carrier rules / nullable scope / ancestry leases), реестры читаются guard-ом; W3 и static-arch запрещают
  доменные имена в chassis. Негативы: component suite всех 15 сервисов, SchoolOrg `RawSchoolSqlGuardTest` (без guard 3/3 красные), runtime tests-pgsql 9 тестов.
- **F2 (блокер, закрыт).** `EventBus`/`EventRegistry`/`AuditPort` → fail-closed `Edufy\Runtime\Unavailable\*` (`pending:B1.1`); platform `AccountRetentionClock`/
  `LifecycleSchoolDirectory` → `Unavailable` (`pending:B4.2`); по R2 `NamedStateMachine` в `packages/runtime`, `StateMachinePort` привязан во всех 15 сервисах;
  sweep нашёл ещё 2 настоящих пробела school (PrescreenPort → `pending:C1.1`, TransferNotifier → `pending:B5.1`). Container sweep 15/15, binding 0,
  `container-sweep.known.json` пуст (непустой список = FAIL). `NotificationChannel` — enum, привязывать нечего.
- **F3 (закрыт).** Пустые маппинги `Database\Seeders` удалены в SchoolOrg и ContentStudio; на свежем clone isolation 15/15.
- **F4.** Job `ci-gate` (единственный required check) добавлен и покрыт негативами; draft PR в `main` и прогон Actions — см. `results/A-review-fix.json` → `actions`.
- **F5/F6/F7 (закрыты).** isolation-gate берёт модули из `apps/<s>/service.json`; B1 имеет позитивный контроль и узкий регекс; пустой discovery не-skeleton модуля = failed
  (кроме `suites_absent`).

## 4. Что НЕ проверено

- **GitHub Actions:** GitHub Actions: draft PR #14 (https://github.com/axiomasoft/edufy/pull/14) открыт; run 37988884854 — все jobs завершены за 2 с без runner (steps=[], runner_id=0), так же падает **каждый** run репозитория с 2026-10-03, включая main. Причина на уровне аккаунта/организации (billing / spending limit / политика Actions); текст аннотации токеном не читается (403). Нужен владелец. Все проверки jobs выполнены локально и на свежем clone теми же командами (exit 0).
- Ни одна межсервисная операция не привязана к endpoint → все кросс-сервисные вызовы в runtime fail-closed; контракты draft (из сигнатур портов).
- Бизнес-поведение модулей слабо покрыто: service-suites 93 suite → 50 passed, 37 no-tests, 6 skeleton (A4.2: в 44 из 63 suite все файлы отложены на B/C).
- Образы после A2.5 не пересобирались, кроме school в A5.2 (§5); роли из образов не перезапускались после A3.x.
- pint: весь код отформатирован одним коммитом (решение владельца 2026-10-09); 1673 legacy-нарушения слоёв в deptrac baseline.
- Root `compose.yaml`, `compose.prod.yaml`, `Makefile`, `docker/Makefile` описывают удалённое root-приложение (A2.5-2).
- Миграция данных существующих установок (всё в `public`, один суперпользователь) — нет плана (A3.1-7, A3.2-6, A4.2-1). Dev .env и dev DB не трогались.
- Нагрузочные/fault/сквозные проверки (`tests/System`) — фаза B/C/D. Ревью Codex по A2.3 не проводилось (только владелец).
- Производительность/max_connections на реальном сервере (стандарт 100 < бюджет 150).
- **Пределы проверки, добавленные после ревью (F2/F9/F10):**
  - container sweep не покрывает Domain и классы с обязательными скалярными/массивными аргументами конструктора (skipped в отчёте sweep);
    он проверяет резолв, а не бизнес-поведение: заглушки EventBus/Audit бросают `CapabilityUnavailable` при первом вызове (use case не работает до B1.1);
  - образы и роли подтверждены только для identity (ревью) и school (A5.2, перепроверено в A-review-fix: inventory 85 пакетов/5388 классов/0 нарушений, роли 4/4); роли стартуют без БД
    (`--network none`), worker с очередью по умолчанию (sync) завершается тривиально, а `schedule:list` без `CACHE_STORE=array` падает (мьютекс `azguard:grants:prune` идёт в БД) (F9; роли с БД под runtime LOGIN — B1.1/D3.1);
  - deptrac: uncovered ≈5,2 тыс. зависимостей при allowed ≈4,8 тыс. — слои покрывают меньше половины зависимостей, ratchet по 1673 мало что гарантирует (F10; покрытие — D1.1);
  - pint: по решению владельца один коммит массового форматирования (laravel preset, корневой `pint.json`), CI проверяет весь код;
  - `ci-gate` проверен фикстурами и локально; на GitHub jobs не стартуют (внешняя причина, см. выше).

## 5. Инфраструктура

- Диск: shared box, overlay, 126 ГБ, свободно ~31 ГБ (общий с другими агентами; было 41 ГБ в начале A5.2). На vfs (A2.5) образ сервиса ≈ 6 ГБ; после каждого цикла образов — prune только edufy-кэша.
- Базовый образ — локальная сборка `docker/php/Dockerfile` (upstream serversideup/php:8.5 по digest); registry-digest — фаза D (A2.3-7).
- A5.2: образ school пересобран с контрактами (со 2-й попытки — сбой apt-зеркал): inventory 85 пакетов / 5385 классов / 0 нарушений, в образе `contracts/{_shared,school}` + 9 потребляемых владельцев, роли 4/4 (http /up 200, worker/scheduler/console exit 0). Образ и новая база удалены, тег `edufy/base:runtime` возвращён на прежний id.
- Пины: `axiomasoft/azguard-private@fb89b1b3` (публичный, 0.6), `axiomasoft/chatom@8d6b2ac0` (нужен `CHATOM_TOKEN`); перепин — `php tools/bin/fetch-private --bump`.
- community работает без chatom до C5.2; SocKit не реализован (C5.2 → decisions_needed).
- PostgreSQL: disposable PG16 (pgvector-образ) только; max_connections бюджет 150; btree_gist в `public`; pgvector не ставится.
- Tools-контейнер (PHP 8.5) без git → `tools/bin/impact` и `fetch-private` работают на хосте/runner'е.
- Чужие объекты, которые не трогались: 3 остановленных BuildKit-контейнера (`grok/cleanup.json`), `azguard-*`, `azg-wt2-pg`.

## 6. Заблокированные ссылки (ledger `hybrid-progress.json` → `runtime_links.a5_1`)

| Группа | Кол-во | Закрывает |
|---|---|---|
| AzGuard 0.6 внутри identity | 74 | B2.1 |
| Callback/registration (callables, kernel-интерфейсы) | 27 ссылок; 67 операций портов не могут быть wire-вызовами | B4.1 (settings/registries), B4.2, C4.1 (billing), B2.1 |
| Остаточный чужой SQL (12 мест: Clubs detectors, AiCore ×3, Billing OrphanConsumeEntryDetector, Marketplace ListingPublicationGuard, Contingent ContingentTenantSqlExemption, Journal AiConfirmedMarkDetector) | 19 | C-итерации владельцев |
| Run retention | 2 | B4.1 |
| **Итого blocked** | **122** | |

Тесты: `test-migration.json` — 454 файла, moved 15, obsolete 19, replaced_by 21, pending 399 (на B1.1…D2.1), violations 0.

## 7. Все открытые решения (A2.1 … A5.2), по темам

Формат: ID — вопрос → **рекомендация**. [закрыто] — решено в ходе волны, нужно только подтвердить.

**Авторизация / внешние пакеты**
- A2.1-4, A2.3-1, A2.4-1, A2.5-6, A5.1-7 — AzGuard 0.6: fail-closed до B2.1 или вернуть пин 0.5? → **держать fail-closed, переписать в B2.1** (откат на 0.5 возвращает удалённый API и двойную миграцию грантов).
- A2.5-1 — community без chatom до C5.2? → **да**; альтернатива (pre-rewrite пин) несовместима с текущим Chatom storage.
- SocKit не реализован → **записать в C5.2**, не блокирует A/B.

**Шасси / kernel**
- A2.1-1 — ModuleTestSelection → [закрыто] заменён `tools/bin/test` (A4.1); файл в root `tests/Support` — только источник ledger → **удалить вместе с root tests (D1.1/D2.1)**.
- A2.1-2 — StateMachineSqlGuard на любой StateMachinePort → **принять**.
- A2.1-3 — необязательные admission-замыкания реестров → **принять** (legacy composition удалён).
- A2.4-2 — где FSM-движок → **перенесён NamedStateMachine в packages/runtime** (решение **R2** принято владельцем 2026-10-09 и выполнено; закрывает блокер F2, sweep known = 0).

**Модули / workspace / манифесты**
- A2.2-5 — пути в modules.json → [закрыто] генерируется `manifest --write` (A2.3).
- A2.2-6 — `__DIR__`-пути при mirror → [закрыто] mirror везде (стандарт §4), сбоев нет.
- A2.2-7 — кросс-сервисные использования → [закрыто] разнесены A2.4/A2.5/A5.1 (ledger a5_1).
- A2.3-2 — фабрики в autoload-dev → [закрыто] в модулях нет фабрик в autoload-dev → **подтвердить**.
- A2.3-5 — поля владения данными в modules.json → **перенести в data-ownership.json** (B1.1, один источник).
- A2.3-6 — `.private/` в Dockerfile → **принять** как дополнение к стандарту §7.
- A2.3-8 — BOOT_PROBE=record → **удалить опцию** (с A2.5 всё strict).
- A2.5-5 — пустые psr-4 Database\Seeders → [закрыто в A-review-fix T1] маппинги удалены (SchoolOrg, ContentStudio), isolation school 15/15 на свежем clone.
- A4.2-2 — W9 постоянное правило → **принять**.
- A5.1-10 — пин edufy/wire во всех 15 lock → **принять** (W4: один набор packages).

**Данные / БД**
- A2.3-3 — search_path public_portal → [закрыто] A3.1 (из service.json).
- A2.4-3, A3.1-4 — settings/категории/lifecycle на чистой установке → **декларации в манифестах, потребляемые владельцем** (B4.1, B5.1).
- A2.4-4 — legacy morph-значения → **нормализовать в alias в плане миграции данных**; до того — строковые константы.
- A3.1-1 — btree_gist в public → **принять** (расширение уровня БД).
- A3.1-2 — pgvector → **ставить при появлении owner-объекта**.
- A3.1-3 — 14 схем (admin без схемы) → **принять**.
- A3.1-5 — сироты без CASCADE → **owner-local reconciliation jobs + события владельцев (B/C)**; до того принять риск (dev/test).
- A3.1-6 — SESSION_DRIVER → **redis/cookie для не-identity apps** (B2.1).
- A3.1-7, A3.2-6, A4.2-1 — миграция существующих установок (public → схемы, роли, 020140) → **отдельный план миграции данных до любого деплоя (D-фаза)**.
- A3.1-8 — [закрыто] A3.2 (секреты на роль).
- A3.2-1 — роли кластер-глобальные → **один кластер на окружение**, принять.
- A3.2-2 — maintenance-операции → **отдельная роль процесса maintenance (B4.1)**.
- A3.2-3 — один runtime LOGIN на сервис → **принять** (per-process — D3 при необходимости).
- A3.2-4 — 42 секрета → **владелец/инфраструктура деплоя** (вне плана).
- A3.2-5 — max_connections 150 → **задать в конфиге деплоя**.
- A3.2-7 — RESET ALL перед job → **принять как правило платформы**.

**Тесты**
- A2.4-5 — тесты на чужих фикстурах → [закрыто] A4.1: размечены pending на владельцев/System → **подтвердить**.
- A2.5-3 — root tests/**, phpunit.xml, phpstan.neon, deptrac.yaml → **удалить после ухода последних pending (D1.1/D2.1)**; новые gates — `tools/deptrac`, `tools/tests/static-arch`.
- A4.1-1 — application suite в реальном composition root → **принять**.
- A4.1-2 — integration = всё кроме Unit в полном app → **принять**.
- A4.1-3 — [закрыто] A4.2 (разделение 020140, W9).
- A4.1-4 — `moved` = зелёный integration → **принять**.
- A4.1-5 — [закрыто] A5.2: модульные suite в CI (`service-suites`, impact).
- A4.1-6 — тестовый кластер + advisory lock → **принять**.
- A4.1-7 — [закрыто] A5.2: правила tests/Arch перенесены/размечены.
- A4.2-3 — новые тесты как `moved` с результатом → **принять**.

**Контракты**
- A5.1-1 — id/пути из портов + 6 алиасов → **принять**, переименования — через `breaking_changes` пока draft.
- A5.1-2 — всё POST → **принять** для v1.
- A5.1-3 — draft с нестрогими массивами → **принять; владелец ужесточает при привязке** (compat разрешает только через waiver в draft).
- A5.1-4 — таблица идемпотентности при первом endpoint (B1.1) → **принять**.
- A5.1-5 — 67 callback-операций → **события/реестры в B4.1/B4.2/C4.1/B2.1**.
- A5.1-6 — правило name-only → **принять**.
- A5.1-8 — Unavailable до endpoint владельца, без fallback → **принять**.
- A5.1-9 — gate = `tools/bin/contracts` + job → **принять**.
- A5.1-11 — образы несут контракты; пересборка → частично A5.2 (school), остальное — следующий цикл образов.
- A5.1-12 — генератор → [закрыто] **не коммитить** (см. `contracts/README.md` → Provenance).

**CI / качество (A5.2)**
- A5.2-1 — pint: **заменено решением владельца 2026-10-09** — массовое форматирование отдельным коммитом, pint на всём коде в CI.
- A5.2-2 — deptrac ratchet 1673 → **принять**; baseline только сокращается.
- A5.2-3 — правила impact (architecture/**, packages, tools → все; docs/plans → ничего; неизвестное → все) → **принять**.
- A5.2-4 — no-tests не валит job только при `discovered == deferred > 0` или объявлении в `service.json` `suites_absent`; пустой discovery иначе = failed (F7, закрыто); skeleton не считается passed.
- A5.2-5 — Actions: условие приёмки волны A — draft PR в `main` + один зелёный прогон `ci-gate` (PR разрешён владельцем 2026-10-09; ссылка на run — `results/A-review-fix.json` → `actions`). **open, blocked_external** (review r2): jobs не стартуют из-за биллинга / spending limit аккаунта — действие владельца; до зелёного прогона Tests на PR #14 и «go» владельца B1.1 не начинается.
- A5.2-6 — TenantBypass baseline (4) → **принять как shrink-only; EnsureTaskPartitions перевести на явный контекст в B4.1**.
- A5.2-7 — ModuleBoundary/TableOwnership правила → перенести в **B1.1** (grants ловят чужой SQL только в runtime; статический gate нужен до C-волны).
- A5.2-8 — строгость compat (новое поле ответа в закрытом объекте = breaking) → **принять**.
- A5.2-9 — `structure_ready` остаётся false до приёмки волны → **владелец выставляет после ревью**.

**Решения владельца после ревью (новые)**
- **R1** — generic tenant SQL guard → `packages/runtime`, доменные исключения → модули-владельцы. **ПРИНЯТО владельцем (Дмитрий, 2026-10-09)**, включая generic-части FSM/settings guards; выполнено (T5, F1 закрыт).
- **R2** — `NamedStateMachine` → `packages/runtime`, `StateMachinePort` во всех сервисах, `container-sweep.known.json` = 0. **ПРИНЯТО (2026-10-09)**; выполнено (T3a).
- **Новое (T3c)** — порты `AccountRetentionClock` (данные identity) и `LifecycleSchoolDirectory` (данные school) у platform не имеют объявленного межсервисного контракта; сейчас named Unavailable `pending:B4.2`. Нужен контракт (README §2.4) — решение владельца.
- **Pint** — **решено владельцем (2026-10-09)**: отдельный коммит массового форматирования всего кода, далее pint проверяет весь код в CI. Draft PR в `main` разрешён (не мержить, не переводить в ready).

**Инфраструктура / окружение**
- A2.3-7 — локальная база по id → **registry digest в D**.
- A2.5-2 — root compose/Makefile → **переписать per-service в D3** (сейчас — помечены устаревшими).
- A2.5-4 — `architecture/manifests/contracts.json` устарел (ссылается на packages/contracts) → **удалить/заменить ссылкой на `contracts/`** (B1.1).
- A2.5-7 — prune кэша после цикла образов → **принять** (только edufy-объекты).

## 8. Что проверить владельцу локально

```bash
git fetch origin && git checkout feat/edufy-hybrid-2026-10-08 && git log --oneline e1fe53d9..HEAD   # 12 коммитов
php tools/bin/fetch-private                          # на хосте (git); CHATOM_TOKEN в env
php tools/bin/workspace check && php tools/bin/workspace manifest --check
bash tools/tests/workspace-negatives.sh              # 15/15
php tools/bin/impact e1fe53d9 HEAD                   # на хосте; full → все 15
php tools/bin/contracts check && bash tools/tests/contracts-negatives.sh     # 0 ошибок; 20/20
mkdir -p /tmp/c && git archive 144bf02e contracts | tar -x -C /tmp/c && php tools/bin/contracts compat --base-dir=/tmp/c/contracts
T="docker compose -f docker/compose.tools.yaml"
for s in $(ls apps); do $T run --rm -T --entrypoint composer tools -d apps/$s install --no-interaction; done   # mirror-установка apps
for s in $(ls apps); do $T run --rm -T tools php tools/bin/isolation $s --out=storage/hybrid/review/iso && php tools/tests/isolation-gate.php storage/hybrid/review/iso/$s.json; done
$T run --rm -T --entrypoint bash tools -c 'cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress'  # 0 (1673 baseline)
$T run --rm -T --entrypoint php tools tools/tests/static-arch/run.php                                     # 8 правил, 0 failed
bash tools/tests/db-clean-install.sh                                                                     # disposable PG16
$T -p edufy-review --profile db up -d --wait pgsql
$T -p edufy-review --profile db run --rm --no-deps -T -e TEST_RUN_ID=review_ledger test ledger                         # violations 0
$T -p edufy-review --profile db run --rm --no-deps -T -e TEST_RUN_ID=review_school --entrypoint bash test tools/tests/service-suites.sh school
$T -p edufy-review --profile db down -v
bash tools/tests/ci-negatives.sh                                                                         # 24/24
```

### Удалено из дерева (2026-10-10, по просьбе владельца; история не переписывалась)

Рабочий репозиторий теперь `edufier/edufy` (`main`): `git fetch mirror && git checkout main && git pull --ff-only`.
Удалено `git rm` (последний коммит, где файлы есть, — **cec7b5ea**; полный список путей — `plans/2026.10.08-№2-EDUFY-HYBRID/grok/removed-from-tree-2026-10-10.txt`); удалялось только то,
на что не ссылается ни один оставшийся файл (путь, каталог или имя файла; git grep) и что не требует README:
- `plans/2026.10.08-№2-EDUFY-HYBRID/execution/**` кроме 27 файлов — 218 файлов, 1.56 MB (старые LIVE/STOP/leases, промпты cheap-models, черновики A2);
- `.deptrac.cache` — 2.85 MB (кеш удалённого корневого deptrac); `.phpstan-errors.json`, `.phpstan-report.txt` — 0.13 MB.

Файл 53.9 MB (`artifacts/A2/.../independent-positive-index-decompress/stdout`) удалён из дерева ещё 2026-10-09 (c144021b,
последний коммит с ним — 1362f225) и остаётся только в истории. Остальные архивы (FOUNDATION `artifacts/**` 38 MB,
`plans/archive [removed from tree 2026-10-10]/**/artifacts/**` 44 MB, `audits/2026-09-19-execution/evidence [removed from tree 2026-10-10]/**`) на них ссылаются их же документы — оставлены
до решения владельца. `.gitignore` не даёт им вернуться (`/plans/2026.10.08-№2-EDUFY-HYBRID/execution/**`, `/.deptrac.cache`, `/.phpstan-*`).

```
git restore --source=cec7b5ea --pathspec-from-file=plans/2026.10.08-№2-EDUFY-HYBRID/grok/removed-from-tree-2026-10-10.txt   # вернуть всё удалённое локально
git clean -ndX -- 'plans/2026.10.08-№2-EDUFY-HYBRID/execution' 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts' .deptrac.cache .phpstan-errors.json .phpstan-report.txt   # что осталось игнорируемым; затем -fdX
```

Плюс: открыть PR или включить триггер ветки, чтобы один раз прогнать `.github/workflows/tests.yml` (A5.2-5); пролистать §7 и ответить на решения;
просмотреть `grok/review-A.md` (rollback по итерациям). Волна B стартует только после приёмки.
