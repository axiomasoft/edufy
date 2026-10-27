# D29 — 2026-10-27, актуальный статус

P4.5 зарегистрирован штатным planner как `done_with_deviations`, U1–U4 accepted.
Код repair6: `c0d4d039`. Сверка source/dirty/locks и S1–S8:
`plans/2026.10.19-№1-TARGET-ARCH/artifacts/p45-d29-registration-20261027/verification.json`.
Фактические repair6 V1–V5 exit0, coherence 8/139, delivery 5/63,
invariants 13/67, version 6/28, static 32/32; Content 126/7584 и Marketplace 9/22
в application и integration. 19 deferred Content не PASS.
5.9 — эти receipts сохранены; 5.10 — native-регистрация завершена по D29.
Старые V6 RED сохранены; repair6 V6 не запускался, полный G-DET и release readiness
отложены к P7.3. Полный `ci-local all` не подтверждён. Push/merge не выполнялись.
Текущая работа — P4.6/U1, начиная с 6.2/W11; существующий 6.4 сохраняется.
Работа в основном checkout, без обязательных snapshots; общий heavy lock сохранён.
Ниже — исторические записи, их прежние pending и условия закрытия заменены D29.

# STATUS — PLAN2, локальное продолжение 2026-10-26

**Текущий вход:** `plans/ACTIVE.md` и `plans/2026.10.19-№1-TARGET-ARCH/autopilot-handoff.md`.
Владелец разрешил «исправляй все»; повторного ок на этот объём не требуется.
План и три autopilot-файла зарегистрированы commit `7a5a603f5` в workspace.

- P4.3 завершён исторически: зеркало `39799787382` на `388898bd`, 34/34 success.
- P4.4: требуется восстановление регистрации исходного round2; третий full review не запускать.
- P4.5: исправлены RR/commit-order change_seq, event v2 с service-owned fanout,
  cache-upgrade, snapshot_v2 metadata и injected Government Clock.
- Реальные scoped proofs: SnapshotCoherence 8/8, 135 assertions; Government integration
  25/25, 1111 assertions. В Moderation 11 invariants прошли; свежая DeliveryTest 4/4,
  59 assertions доказывает S4, конкурентный P1 и успешный cold HTTP pull T1.
  Исправлены production ContractCatalog binding и service-derived caller.
- Precommit завершён с exit 0: 9 статических шагов, 547 tests PASS / 6157 assertions
  в пяти модулях. 16 deferred остаются nonpass; Identity filter дал no-tests и только
  class-load smoke. Raw receipts: artifacts/local-repair-20261026/precommit-summary.json.
  Первое падение сохранено: style issue и исчерпание Docker pools устранены; собственный
  precommit Compose project освобождается до suites. Чужие сети не трогались.
- Полные V5/V6/G-DET и `ci-local all` ещё не подтверждены; внешнего push/CI не было.
- P4.6: сохранить готовое 6.4; после приёмки P4.5 продолжать проверку/доведение 6.2.
- Чужое изменение `.gitignore` сохранено. Только игнорируемые retired directories
  apps/academy и apps/learning обратимо архивированы в `.git/edufy-retired-apps/20261026T233400/`.

## Локальный процесс

Bootstrap: `docs/03_Dev/Local_Tooling_Bootstrap.md`. Прогоны из immutable снимков,
общий heavy lock FD200, строгие exit/nonempty receipts; unit без PostgreSQL.
Одна DB lane по умолчанию: роли принадлежат общему PostgreSQL cluster.
Технические логи — `storage/helper-logs`, долговечные proofs — в плане.
Никаких cloud dockerd/iptables обходов; PR #15 в main никогда не мержить.

## Исторический журнал облачного исполнения (до 2026-10-26)

# STATUS — PLAN2 (2026.10.19-№1-TARGET-ARCH), обновлено 2026-10-22

**Где остановились:** P4.2 закрыт кодом — коммит `aa1b17d5` «consolidate club membership and public owner APIs
(PLAN2.P4.2)». **Следующий — P4.3** (identity): в плане `status: todo`, все 10 юнитов `todo`; в коде новых
операций нет — `contracts/identity/http/v1/operations.json` содержит 35 старых операций, ни одной из
`identity.principal.resolve|guardianship.read|consent.*|global_grants.*`.

## Готово
- P1 фундамент, P2 инструменты, P3 слияние cells (Clubs→school `16e624b7`, review P3.3 `cc98d09d`)
- P4.1 school owner API `539c1f56`; P4.2 club membership/public owner APIs `aa1b17d5`

## Впереди
P4.3 identity → P4.4 review P4.1–P4.3 (read-only) → P4.5 settings snapshot → P4.6–P4.12 → P5 контуры → P6 → P7.

## Источники (academici/swissknifeman-axioma-workspace, main)
- `projects/edufy/plans/ACTIVE.md` — активный план = TARGET-ARCH
- `projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/plan.json` (правила, цель)
- `.../phases/P4/P4.3.json` + `.../phases/P4/P4.3/U1..U10.json` (юниты)
- `.../phases/P4/P4.4.json`, `.../phases/P4/P4.5.json`
- `.../knowledge/remote-api-catalog.json` (#identity → копия `helper/catalog-identity.md`),
  `.../knowledge/execution-model.json` (рецепты), `.../log.jsonl` (лог исполнения)
- Критерий: `tools/tests/target-architecture.json` секция `identity` (ops_present / handler_bound /
  producer_test / ops_absent — 30 удаляемых).

## Последнее
- 2026-10-22: создан `helper/` (стратегия, статус, итерации). Код P4.3 ещё не начат.
- 2026-10-22: 0.1 инвентаризация готова → следующий 1.1 контракты.
- 2026-10-22: 1.1 контракты (7 draft ops) → следующий 1.2 principal.resolve.
- 2026-10-22: 1.2 principal.resolve (код, без регистрации — 1.7) → следующий 1.3 guardianship.read.
- 2026-10-22: 1.3 guardianship.read (код) → следующий 1.4 consent.read.
- 2026-10-22: 1.4 consent.read (код) → следующий 1.5 consent.grant/revoke.
- 2026-10-22: 1.5 consent.grant/revoke (код) → следующий 1.6 global_grants.
- 2026-10-22: 1.6 global_grants (код) → следующий 1.7 регистрация.
- 2026-10-22: 1.7 регистрация → следующий 1.8 WireTests.
- 2026-10-22: 1.8 WireTests principal/guardianship (написаны) → следующий 1.9.
- 2026-10-22: 1.9 WireTests consent/grants (написаны). U1 код готов → следующий T1 (нужен docker), параллельно можно 2.1.
- 2026-10-22: D-11 → ревью P4.4; 2.1 Marketplace principal-адаптеры → следующий 2.2.
- 2026-10-22: 2.2 Marketplace consent/guardianship/grants → следующий 3.1 Government.
- 2026-10-22: 1.10 durable idempotency identity → далее port_move guard, 3.1.
- 2026-10-22: guard port_move (post-condition + selftest).
- 2026-10-22: 3.1 Government account reader → следующий 3.2.
- 2026-10-22: 3.2 Government ministry (локально, удалён Unavailable) → следующий 4.1 Notifications.
- 2026-10-22: PROPOSALS.md (P-1); 4.1 Notifications → следующий 5.1.

## Журнал эффективности (план vs факт, перезапуски)
| Шаг | План, мин | Факт, мин | Перезапуски / причина |
|---|---|---|---|
| U1.x identity-операции | 20–25 каждый | ~8–12 | 0 |
| U5–U9 потребители | 15–25 | ~6–12 | 0 (кодом), ошибки всплыли в T1/T2 |
| T1 identity wire | 15 | ~180 (окружение) | 6: docker build сеть (D-16), composer (D-17), права vendor/rsync (D-18), iptables FORWARD (D-20b), 5 багов кода (authorizer, scope ×2, тест-данные ×2) |
| T2 (1-й проход) | 30 | ~60 | allowlists старых op (A), HTTP в транзакции (D-22), тесты старых путей |
| T2r/T2s перепрогон | 20 | ~25 | prefetch LogicException в RefreshDatabase-транзакции; scoped memo в Clubs IoTest; стаб старого пути Government |

**Паттерны → корректировки ITERATIONS:** (1) каждый шаг-потребитель сразу ищет тестовые allowlists/стабы по старым op-id и путям (`rg "<old op>|<old path>" modules/*/*/tests`) — иначе это всплывает в T2; (2) precheck R1/R2/R3 + `tx_identity_sweep.py` до `php -l`; (3) новые клиенты с памятью — сразу тест на «смену фактов = новый запрос».
| D-23 env-падения (baseline worktree) | 20 | ~45 | 2: первый фикс изоляции (только integration) оказался неполным — owner-схемы тоже ставятся в run-БД |
| D-24 flake ReviewerPreparation | 20 | ~35 | 1: расширение окна сломало «поздние» кейсы → задержки выведены из той же константы |

**Паттерн:** проверки, завязанные на время (окна свежести, lease), под параллельной нагрузкой — сразу выносить окно в одну тестовую константу, которую используют и сервер, и задержки теста.
| U10 cutover (30 legacy ops) | 4×25 | ~70 | 1 mirror-прогон красный: W8 (нужна генерация), ledger runner_result, pint, ext-ctype shadow dep, export drift |
| U11 ci-local.sh + T3–T5 | 25 | ~90 | 3: wire ContractsTest стоял 223 с P4.2 (маскировался CI), pint парсил bash-heredoc в tools/bin/gate, locks/db-clean-install без composer/CI-env на хосте; порча запущенного скрипта при его правке (→ запуск из снимка) |

**Ретро P4.3.** План ≈ 10 ч, факт ≈ 14 ч; ~40% перерасхода — окружение (T1) и CI-only проверки, не воспроизводимые локально.
Системные исправления: `helper/tools/ci-local.sh` (все job'ы tests.yml локально, `CI_ONLY=`), параллельные полосы сюит по сервисам,
prefetch вне транзакций (D-22) + sweep, тестовые окна времени через одну константу. Правило: зеркальный push — только после
полностью зелёного `ci-local.sh all`; локальный прогон ≈ 45 мин против ~40 мин CI и без риска красного прогона.

**P4.3 DONE (2026-10-22).** Зеркало: прогон 39799787382 на 388898bd — completed/success, 33/33 job'ов зелёные (первый же прогон после ci-local, 0 перезапусков; запись «Isolation ai in_progress» — зависшая финализация на стороне GitHub, все шаги завершены). Следующий: P4.4 review (4.4.1).

## 2026-10-22 ~17:12 UTC — 5.2 event WIP
- DomainEvent/OutboxWriter: registry `scope` (school|platform, default school); platform → school_id null; school path unchanged.
- Event class + registry entry (scope=platform) restored; publish in mutate tx.
- Tests fixed: EventRegistryIntegrityTest module_short, DomainEventsTest expected names.
- OPEN: SettingsHierarchyTest still hits assertColumn/storedId → registry definition apparently без scope в рантайме; разобрать. Тесты на оба случая scope ещё не добавлены.

## 2026-10-22 — 5.2 событие закрыто
- Корень прошлого падения НЕ stale vendor (diff -rq vendor==packages; ошибочное чтение grep -c): TenantSqlGuard отверг INSERT строки outbox с school_id=null под школьным tenant.
  Фикс: OutboxWriter пишет platform-событие (registry scope=platform) в явном TenantKey::platform() контексте; guard не ослаблен.
- Tooling: `vendor-sync.php check` + `tools/bin/suite` check_app — rsync -nc сверка vendor/edufy/* с path-источниками для сервиса и owner-приложений перед тестами; drift = hard stop.
- Тесты: DomainEventsTest (platform scope без school_id из school/person tenant; школьное событие требует school_id; неизвестный scope отвергается); SnapshotVersionTest T3 чужой scope + payload события.
- Контракт contracts/platform/events/platform.settings.snapshot_changed/v1.schema.json.

## 2026-10-22 17:20 — p56 / Clubs red / 5.5 (часть)
- p56: Moderation int/app 107/107, Platform int 109/109; Clubs int 4 err: mock definition() ×2 vs ×4 — реальная причина: DomainEvent и OutboxWriter читали реестр повторно. Fix: definition один раз в конструкторе, `DomainEvent::$platformScoped`, writer использует его. Clubs filter 5/5.
- 5.5: миграция stale_revision + strict_keys; PolicySnapshot::markStale (монотонно, jsonb_exists_any — `?|` ломает PDO), isFresh, lastKnown; remember сохраняет stale_revision > version, лог settings_snapshot_conflict (S2). ReadsPolicySnapshot: S1 pull K∪keys, S5 в транзакции, S6 fail-closed / stale-served + лог. T4–T6 зелёные.
- Осталось 5.5: Platform `freshness` в каталоге + `strict_keys` в ответе snapshot; доставка snapshot_changed потребителям (handler + inbox dedup).

## 2026-10-22 17:40 — снимок для прогонов / 5.5 (Platform freshness)
- par-suites.sh: прогоны из worktree-снимка (`git stash create`, vendors hard-link, логи в основном дереве); правило в STRATEGY §4.
- Проверено: ledger — новые тесты `moved` c original_sha256=null (хеш не нужен). ci-local `CI_ONLY=static` НЕ запускал pint (regex совпал только с static-arch) → pint нашёл 2 стиля в тестах, исправлено; запуск: `CI_ONLY='^quality/pint$' helper/tools/ci-local.sh static`.
- p58: Clubs 156/156, Moderation 110/110, Platform 109/109. G-DET: 20/20 annual OK, идут 5× government.
- 5.5: set_definitions.freshness (strict|eventual, из каталога), SettingsResolver::snapshot → strict_keys; тест S5 зелёный.
- БЛОК: добавить strict_keys в ответ platform.settings.snapshot v1 нельзя — contracts compat: N-1 потребитель (additionalProperties:false) его отвергает. Нужен v2 операции или ослабление схемы v1 → решение пользователя. Хендлер/контракт откатил.
- Осталось: доставка snapshot_changed потребителям (handler + inbox dedup), затем 5.6.

## 2026-10-22 17:45 — snapshot_v2 / invalidator
- par-suites первый прогон (p59) выявил баг: `git stash create` падает на `add -N` файлах → тихо брался HEAD. Переделал на коммит из временного индекса; повторный p59 — снимок содержит новые файлы (проверено).
- platform.settings.snapshot_v2 (= v1 + strict_keys, required), v1 без изменений; carrier (ReadsPolicySnapshot) переключён на v2, отсутствие strict_keys → недоступно.
- PolicySnapshotInvalidator (consumer_key outbox.policy_snapshot_invalidator, carrier_inbox dedup, markStale) + тест: Moderation 6/6.
- Platform v1/v2 тест упал 503 (школа без ancestry) — поправлен, проверка в p60.
- Осталось 5.5: регистрация invalidator как подписчика snapshot_changed во всех carrier-сервисах (subscribers + handlers map).

## 2026-10-22 18:05 — precommit / подписка invalidator
- helper/tools/precommit.sh (workspace check + pint + contracts compat) — правило в STRATEGY §4. Для b532483d: check/compat OK, pint FAIL (2 теста) → исправлено.
- Подписка: Platform registry subscribers += outbox.policy_snapshot_invalidator; OutboxServiceProvider регистрирует handler во всех сервисах, кроме владельца Platform.
- Найдено p61: маршрут /internal/v1/settings/snapshot-v2 не был в routes.php (v2 давал 404) → добавлен; тест v1/v2 — registerScope country.
- p60: Moderation 111/111; Platform 110/111 (этот тест). p62 (Platform/Moderation/Clubs) — проверка.
- G-DET: 20/20 annual, full 1/5 OK.
- FIX красного 3877cb98 (не прогнал Platform до коммита): EventRegistryReader требует handler для subscriber и ключ с префиксом модуля → handler объявлен в Platform registry, ключ platform.policy_snapshot_invalidator. p63 filtered: Platform 54/54, Moderation 6/6. Полный p64 запущен.

## 2026-10-22 18:20 — precommit c тестами / par-suites группы / 5.5 закрыт
- precommit.sh: + фильтрованные integration тесты затронутых модулей (registry/boot по именам классов + изменённые тесты; packages/* → Platform + Moderation). Фильтр по имени метода давал ложные падения (DomainEventsTest::test_registry_* требует owner-runtime фикстуры полного прогона) → фильтр по классам; rc=3 (no-tests) не ошибка.
- par-suites: setsid на весь прогон и на каждую lane, pgid в storage/helper-logs/<prefix>.pgids; `--stop <prefix>` (проверено: процессы и worktree удалены); новый запуск с тем же prefix сначала stop.
- OutboxServiceProvider: special-case НЕ дубль — потребители не грузят реестр Platform; сделан безусловным (handler во всех carrier). Тест регистрации у потребителя (Moderation).
- p64: Platform 111/111, Moderation 111/111, Clubs 156/156. 5.5 [x].
- G-DET: full 2 rc=1 — разбор.

## 2026-10-22 18:40 — G-DET reviewer класс-широко
- 503 в full-2 (test_retained_..., первый send): ReviewerAdmission::fresh — окно наблюдения по hrtime внутри запроса (FRESHNESS=5 c) + проверка wall≈mono; под нагрузкой запрос > 5 c → Unavailable. Тот же класс, что TTL: бюджет по стенным часам.
- Fix для всего класса: окно 120 c во всех runtime; истечение — инъекцией часов `ReviewerAdmission::advanceTestClock()` (только testing; сдвигает и mono, и wall), сброс в tearDown; 2 usleep(FRESHNESS+0.1) заменены.
- Диагностика: единый assertStatus() (status+body+trace) для всех 37 вызовов send/local/filesStatus.
- Остаток класса: TTL actor credential 60 c (identity) — если тест > 60 c, увидим по диагностике.
- Проверка: 5× полный `suite government` detached из снимка (gdet worktree на новом коммите).

## 2026-10-22 ~18:10 — 5.6, gdet2
- pint на 01b3942d: OK. D-29 (advanceTestClock → injected Clock на ревью), D-30 (Platform snapshot без REPEATABLE READ, пара 3 #enforcement).
- 5.6 [x]: PolicySnapshotInvariantsTest +P1/P2/P4; Moderation filter 10/10.
- gdet2 full-1 FAIL: compile fatal — static property со значением в `final readonly class ReviewerAdmission` (01b3942d красный для всего Government application/integration). Исправлено: offset вынесен в `ReviewerAdmissionTestClock`. Системно: precommit делает `php -l` изменённых PHP (фильтр-тесты не грузили класс). gdet2 перезапущен на новом коммите.
- par-suites: без префикса/с `-x` → usage, exit 2 (раньше `--help` создавал снимок).

## 2026-10-22 ~18:20 — G-DET класс времени
- 503 из gdet2 (fence approve, elapsed 148 мс): НЕ TTL, а мой баг — offset advanceTestClock копился и старил следующие наблюдения.
- Единые часы `VettingClock` (hrtime/microtime + offset) для ВСЕХ окон свежести Government vetting (ReviewerAdmission и freshPrescreen в MinistryVettingProcessHandler); наблюдение, начатое после сдвига, им не старится. CurrentModerationObservationOwnerTest: 2× usleep(2.05s) → сдвиг часов.
- Остаётся реальное время: тест с TTL credential (expires_at выдаёт Identity в другом процессе) — следующий шаг: TTL/clock для Identity в testing.
- precommit на этом коммите: workspace/compat/lint OK, Government filter 7/7; pint исправлен и перепроверен (OK). Полный Government — gdet2 5× в фоне.
- D-30 тест и 5.7 не начаты (лимит времени).

## ~18:30 — D-30 тест, 5.7
- D-30: тест вне обёрточной транзакции (rollBack(0) → snapshot([]) → beginTransaction): SET TRANSACTION RR READ ONLY первым, затем чтения; SnapshotVersion 5/5. Вложенный вызов — без гарантии (review item).
- 5.7 [~]: см. ITERATIONS. precommit: smoke грузит классы модуля из рабочего дерева (vendor — install-time копия), docker без stdin (иначе съедал цикл).
- Review item: Identity credential TTL на реальном времени — делать только если gdet2 покажет TTL-падение.

## ~18:35 — vendor-sync, 5.7 isolation, 5.8
- vendor-sync check/sync покрывает ВСЕ path-пакеты installed.json, включая модули (проверено: check commerce видит edufy/billing, marketplace). Устаревшая копия в vendor дерева — только потому, что suites идут в снимке; suite синхронизирует перед прогоном. Правки не нужны.
- Watchdog compat red: это незакоммиченная работа 5.8 в дереве (58b444f3 ops не удалял, его precommit compat = тот же шаг ci-local). Исправлено retirement-записями adr-007 (как P4.3). В precommit добавлен `contracts check`+`export --check`: compat не ловил расхождение service.json provides.events (snapshot_changed с 5.5).
- gdet2 на 6b5870a7: full 1–3 rc=0, идут 4–5.

## 5.9 (v59 @a060565f, dirty=0, под heavy-lock)
- static: ci-negatives B6 красный — static-arch копия без apps/*/tests (NoSharedRolePasswordRotationTest из 8bdd6e79). Исправлено в ci-negatives.sh, проверено (45 rules, 0 failed). Остальной static пока зелёный.
- Впереди: isolation, затем V5 (gate origin/main), затем V6 (список из плана, вкл. platform = T7).
- Нужно: ci-local сейчас запускает из снимка только сам скрипт, а дерево берёт как есть (CI_LOCAL_SNAPSHOT=$PWD). Черновик снимка через worktree: /tmp/p510/ci-local-snapshot.patch.txt — внедрить после v59.
- (снято 19:30) обход lock в precommit удалён: CI_LIGHT + свой compose-проект; БД — только под lock.

## 2026-10-22 ~19:20 — 5.10 закрытие P4.5 (черновик; [x] после цепочки v62)
- Харнесс: ci-local из worktree-снапшота (763604fd), run-dir внутри снапшота + preflight записи из контейнера (c4bf6bea), heavy-lock, уникальные TEST_RUN_ID, preflight pgsql; precommit — свой summary, wire-unit/negatives при изменении контрактов.
- Цепочка v62 (/workspace/v62-chain.sh, сводка /workspace/v62-chain.summary): V5, V6 (список плана), gdet2 Government ×1 — снапшот c4bf6bea под lock, после v61 static+isolation.
- Журнал эффективности P4.5:
  - G-DET: ~8 итераций; корень — реальное время в тестах Government (offset advanceTestClock копился) → VettingClock. Урок: сразу один управляемый clock на класс проблем.
  - Счётчик операций сломался дважды (139→135) — guard оставлен, precommit теперь его гоняет.
  - Пересечение тяжёлых прогонов (gdet2+gate+ci-local) дало ложные красные (DNS 198.18.x, too many connections) → heavy-lock.
  - ci-local читал живое дерево → коммит посреди прогона испортил v59; потом symlink логов не виден в контейнерах (v60). Урок: правка харнесса → smoke одного шага до полного прогона.
  - Реальные регрессии, найденные checkpoint'ом: V1 (объекты change_seq без классификации), ledger (runner_results), B6 (static-arch копия без apps/*/tests).
- Review items: Identity TTL clock (G-DET TTL-падений не было); D-29 advanceTestClock → injected Clock.
