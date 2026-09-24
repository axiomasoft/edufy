# P0.3 — сверка рисков и передача в owning phases

**Ревизия:** `a69607c45d16618da218849ffe493099756b7101`  
**Дата:** 2026-09-23  
**Итог:** аудиты превращены в адресный backlog без подмены test discovery
полнотой кейсов. Аудиты 1 и 2 побайтно одинаковы: SHA-256
`13860dbca782307048136c4956a76bbf6c51c8f4e39f63c2f0cdd03e7548bce5`;
они считаются одним, а не двумя независимыми источниками.

## Сводная матрица

| Тезис / риск | Статус | Доказательство | Воздействие / приоритет | Owner | Следующий шаг |
|:--|:--|:--|:--|:--|:--|
| Audit-1 и audit-2 — два независимых аудита | `опровергнуто` | `sha256sum audits/2026-09-23-audit-{1,2}.md` → одинаковый hash выше | Medium: дубль завышал уверенность | P0 | Во всех фазах ссылаться на 1/2 как на один набор гипотез |
| «18 из 21 модуля не имеют тестов» | `опровергнуто` | Audit-1:38/155; P0.1: 356 registered files, 1 633 IDs; central `tests/Feature` содержит модульные проверки | High: путь файла не определяет owner и полноту | P4.3/P5 | Сопоставить 21 модуль с central/module-local tests и SC-ID; пустоту считать только по runner selection |
| 357 `*Test.php` равны полному test discovery | `опровергнуто` | P0.1: 357 static, 356 registered; `tests/Architecture/PestArchitectureTest.php` даёт 2 IDs только по explicit path | High: тихо пропущен architecture test | P3.3 | Добавить каталог в канонический suite/selector и negative test на unregistered non-empty directory |
| Статус «покрыт» в `99_PROCESS_COVERAGE.md` означает пройденный test | `опровергнуто` | `99_PROCESS_COVERAGE.md`:64–88 описывает FSM/AC design coverage; `foundation.md`:120–122 запрещает автоперенос в «проверено тестом» | High: семантическая матрица ещё не связана с runtime evidence | P1.3/P5 | Ввести SC-ID со статусами evidence и пройти волны P5 |
| «199 текущих ошибок PHPStan» | `опровергнуто` | Audit-1:36–38; CI command `vendor/bin/phpstan analyse --memory-limit=1G --no-progress` → exit 1, **37** `edufy.tableOwnership.dynamic` | High: актуальный долг есть, но baseline 199 был бы ложным | P4/P7.1 | Классифицировать 37 dynamic targets, исправить/адресно принять и лишь затем блокировать gate |
| `Crisis`/`InApp` отсутствуют, crisis notifications сломаны | `опровергнуто` | Audit-1:102/545–547; cases есть в `NotificationCategory.php`, `NotificationChannel.php` и импортируются `CrisisFloorBreachDetector.php` | High: нельзя чинить несуществующий compile defect | P5.3 | Проверить фактическую actor/scope/delivery цепочку; наличие enum не доказывает доставку |
| ClassGroup и SchoolClass — один термин; SchoolClass нужно удалить | `опровергнуто` | Audit-1:410/426; модели владеют `org_class_groups` и `org_classes`, group имеет nullable `class_id` | High: авторенейм сломал бы разные понятия | P1.1 | Зафиксировать различие в glossary/context и сверить употребление с ТЗ |
| Outbox/inbox нужно внедрить с нуля | `опровергнуто` | Audit-3:792/824; `Modules/Platform/src/Infrastructure/Outbox/` уже содержит writer, relay, inbox deduplicator, DLQ и delivery job | Critical: риск не в отсутствии механизма, а в недоказанном охвате/восстановлении | P3.2/P6 | Проверить atomic write, real consumer, retry/idempotency, crash/replay на выбранных critical chains |
| Все CI gates игнорируют ошибки | `опровергнуто` | Audit-1:294–299; `.github/workflows/tests.yml`: `continue-on-error` есть у PHPStan/Deptrac/Pint, но не у `Execute tests` | Critical: quality gates advisory, но test failure блокирует PR | P7.1 | После адресного repair сделать три gate blocking и доказать status в CI, а не только YAML inspection |
| Deptrac/Pint сейчас показывают дефекты | `опровергнуто` | CI commands: Deptrac exit 0, 0 violations/skipped/uncovered; Pint exit 0, PASS 2 252 files | Medium: текущий GREEN не равен полноте правил | P4/P7.1 | Проверить намеренными violations, затем блокировать обе команды |
| Runner возвращает достоверный exit status | `подтверждено` | P0.2: четыре file-runs exit 0; Arch suite дважды exit 2 при 1 failed | High: measured serial paths не скрыли RED | P3.3/P7.1 | Сохранить negative exit tests для module selector и CI; отдельно проверить warnings/skips/risky |
| Текущий serial test target изолирован от dev/prod | `подтверждено` | `make test-preflight` exit 0; effective `APP_ENV=testing`, `pgsql:5432/edufy_test`, disk `testing`; TestCase guard требует `_test` | Critical: именно эта serial цель допустима для P0 | P2.1 | Зафиксировать run ID/cleanup и fail-closed guards в штатном contract |
| Parallel DB/storage/queue/cache isolation готова | `не проверено` | P0 запускал только serial; наличие ParaTest и Laravel token не доказывает изоляцию всех ресурсов | Critical: преждевременный `--parallel` может смешать данные/очереди | P2.1 | Два simultaneous run IDs: доказать process-token DB, storage, Redis/queue/cache prefix и ownership cleanup; до того `--parallel` fail closed |
| Источники runtime-стоимости и целевые budgets уже доказаны | `не проверено` | P0.2 измерил total warm: ~0.5 s Unit/Arch file, 14.783 s Transfer, 30.946 s Identity, 36.357 s Arch suite; runner не даёт boot/schema/fixture split | Medium: оптимизация без decomposition будет гаданием | P3.3/P7.1 | Инструментировать boot/schema/fixtures/test, повторить cold/warm на фиксированном runner; лишь потом принять budget |
| Цепочка transfer полностью покрыта | `не проверено` | `TransferProcessTest.php` обнаруживает 16 IDs; P0.2: 16 passed/63 assertions, но это один representative file, а не сверка всей FSM-02/DP-12 | Critical: пилот касается membership/history/auth/rollback | P1.2/P3.1/P3.2 | Сначала сверить нормативные before/after и A/B/C semantics, затем добавить missing SC-ID и real commit/concurrency evidence |
| После transfer у ученика обязана остаться только одна active school | `опровергнуто` | `FSM-02_school-transfer.md` и `DP-12_transitions-data.md` §2.3 допускают несколько школ/переходный период; existing test сохраняет школу C | Critical: ложный invariant повредит валидное двойное членство | P1.2 | Заморозить exact A/B/C matrix и actor authority до написания новых tests |
| Full Arch suite сейчас GREEN | `опровергнуто` | Reproducer: `make test ARGS="--testsuite=Arch"` дважды exit 2; `ClubVettingContractsTest.php:69` читает отсутствующий `plans/2026.08.06-EDUFY-BUILD/decisions/D246-club-vetting-contract.md` | **Critical confirmed defect:** блокирующий test step сейчас RED; P0 findings он не блокирует | P3.3 | Ближайший безопасный repair: заменить stale carrier на каноническое current decision и доказать file + full Arch suite GREEN |
| Production artifact воспроизводим и immutable | `опровергнуто` | `compose.prod.yaml` использует `latest`, source/vendor/frontend mounts и frontend build при запуске; `docker/php/Dockerfile` не имеет immutable application stage | High: rollback/release не привязан к одному artifact | P2.4/P7.2/P7.3 | Собрать revision-pinned image, проверить clean install/upgrade/rollback и no-source-mount runtime contract |

## Representative mapping, а не полнота

| Крупное требование | Статус | Что фактически найдено/запущено | Чего это не доказывает | Owner |
|:--|:--|:--|:--|:--|
| Чистые правила/расчёты | `подтверждено` | `TermMarkCalculatorTest.php`: 3 tests/19 assertions, exit 0 | Охват всех domain invariants и чистоту всего Unit suite | P1.3/P5 |
| Архитектурные границы | `подтверждено` | `ModuleRegistryConsistencyTest.php`: 7/310, exit 0; Deptrac 0 violations | Полноту dependency/data-ownership rules; full Arch suite RED | P4/P7.1 |
| Перевод A→B при школе C | `подтверждено` | Representative `TransferProcessTest.php`: 16/63, exit 0; есть third-school preservation, external donor/recipient, actor denials, cancel и rollback | Полную FSM/DP-12 matrix, real concurrent commit visibility, delivery/retry | P1.2/P3.1/P3.2 |
| Append-only consent | `подтверждено` | `AppendOnlyConsentServiceTest.php`: 4/13, exit 0 | Полный Identity/process coverage и изоляцию parallel run | P4.3/P5/P2.1 |
| Все 12 designed FSM и 64 AC имеют runtime evidence | `не проверено` | `99_PROCESS_COVERAGE.md` даёт design inventory и delta-candidates | Связь каждого AC с discovered test, его результат и revision | P1.3/P5 |

## Адресная передача

### P1 — смысл и нормативный контракт

- Различить `ClassGroup`/`SchoolClass`, не принимая аудиторское предложение об объединении.
- Заморозить A/B/C semantics перевода, actor authority, историю и before/after по FSM-02 и DP-12. Код описывает fact, но не отменяет ТЗ.
- Создать SC-ID catalog с раздельными статусами «design covered», «test exists», «run GREEN/RED» и «не проверено».

### P2 — среда и данные

- Принять текущий `edufy_test` только как доказанную serial цель; parallel оставить fail-closed до двух simultaneous run IDs и resource-level evidence.
- Отделить clean install/bootstrap/builders от 213 migrations, которые были Pending до первого feature run; P0 не доказывал clean install path.
- Передать P2.4 проверенный разрыв production image: `latest`, mounts и отсутствие immutable application stage.

### P3 — пилот, delivery и runner

- Превратить 16 GREEN transfer IDs в адресную SC-ID matrix, добавить только missing normative cases.
- Доказать real commit visibility, race, atomic outbox и consumer effect; `Queue::fake()` не считать delivery proof.
- Починить stale D246 carrier, зарегистрировать `tests/Architecture`, сохранить truthful non-zero exit и измерить boot/schema/fixture/test отдельно.

### P7 — CI и release gates

- Исходный gate baseline: tests RED на stale D246; PHPStan RED/37; Deptrac GREEN/0; Pint GREEN/2 252 files.
- Снять `continue-on-error` после owning repairs и доказать CI exit propagation на намеренном нарушении.
- Привязать release к revision-pinned image и репетиции install/upgrade/rollback/restore.

## Граница P0

P0 подтвердил baseline и адреса дефектов, но не исправлял код, не
запускал full suite/parallel/coverage/mutation и не признавал дизайн-матрицу
доказанным runtime coverage. Поэтому отсутствие строки выше не
означает отсутствия других дефектов.
