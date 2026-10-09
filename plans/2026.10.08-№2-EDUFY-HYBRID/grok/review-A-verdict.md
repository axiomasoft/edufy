# Ревью волны A — вердикт и задание на исправление

Ревьюер: независимая проверка (Claude Opus 5.5), 2026-10-09. Ветка `feat/edufy-hybrid-2026-10-08`,
base `e1fe53d9`, head `b6c6e715`. Проверки запускались на **чистом checkout** с пинами из `fetch-private`,
в tools-контейнере (PHP 8.5) и на одноразовом PG16 (`-p edufy-review-cx`). Dev `.env` и dev БД не трогались.

Документ — **исполняемое задание для Sonnet**: §4 — задачи по порядку, у каждой есть критерий готовности.
Правила исполнения: `grok/README.md` §5 (scoped проверки, ledger, `iteration.md`, results).
Задачи с пометкой **[решение владельца]** не начинать без явного ответа владельца (README §2: перенос в chassis).

---

## 1. Вердикт

| Точка | Вердикт | Причина |
|---|---|---|
| **A2.5** (физическая изоляция) | **needs_changes** | F1: runtime-защиты tenant/FSM/settings SQL живут только в `apps/platform`. Остальные 13 tenant-приложений их потеряли, и это нигде не объяснено. F2: kernel-порты не привязаны, use cases school/public падают с сырым `BindingResolutionException`, а не с именованным `CapabilityUnavailable`. F3: isolation school на чистом checkout = FAIL |
| **A5.2** (конец A) | **needs_changes** | F3: блокирующий CI на этой ветке был бы красным (school isolation). Actions ни разу не запускались. F4: нет агрегирующего required-check. F5: isolation-gate доверяет отчёту |
| **Волна A целиком** | **needs_changes** | Почти все counts честные и воспроизводятся (§2). Блокеры F1–F3 — в runtime-составе сервисов, а не в отчётности |

Цифры отчётов в целом достоверны. Расхождения есть в трёх местах: isolation 15/15 (на чистом checkout 14/15), «все порты fail-closed» (48 классов падают сырой ошибкой) и §3 сводки (потеря TenantSqlGuard не упомянута).

---

## 2. Что перезапущено (факт vs отчёт)

| Проверка | Exit | Факт | Отчёт | Совпало |
|---|---|---|---|---|
| `fetch-private` (CHATOM_TOKEN из gh) | 0 | azguard `fb89b1b3`, chatom `8d6b2ac0` | те же пины | ✓ |
| `workspace check` (до fetch-private) | 1 | W6: 3 нарушения (нет `.private`) | — | ожидаемо |
| `workspace check` / `manifest --check` | 0 / 0 | OK / no changes | OK | ✓ |
| `workspace-negatives.sh` | 0 | 15 pass / 0 fail | 15/15 | ✓ |
| `contracts check` | 0 | 215 ops, 14 owners, 43 events, links 5763, marked 5764, unmarked 0, blocked 122, errors 0 | то же | ✓ |
| `contracts-negatives.sh` | 0 | 20/20 | 20/20 | ✓ |
| `contracts compat` vs `144bf02e` | 0 | 215/215, 43/43, breaking 0 | то же | ✓ (тривиально: в A5.2 контракты не менялись) |
| `impact e1fe53d9 HEAD` | 0 | full (global path), 15 сервисов, 21 модуль | full → 15 | ✓ |
| `composer install` × 15 apps (mirror) | 0 ×15 | — | — | ✓ |
| `isolation` + `isolation-gate` × 15 | **14×0, school gate=1** | school: cda SchoolOrg `database/seeders/ is not a file nor directory` | 15/15 | **✗ (F3)** |
| `ci-negatives.sh` | 0 | 24/24 | 24/24 | ✓ (но B1 без позитивного контроля, F6) |
| deptrac (tools/deptrac) | 0 | violations 0, skipped 1673, **uncovered 5191** | 0 (1673) | ✓ (uncovered не раскрыт) |
| `static-arch/run.php` | 0 | 8 правил, 0 failed | 8/0 | ✓ |
| `db-clean-install.sh` | 0 | 36 passed / 0 failed; matrix 824/824/0 miss | 36/36, 824/0 | ✓ |
| `test ledger` | 0 | 454 legacy, moved 15, obsolete 19, pending 399, replaced_by 21, violations 0 | то же | ✓ |
| `test-runner.sh` | 0 | 16/0 | 16/16 | ✓ |
| `module-independence.sh` | 0 | 42/0 | 42/42 | ✓ |
| `service-suites.sh` × 15 | 0 ×15 | 93 suites: 50 passed, 37 no-tests, 6 skeleton, 0 failed | 93/50/37/6/0 | ✓ |
| образ identity: `image build` + `inventory` | 0 / 0 | 77 пакетов, 4655 классов, 0 нарушений | (A2.5: 55/56 ролей) | ✓ |
| роли identity из образа (`--network none`) | 0 ×3 | http `/up` 200, `queue:work --once` 0, `schedule:list` 0, `list` 0 | 4/4 | ✓ (слабо: БД нет, `QUEUE_CONNECTION=sync`, F9) |

Ledger тестов, эффективный статус по `ledgerStatuses()`: 504 записи. Для moved/pending нет ни одного отсутствующего файла, obsolete (19) и replaced_by (21) обоснованы, сирот нет ✓. Новые `apps/*/tests` (30) в ledger не входят — это нормально.

### Нарушения, подложенные ревьюером

| # | Нарушение | Ожидание | Факт |
|---|---|---|---|
| N1 | admin создаёт `school.org_schools_users_v` = VIEW на `identity.users`, owner `school_owner` | `db verify` падает | exit 1, объект назван ✓ |
| N2 | `school_migrator`: `GRANT SELECT ON school.org_schools TO identity_runtime` + USAGE + PUBLIC | запрет или детект | PG **разрешает** (exit 0); `db matrix` ловит: 823/824, 1 miss `foreign` ✓ (только детект) |
| N3 | `school_runtime`: `SELECT FROM identity.users` | 42501 | 42501 ✓ |
| N4 | `school_migrator`: VIEW в school на `identity.users` | 42501 | 42501 ✓ |
| N5 | `school_runtime`: `CREATE TABLE school.*` | 42501 | 42501 ✓ |
| N6 | `isolation-gate.php` на отчёте `{"modules":[]}` без phpstan | FAIL | **OK, exit 0** ✗ (F5) |
| N7 | `isolation-gate.php` на отсутствующем файле | exit 2 | exit 2 ✓ |
| N8 | container sweep: `make()` всех инстанцируемых классов Application/Infrastructure/Presentation в 14 apps | OK или `CapabilityUnavailable` | **48 × `BindingResolutionException`** ✗ (F2) |

---

## 3. Находки

### Блокеры

**F1. Runtime SQL-guards тенантности, FSM и settings работают только в `apps/platform`.** Регрессия безопасности, не записана.
- Где: `modules/platform/Platform/src/PlatformServiceProvider.php:105-124`. Слушатель `ConnectionEstablished` вешает `beforeExecuting` с `SettingsAncestrySqlGuard`, `StateMachineSqlGuard` и `TenantSqlGuard`. `PlatformServiceProvider` есть только в `apps/platform/bootstrap/providers.php`.
- Последствие: в монолите `TenantSqlGuard` (`modules/platform/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php`) запрещал raw SQL к любой таблице с `school_id` вне scoped Eloquent во всех модулях. Теперь в school, academy, ai, commerce, content, community, public и government этой защиты нет. Модули по-прежнему регистрируют исключения в `TenantSqlOwnerExemptionRegistry`, например `modules/school/Contingent/src/Infrastructure/Tenancy/ContingentTenantSqlExemption.php`, но реестр никто не читает. В `wave-A-summary.md` §3 и в `results/A2.5.json` (registration_compare) этого нет. Registration compare фильтрует по модулям сервиса, поэтому потеря чужого cross-cutting hook не видна.
- Нарушено: `01-A.md` A2.4/A2.5 «различия регистраций объяснены», FOUNDATION INV-07 (tenancy), `review.md` A2.5.
- Исправление **[решение владельца R1]**: generic-часть guard (разбор SQL, `TenantSchoolColumnMetadataCache`, проверка scoped-вызова, `StateMachineSqlGuard`) перенести в `packages/runtime` и регистрировать в `RuntimeServiceProvider` каждого приложения с owner schema. Захардкоженные ветки по чужим таблицам и классам (`org_school_events`, `idt_student_transfers`, `org_club_staff*`, `Clubs\...\ApprovedClubVerificationReader`, `Moderation\...\ActiveTeachingSanctionLookup`, outbox/retention Platform) перенести в модули-владельцы как `TenantSqlOwnerExemption` / `TenantSqlWriteOwnerRegistry`. `SettingsAncestrySqlGuard` оставить у владельца settings, то есть в platform, до B4.1.

**F2. Kernel-порты не привязаны вне platform; use cases падают сырым `BindingResolutionException`.**
- Подтверждено на загруженном `apps/school`:
  - `Contingent\Application\Enrollment\ActivateEnrollment` и `ExpulsionProcessHandler`: `StateMachinePort is not instantiable`;
  - `Contingent\Application\Relocation\ClassifyRelocation`: `AuditPort`;
  - `Journal\Application\Marks\JournalEvents`: `EventBus`.
- Sweep (N8): school 32, public 13, platform 2 (`AccountRetentionClock`, `LifecycleSchoolDirectory`), notifications 1 (`NotificationChannel`). Это нижняя граница: Domain и классы со скалярными аргументами конструктора не проверялись.
- Нарушено: `01-A.md` A2.4 шаг 1 (именованный `CapabilityUnavailable` до SQL/IO/constructor) и шаг 3 (provider регистрирует FSM). `review-A.md` §4 утверждает «все порты → Unavailable (fail-closed)». В handoff FSM записан как open decision (A2.4-2), но последствие не раскрыто.
- Исправление:
  - (a) **[решение владельца R2 = рекомендация A2.4-2]** `NamedStateMachine` → `packages/runtime`, привязать `StateMachinePort` в `RuntimeServiceProvider`;
  - (b) до B1.1 привязать в runtime именованные fail-closed адаптеры `EventBus`/`EventRegistry`/`AuditPort`, которые бросают `CapabilityUnavailable('runtime.events.*' / 'runtime.audit.*')`. Реальные owner-local реализации — B1.1 (02-B шаг 1);
  - (c) platform и notifications: привязать 3 своих порта, либо реализацией, либо Unavailable;
  - (d) добавить gate «container sweep» (задача T4).

**F3. Isolation school падает на чистом checkout. Блокирующий CI был бы красным.**
- Где: `modules/school/SchoolOrg/composer.json:22` (`"SchoolOrg\\Database\\Seeders\\": "database/seeders/"`, а каталога в Git нет). Аналогично `modules/content/ContentStudio/composer.json:26` в autoload-dev (сейчас не роняет cda, но та же ошибка).
- Причина: у исполнителя локально был пустой каталог. Это решение A2.5-5, которое отложили «до следующего касания».
- Исправление: удалить оба маппинга (а не добавлять `.gitkeep`), `composer update --lock` для `apps/school` и `apps/content` (W6), проверить на чистом clone.

### Важно

**F4. CI нельзя сделать «блокирующим» средствами GitHub: нет агрегирующего job, матрицы динамические.**
- Где: `.github/workflows/tests.yml`.
  - Строки 3-10: триггеры без feature-ветки, так что не было ни одного прогона.
  - Jobs `isolation` и `service-suites` (стр. 115-117, 329-331): имена `Isolation ${{ matrix.service }}`, а `skipped` при `any != 'true'` считается в branch protection успехом.
- Исправление: добавить job `ci-gate` с `needs: [impact, workspace, isolation, db-clean-install, test-contours, contracts, service-suites, quality, ci-negatives]`, `if: always()` и шагом, который падает, если хоть один `needs.*.result` ∉ {success, skipped-по-правилу}. Сделать required только его. Затем открыть draft PR в `main` (без merge) и получить один зелёный прогон (A5.2-5).

**F5. `tools/tests/isolation-gate.php:18-22,35` доверяет списку модулей из самого отчёта.** Отчёт `{"modules":[]}` проходит (N6).
- Исправление: gate берёт `modules`/`bff` из `apps/<s>/service.json` и требует phpstan, если модулей ≥1. Ещё нужно, чтобы `analysed_files > 0` (если поле есть) и `report.service` совпадал с именем файла. Добавить 2 негатива в `ci-negatives.sh` или `workspace-negatives.sh`.

**F6. `tools/tests/ci-negatives.sh:51-53` (B1) без позитивного контроля.** Регекс `isolation-gate school: FAIL.*` срабатывает на любой FAIL, в том числе на F3 без пробы.
- Исправление: до установки пробы прогнать isolation + gate для school и потребовать exit 0. После пробы требовать именно `unknown_class_refs=[1-9]`.

**F7. `service-suites`: «absent» засчитывается как no-tests и не валит job.** `tools/bin/test` выдаёт no-tests и тогда, когда у не-skeleton модуля нет ни одного файла в suite. Поломанный discovery (переименованный `tests/`) не будет замечен.
- Исправление: no-tests допустим, только если `discovered > 0 && discovered == deferred` или модуль skeleton. При `discovered == 0` у не-skeleton модуля — failed, кроме явного `"suites_absent": [...]` в `service.json`.

**F8. Сводка неполна по безопасности и runtime.** В `wave-A-summary.md` §3/§4 нет F1 и F2. В `review-A.md` §4 есть утверждение «все межсервисные порты → Unavailable», которое неверно для локальных kernel-портов.
- Исправление: дописать после T1–T4 (задача T9).

**F9. Доказательство ролей из образов слабое и устарело.** Роли стартовали с `--network none`, без БД, `QUEUE_CONNECTION=sync`, а после A3.x (схемы, LOGIN, search_path) не перезапускались. Worker с sync-очередью завершается с 0 тривиально.
- Исправление: см. §6, правка плана для B1.1/D3.1. Для A достаточно честно записать предел проверки.

**F10. deptrac: uncovered 5191 при allowed 4770.** Слои покрывают меньше половины зависимостей, поэтому ratchet по 1673 мало что гарантирует. Записать в предел проверки. Покрытие слоёв — в D1.1 вместе с A5.2-7.

### Мелочи

- **M1.** `architecture/manifests/private-packages.json:26-31`: в `consumers` есть `moderation`, а `apps/moderation/composer.json` azguard не требует (удалено в A2.4). CI тоже делает fetch для moderation (`tests.yml` isolation case). Убрать moderation из consumers и из `case`.
- **M2.** `.ai/guidelines/agent-entrypoint.md:7`: «the root Laravel app is a legacy harness until A2.5» устарело. Заменить на «root app removed in A2.5; root tests/ — ledger source only» и выполнить `bash scripts/build-agent-docs.sh` (обновит `CLAUDE.md`/`AGENTS.md`).
- **M3.** Миграция может выдать GRANT чужой роли (N2). Матрица ловит это в CI на `db-clean-install`, этого достаточно. Опционально: event trigger на `ddl_command_end` для GRANT к ролям чужих схем — в D2.1.
- **M4.** Root `compose.yaml`, `Makefile`, `phpunit.xml`, `phpstan.neon`, `deptrac.yaml` описывают удалённое приложение (A2.5-2/A2.5-3). До D3 добавить в начало каждого строку-комментарий `# LEGACY: root app removed in A2.5, see tools/bin/*`, а в Makefile — цель по умолчанию, которая печатает это предупреждение.
- **M5.** В корне рабочей копии исполнителя остались неотслеживаемые `app/`, `Modules/`, `bootstrap/cache` и `scripts/hybrid/`. В Git их нет, но именно такие остатки маскировали F3. Проверять приёмку только на чистом clone.

---

## 4. Задание для Sonnet (выполнять по порядку)

Общие правила:
- Работать на ветке `feat/edufy-hybrid-2026-10-08`.
- Чужие неотслеживаемые `bootstrap/` и `scripts/hybrid/` не трогать.
- Окружение (как у ревьюера):
  ```bash
  export EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g) TEST_RUN_ID=<run>   # TEST_RUN_ID экспортировать (он входит в compose label; иначе сеть пересоздаётся)
  CHATOM_TOKEN=$(gh auth token) php tools/bin/fetch-private
  composer -d tools install
  T="docker compose -f docker/compose.tools.yaml"
  ```
- Каждую задачу закрывать её критерием. Итог — в `grok/iteration.md`, `grok/results/A-review-fix.json`, `status.json` и `handoff.md`.
- Коммит и push — только если владелец разрешил (README §5.7).

**T1 (F3).** Удалить `SchoolOrg\\Database\\Seeders\\` из `modules/school/SchoolOrg/composer.json` и `ContentStudio\\Database\\Seeders\\` из `modules/content/ContentStudio/composer.json`. Затем:
```bash
$T run --rm -T --entrypoint composer tools -d apps/school update --lock --no-interaction
$T run --rm -T --entrypoint composer tools -d apps/content update --lock --no-interaction
```
Готово:
- `php tools/bin/workspace check` = 0;
- на **свежем clone** во временном каталоге: `composer install` × 15, затем isolation и gate × 15 = 15/15 exit 0.

**T2 (F6, F5).**
- В `ci-negatives.sh` перед B1 добавить позитивный контроль: чистый isolation и gate для school должны дать exit 0.
- Регекс B1 сузить до `unknown_class_refs=[1-9]`.
- `isolation-gate.php` должен брать модули из `apps/<service>/service.json`. Добавить негативы: «пустой отчёт для сервиса с модулями → exit 1» и «service в отчёте ≠ файл → exit 1».

Готово: `ci-negatives.sh` N/N pass. Новые негативы падают. Без T1 позитивный контроль B1 падает (проверить один раз).

**T3 (F2a, F2b, F2c)** — после ответа владельца на R2. Если ответа нет, выполнить только (b) и (c).
- (a) Перенести `modules/platform/Platform/src/Infrastructure/StateMachine/NamedStateMachine.php` → `packages/runtime/src/StateMachine/NamedStateMachine.php` (namespace `Edufy\Runtime\StateMachine`), привязать `StateMachinePort` в `RuntimeServiceProvider`. В platform оставить только использование. Разрешено зависеть только от `packages/kernel`, иначе остановиться и задать вопрос.
- (b) В `packages/runtime` добавить `Unavailable\{EventBus,EventRegistry,AuditPort}`: каждый метод бросает `CapabilityUnavailable` (`runtime.events.publish` / `runtime.events.register` / `runtime.audit.record`) до любого IO. Привязать через `bindIf` (platform свою реализацию сохраняет). Это временная мера до B1.1. В ledger дать disposition `pending:B1.1`.
- (c) `Platform\Contracts\AccountRetentionClock`, `Platform\Contracts\LifecycleSchoolDirectory` и `Notifications\Contracts\NotificationChannel`: привязать реализацию владельца или именованный Unavailable в provider модуля.

Готово: sweep (T4) → `binding = 0` во всех 14 apps. `service-suites` × 15 без регрессий (93 / ≥50 / 0 failed). `isolation` 15/15.

**T4 (F2d) — новый gate «container sweep».**
- Перенести ревьюерский скрипт (идея: для каждого инстанцируемого класса `modules/<s>/*/src/{Application,Infrastructure,Presentation}` без обязательных скалярных аргументов вызвать `$app->make()`; допустимо OK или `CapabilityUnavailable`; `BindingResolutionException` = FAIL) в `tools/tests/container-sweep.php <service>`.
- Подключить его в `tools/tests/service-suites.sh` как отдельный suite `service <s> container`.
- Добавить негатив в `ci-negatives.sh`: убранный binding → FAIL.

Готово: 15/15 зелёные, негатив падает.

**T5 (F1)** — только после ответа владельца на R1. Порядок:
- (1) В `packages/runtime/src/Database/` вынести generic tenant guard (разбор таблиц, `TenantSchoolColumnMetadataCache`, правило «raw SQL к таблице со `school_id` только из scoped Eloquent / зарегистрированных владельцев») и `StateMachineSqlGuard` (уже в kernel; регистрацию перенести). Регистрация — `RuntimeServiceProvider` через `ConnectionEstablished` + `beforeExecuting`, для каждого сервиса с `db.schema`.
- (2) Каждую ветку `TenantSqlGuard` с именем чужой таблицы или класса перенести в модуль-владелец как регистрацию в `TenantSqlOwnerExemptionRegistry` / `TenantSqlWriteOwnerRegistry`. В runtime не должно остаться ни одного доменного имени: правило `static-arch` + проверка W3.
- (3) Platform сохраняет только свои ветки (outbox relay, retention) как свои exemptions.
- (4) Портировать legacy-тесты `tests/Feature/Platform/Tenancy/TenantSqlGuardMetadataTest.php` и связанные (сейчас pending) в `packages/runtime/tests-pgsql` и в один module-тест school: raw `DB::select('select * from org_classes')` без контекста → `LogicException`. Обновить ledger.

Готово: в `apps/school` negative-тест падает с `LogicException` (до исправления — проходит). `workspace check` W3 = 0. `isolation` 15/15. Container sweep 15/15.

**T6 (F7).** `tools/bin/test`: при `discovered == 0` у не-skeleton модуля вернуть `failed` (exit 1), если suite не указан в `service.json` → `suites_absent`. Заполнить `suites_absent` по фактическому состоянию. Негатив добавить в `test-runner.sh`.

Готово: `test-runner.sh` N/N. `service-suites` × 15: 0 failed, counts пересчитаны и записаны.

**T7 (F4).** Добавить job `ci-gate` (см. F4) и убрать `moderation` из fetch-case (M1). Открыть **draft PR** в `main` с пометкой «не мержить, прогон CI волны A».

Готово: один полный прогон Actions; ссылка на run и результаты jobs — в `results/A-review-fix.json`. Падения исправить или записать как blocked с текстом ошибки.

**T8 (M1, M2, M4).** Правки манифеста, entrypoint-доков и LEGACY-пометок.

Готово: `workspace check` = 0, `scripts/build-agent-docs.sh` = 0.

**T9 (F8, F9, F10).** Обновить `wave-A-summary.md`:
- §3: F1 и способ закрытия;
- §4: F2/F9/F10 как пределы проверки;
- §7: решения R1 и R2.

В `review-A.md` исправить §4. Пересобрать один образ (school) и снять роли 4/4 после T3/T5. Образы и base удалить по label.

---

## 5. Открытые решения из `wave-A-summary.md` §7

Со всеми рекомендациями, кроме перечисленных ниже, **согласен**: AzGuard fail-closed до B2.1, community без chatom, A3.x по ролям и БД, A4.x по тестам, A5.1 по контрактам, A5.2-1/2/3/6/8/9.

| ID | Мнение |
|---|---|
| A2.4-2 FSM | Согласен по сути (`packages/runtime`), **не согласен со сроком**: это не открытый вопрос, а блокер F2. Решить сейчас (R2), до B1.1 |
| A2.5-5 пустые Seeders | **Не согласен** с «при следующем касании»: это уже роняет isolation на чистом checkout (F3). Исправить сейчас (T1) |
| A5.2-4 no-tests не валит | Согласен с уточнением F7: no-tests только при `discovered == deferred > 0`, иначе failed |
| A5.2-5 Actions | Не «решение владельца на потом», а **условие приёмки A**: draft PR + один прогон + `ci-gate` (T7) |
| A5.2-7 TableOwnership → D1.1 | Перенести раньше, в **B1.1**. Grants ловят чужой SQL только в runtime (N3), а 19 известных мест и новые ссылки должен ловить статический gate до C-волны |
| A2.5-2 root compose/Makefile → D3 | Согласен, но до D3 нужна явная LEGACY-пометка (M4) |
| A3.1-5 сироты без CASCADE | Согласен; добавить в C-итерации владельцев reconcile-job в «Готово» каждого владельца, а не общим пунктом |
| A2.1-2 StateMachineSqlGuard | Согласен, но guard должен реально регистрироваться в каждом сервисе (F1/T5); сейчас он есть только в platform |
| Новое **R1** | Generic tenant SQL guard → `packages/runtime`, доменные исключения → модули-владельцы (T5). Рекомендую принять |
| Новое **R2** | `NamedStateMachine` → `packages/runtime` + fail-closed runtime-заглушки EventBus/Audit до B1.1 (T3). Рекомендую принять |

---

## 6. Правки к планам B/C/D (структура)

1. **B1.1** — в «Готово» добавить:
   - owner-local `EventBus`/`EventRegistry`/`AuditPort` привязаны во **всех** 14 сервисах с owner schema (заменяют заглушки T3b);
   - container sweep = 0 binding-ошибок;
   - роли из образа запускаются **с БД под runtime LOGIN** и `QUEUE_CONNECTION=database` на одноразовом PG (worker реально берёт job из outbox).
2. **B1.1** — перенести сюда статическое правило TableOwnership (A5.2-7) из D1.1: таблица из `data-ownership.json` с чужим владельцем, встреченная в SQL-строке или `DB::table()` модуля, = FAIL, кроме ledger-`blocked`. Shrink-only baseline на 19 известных мест.
3. **B4.1** (шаг 4 «FSM local … исключи business state classes из kernel»): после R2 сузить формулировку до «удалить из kernel оставшиеся доменные классы». Сюда же — ревизия `Edufy\Kernel\Tenancy\*School*`: tenancy-ключ типизировать (`TenantKey`/scope), чтобы chassis не знал слово «школа» (README §2.3, typed scopes из аудита §10).
4. **Каждая B/C-итерация владельца** — в шаблон «Готово» добавить три пункта:
   - (a) container sweep сервиса = 0;
   - (b) в своём сервисе действует tenant guard (negative raw-SQL test);
   - (c) перевод `pending:<ID>` → `moved` тестов этой итерации с зелёным прогоном.
   Сейчас из 399 pending на одну итерацию приходится до 71 файла (C1.1), поэтому без явного пункта в «Готово» их легко оставить.
5. **review.md** — для точек B5.1/C6.2/D4.1 добавить: проверка только на свежем clone (без остатков рабочей копии) и обязательная ссылка на зелёный GitHub Actions run, а не только на локальные прогоны.
6. **D1.1** — добавить покрытие слоёв deptrac (uncovered 5191 → цель ≤ 10%) и удаление root `tests/`, `phpunit.xml`, `phpstan.neon`, `deptrac.yaml` после ухода последних pending.
7. **D3.1** — перепин базового образа на registry digest (A2.3-7) + пересборка всех 15 образов с ролями под LOGIN. Сейчас роли из образов подтверждены только boot-ом без БД.

---

## 7. Обязательно до старта B1.1

1. T1 (F3) — isolation 15/15 на свежем clone.
2. T2 (F5/F6) — gate и негативы без ложных PASS.
3. T3 + T4 (F2) — 0 `BindingResolutionException`, sweep-gate в CI.
4. Решения владельца R1/R2, затем T5 (F1) — tenant guard действует в каждом сервисе с owner schema.
5. T7 (F4) — `ci-gate` + один реальный зелёный прогон Actions на draft PR.
6. T9 — сводка и review-пакет исправлены; повторное ревью только по F1–F7 (review.md: ≤2 цикла).

Предел этой проверки:
- образы и роли подтверждены только для identity;
- Actions не запускались (нет PR);
- бизнес-поведение модулей не проверялось сверх service-suites;
- container sweep не покрывает Domain-классы и классы со скалярными аргументами конструктора.
