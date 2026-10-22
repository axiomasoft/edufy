# Стратегия исполнения PLAN2 (временная папка `helper/`, удаляется в конце)

Источник плана: `academici/swissknifeman-axioma-workspace` →
`projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/` (plan.json, phases/P*/P*.json, phases/P4/P4.3/U*.json,
knowledge/*.json). Инструменты swissknifeman (`planner`, `plan.py commit`, orch) **не используем** — только git,
`tools/bin/*` этого репозитория и собственные проверки. Пункты и критерии плана не меняем; отличия — в
`DEVIATIONS` ниже.

## 1. Подход
1. Каждый unit плана режется на **под-итерации 15–25 мин** (`ITERATIONS.md`). Одна сессия = 1–2 под-итерации,
   жёсткий потолок ~35 мин (сессии умирают на ~40 мин).
2. Каждая под-итерация заканчивается **commit + push** в `feat/target-architecture` — прогресс виден сразу.
   Формат: `<type>(<scope>): <что> (PLAN2.P4.3/U1.2)`.
3. **Сначала код, потом тесты.** Пишем чистый финальный код по каталогу (`knowledge/remote-api-catalog`,
   копия identity — `catalog-identity.md`) и рецептам `knowledge/execution-model`. Без «пробных» версий.
4. Перед кодом unit'а — короткая **инвентаризация call sites** (grep), чтобы не переписывать дважды.
5. Не трогаем то, что делает интегратор (U10): `contracts/**` в consumer-юнитах, `apps/*/service.json`.

## 2. Что и когда проверять
| Когда | Проверка | Цена |
|---|---|---|
| каждая под-итерация | `php -l` изменённых файлов, `vendor/bin/pint --test <files>` (если есть), `php tools/bin/contracts check` при правке контрактов | секунды |
| конец группы (отмечено `T*` в ITERATIONS) | `tools/bin/suite <svc> <Module> application --filter=WireTest` / `unit` по затронутым модулям | минуты |
| конец пункта (1 раз) | `php tools/tests/target-architecture.php --section=selftest,<id>`, V2 contracts в docker, `tools/bin/gate main` (в фоне, один, с логом в `storage/`) | долго |
| impact (1 раз) | V5: `tools/bin/gate main --suites --only=...` | долго |
Длинные прогоны: только `nohup … > storage/helper-logs/<id>.log 2>&1 &`, отдельной под-итерацией, результат
читается следующей сессией. Никогда не два gate параллельно.

## 3. Отклонения от плана
Любое отличие структуры плана от кода (нет файла, лишний потребитель, конфликт имён) → строка в
`DEVIATIONS` (ниже) + решение. Технические — решаем сами. Архитектурные (новое имя вне каталога, PII,
авторизация ниже frontier, деньги/транзакции) — escalation: записать и спросить владельца, обходной код не писать.

## 4. Правила (жёсткие)
- Только ветка `feat/target-architecture`; обычный `git push`. **Без** force-push, rebase/amend запушенного,
  merge в `main`, `git add -f`.
- Токены никогда не печатать и не сохранять (push через helper вне репо с заголовком на одну команду).
- Не трогать dev `.env` и dev БД; тесты только на одноразовой `_test`-базе (`TEST_RUN_ID`, docker compose tools).
- Не ослаблять гейты: без `continue-on-error`, без роста baseline, без skip/fake.
- Нет HTTP внутри DB-транзакции; команды идемпотентны по `operation_id`; timeout = unknown без автоповтора.
- Удаление операции — только с записью в `contracts/_cutover/adr-007.json` в том же коммите.
- Не коммитить чужие несвязанные изменения рабочего дерева.
- Detached/долгие прогоны — только из неизменяемого снимка: `par-suites.sh` сам делает worktree из коммита временного индекса (HEAD + отслеживаемые и `add -N` правки)
  (`/workspace/.par-snap/<prefix>`), ci-local — из снимка скрипта. Правки дерева во время прогона не должны
  влиять на него; `EDUFY_PAR_INPLACE=1` — только если дерево не трогается. Новые файлы до запуска: commit или `git add -N`.
- Перед КАЖДЫМ коммитом: `helper/tools/precommit.sh` (workspace check + pint + contracts compat + php -l изменённых PHP + фильтр-тесты модулей).
- Git identity: автор последнего коммита (`Dmitry Vostrikov <vostrikovdv@yandex.ru>`) через `-c user.name/-c user.email`.

## 5. DEVIATIONS (план ↔ код)
- D-1: `modules/identity/Identity/src/Presentation/Internal/PrincipalHandlers.php` **уже существует**
  (principals.exchange/validate). План велит «create». Решение: `principal.resolve` добавить в него же,
  не ломая существующие методы.
- D-2: `account_reader.exists` (в `ops_absent`) используется в `content/ContentStudio`, `content/Tutoring`,
  `files/Files`, но у P4.3 нет consumer-юнита для content/files (каталог называет ContentStudio). Решение:
  доп. под-итерация U5b (content + files) перед U10, иначе V1 `ops_absent` не пройдёт.
- D-3: `ministry_authorization.*` → по правилу пункта министерские права уходят в локальный
  `Government\Authorization\MinistryGrantSource`, а не в identity.

- D-4: enum `permission` = `platform.administer`, `privacy_review.authorize`, `club_vetting.review`,
  `school.create` (из call sites, inventory-identity.md); `gov.*` остаются в Government.
- D-5: в `files/Files/src` вызовов identity нет — шаг 5b для Files = только фикстуры тестов.
- D-6: `contracts check` требует, чтобы `apps/identity/service.json` provides.http совпадал с operations.json,
  поэтому 7 новых id добавлены туда уже в 1.1 (план относит service.json к U10; остальное в U10 как было).
- D-7: окружение бокса: php8.4-cli + composer поставлены (tools/vendor, git-ignored); **docker нет** —
  `tools/bin/suite`/`gate` (docker compose tools) на этом боксе не запустить. Тест-пакеты T1–T5 гонять на
  локальной машине владельца или поставить docker отдельным решением.
- D-8: статусы principal.resolve берутся из полей User внутри identity (одобрено): `deleted_at`→erased,
  `merged_into_id`→merged, `blocked_at`→suspended, иначе active; нет строки → missing. `writable` = не erased и не
  merged (прежний assertWritable проверял только merge; suspended остаётся writable — вопрос для P4.4).
  `notifiable` = не erased (как прежний notification_recipient_ids). Возраст — через контракт StudentAgeReader;
  band `unknown` → null.
- D-9: consent.grant/revoke подтверждают актора через `ValidateActorCredential(actor_credential, audience =
  caller->service)`; нет/невалиден → `unauthenticated`, account ≠ request.actor_id → `forbidden`. Дубль
  operation_id обрабатывает WireKernel (IdempotencyRegistry), отдельной дедупликации в handler нет — проверить
  тестом duplicate в 1.9. Предположение «audience = сервис-вызыватель» подтверждено фикстурами (`ExchangeActorCredential(..., 'moderation')`).
- D-10: `decision_version` = `p<principal_revision актора>`; `club_vetting.review` в identity сейчас привязан к
  UnavailablePlatformModerationReader → evaluate/holders вернут `unavailable` (fail closed), как и прежние операции.
  holders поддерживается только для `platform.administer` и `club_vetting.review`.
- D-11 (пересмотрено владельцем): по образцу SchoolOrg identity получил свою таблицу команд
  `idt_wire_commands` (миграция `2026_10_22_100000_create_idt_wire_commands.php` + модель
  `Identity\Domain\Models\WireCommand`, immutable custody trigger) и `PostgresIdempotencyRegistry` в WireKernel;
  data-ownership дополнен 4 объектами + миграцией. Durable-дедуп consent.grant/revoke подтверждается тестом в T1
  (ConsentWireTest duplicate) — пункт P4.4 «verified-by-test».
- D-12: consumer-шаги сразу переносят свои ports[] в контракте (со старых op на новую) и добавляют новую op в
  `apps/<svc>/service.json` consumes — иначе `contracts check` красный до U10. Инструмент:
  `helper/tools/port_move.py` (post-condition: ни одна консолидированная op не теряет потребителей, новая получает
  перенесённые; self-test `helper/tools/port_move_selftest.sh`). U10 остаётся удаление старых op + cutover + генерация.
- D-13: `assertWritable` у потребителей остаётся K1 SQL-guard внутри транзакции (не wire): HTTP под транзакцией
  запрещён правилами плана. Вызовы principal.resolve внутри транзакции запрещены guard'ом в адаптере; call sites,
  делавшие чтение внутри транзакции, переносятся до неё (Marketplace RecordAuthorPayout.effectiveId).
- D-14: `workspace check` W8 (generated catalogs/MODULE_MAP устарели) — ожидаемо до 10.3 (генерация в U10);
  W10 падает без `.private/azguard-private` на боксе — окружение, не код.
- P-1 → `helper/PROPOSALS.md`.

- D-29 (review note, G-DET): `Government\Application\Vetting\ReviewerAdmission::advanceTestClock(float)` — тестовый хук в prod-коде (static offset mono+wall, сброс в tearDown ReviewerPreparationOwnerTest). На code review заменить на injected `Clock` (контракт времени в Runtime/Kernel, тест подменяет реализацию через контейнер), хук удалить.
- D-30 (5.6, #enforcement пара 3): `SettingsResolver::snapshot()` не открывает REPEATABLE READ транзакцию — значения и version читаются без общего снимка. Защита из таблицы пар не реализована; закрыть в Platform (5.7/5.8) + тест в SnapshotVersionTest. **[~] 5.6+:** вне транзакции `snapshot()` теперь в REPEATABLE READ READ ONLY. Не проверено тестом: тесты Platform идут внутри обёрточной транзакции (level=1), ветка RR не исполняется; во вложенном вызове гарантии нет. Тест без обёртки добавлен (SnapshotVersionTest D-30, зелёный); вложенный вызов — review item.

## 6. RESUME (промпт для новой сессии)
```
Репо edufy, ветка feat/target-architecture: git pull --ff-only. Docker (для T*): `pgrep dockerd || sudo sh -c 'nohup dockerd >/var/log/dockerd.log 2>&1 &'`; CI-зеркало — только на чекпоинтах (D-21); после dockerd — правила D-20b (iptables-legacy FORWARD для docker0/br-+); тест-пакеты — только `nohup … > storage/helper-logs/<id>.log &`; новый/переименованный тест → строка в architecture/ledger/test-migration.json. Прочитай helper/STRATEGY.md, helper/STATUS.md,
helper/ITERATIONS.md. Возьми ПЕРВУЮ неотмеченную `[ ]` под-итерацию (максимум 2 за сессию, ≤35 мин).
Сделай её по описанию, выполни её cheap check, отметь `[x] — одна фраза` (SHA видно в git log),
обнови STATUS.md (одна строка «последнее»), commit с суффиксом (PLAN2.P4.3/Ux.y), git push (обычный),
сверь `git ls-remote`. Отклонение от плана → STRATEGY.md §5. Отчёт по-русски в 5 строк и стоп.
```

- **D-15:** school `AccountReader::exists` = K1 `identity.assert_canonical_reference_v1` (не wire-операция, вызывается внутри транзакций) — остаётся как есть, аналог D-13.
- **D-16 (T1 env):** сборка `edufy/tools:local` падает: из box http://nginx.org:80 недоступен (https работает), deb.debian.org дал 500. Не баг кода; фикс — окружение (прокси для :80 / готовый образ) → решение (c): `docker/php/Dockerfile` переводит базовый `nginx.list` на https (отдельный коммит); deb.debian.org — один повтор при транзиентной ошибке.
- **D-17 (T1 env):** после фикса D-16 образ собран (со второй попытки: deb.debian.org-security дал транзиентный 500). Дальше `composer install` внутри контейнера ловит таймауты на `api.github.com`/`repo.packagist.org` (curl 28), хотя с хоста эти же URL отвечают за 0.2 с → проблема сети контейнеров (bridge/MTU/прокси 198.18.0.1), не кода. Кандидаты фикса: `docker run --network host` для suite, MTU `{"mtu":1400}` в daemon.json, или общий кэш composer с хоста.
- **D-18 (T1 env):** composer-кэш прогрет (`storage/hybrid/tools/composer-cache` = тот же путь, что у suite через bind-mount, compose не менялся; разовый `docker run --network host` с образом edufy/tools:local, скрипт /workspace/warm.sh). 9 из 13 apps ставятся из кэша. identity/government/school/community требуют приватные `.private/azguard-private` и `.private/chatom` (`tools/bin/fetch-private`, нужны AZGUARD_TOKEN/CHATOM_TOKEN) — на box их нет; T1 блокирован этим, не сетью.
- **D-19:** Social `ConsentHistory::synchronized` раньше брал advisory lock identity (`consent:<student>`). Через wire лок не передать → Social сериализует свои решения ревью локальным `pg_advisory_xact_lock('social.consent_review:<student>')`; гонка «отзыв согласия в identity ↔ решение ревью» больше не сериализуется глобально, ревью опирается на перечитанный consent.read. На ревью в P4.4.
  - **Митигация (предложение P4.4):** (1) `consent.read` возвращает `consent_revision` (монотонный счётчик записей согласия студента, из `idt_consents`); (2) Social фиксирует revision в решении ревью и перед commit перечитывает — несовпадение → `409 consent_changed`, ревью повторяется; (3) identity публикует `identity.consent.revoked` (outbox), Social-подписчик компенсирует: решения с revision < события помечаются `stale` и переоткрываются. (1)+(2) закрывают окно гонки синхронно, (3) — страховка на случай отказа перечитки.
- **D-20 (T1):** .private/ заполнен `tools/bin/fetch-private` (azguard — анонимно, public:true уже поддержан, фикс скрипта не нужен; chatom — CHATOM_TOKEN из файла только на время fetch). Прогрев кэша — с host uid (root-owned vendor ломал `rm` в vendor-sync). Suite требует ledger-статус для каждого нового теста → новые тесты регистрируются в `architecture/ledger/test-migration.json` (`moved`, runner_results заполняются после прогона) в том же коммите, что и тест. Добавлено в RESUME-правила.
- **D-20b (сеть контейнеров):** stale iptables-legacy `FORWARD DROP` резал трафик между контейнерами (pgsql timeout). Глобальную политику не трогаем; узкие правила (исчезают при перезагрузке, как dockerd):
  `for r in "-i docker0" "-o docker0" "-i br-+" "-o br-+"; do sudo iptables-legacy -C FORWARD $r -j ACCEPT 2>/dev/null || sudo iptables-legacy -I FORWARD 1 $r -j ACCEPT; done`
  Откат: `for r in "-i docker0" "-o docker0" "-i br-+" "-o br-+"; do sudo iptables-legacy -D FORWARD $r -j ACCEPT; done`. На хосте нужен rsync (vendor-sync).
- **D-21 (CI-зеркало):** `cordbox/edufy-mirror` (private). Пуш — `/workspace/bin/gtm.sh push https://github.com/cordbox/edufy-mirror.git feat/target-architecture:feat/target-architecture` (токен GITHUB_TOKEN_MIRROR только через header, не печатать, без force). **Правило: зеркало пушим только на чекпоинтах (T2, T3–T5 / конец P4.3), как тяжёлые прогоны; обычные шаги — только axiomasoft.** Первичный пуш сделан. `tests.yml` триггерится только на push в `main`/`*.x`, pull_request и cron → пуш фича-ветки run не запускает (0 runs); нужен PR в зеркале или ветка `main` там + секрет `CHATOM_TOKEN` (используется в 5 jobs). Права на Actions-настройки у токена нет (403).
- **Системный вывод T1:** для каждой новой wire-команды — authorizer в `HandlerRegistry::bind` (иначе 501), для query — явная проверка scope в handler. Добавлено как чек-пункт при ревью owner-шагов.
- **D-21b (CI-чекпоинт):** в зеркале создан `main` = merge-base с axiomasoft main (`14e08c3d`), открыт PR #1 `feat/target-architecture → main` (не мержить); секрет CHATOM_TOKEN добавлен пользователем. На чекпоинте: `gtm.sh push … feat/target-architecture` — PR обновится и запустит `Tests` (pull_request). Статус: `curl -H "Authorization: Bearer $GITHUB_TOKEN_MIRROR" https://api.github.com/repos/cordbox/edufy-mirror/actions/runs?per_page=5`. Фоновые прогоны T2: `/workspace/t2.sh` → storage/helper-logs/T2*.log.
- **D-22 (identity-факты внутри транзакций/FSM, системный sweep):** единый паттерн во всех 8 копиях `IdentityPrincipals` (Marketplace, Contingent, Journal, SchoolOrg, Clubs, Social, Messenger, Moderation): scoped-биндинг + memo (`known` для principal.resolve, `answers` для query-вызовов) + `prefetch(ids)` батчем до транзакции (best effort). Внутри транзакции отдаётся только прочитанное заранее; промах → `CapabilityUnavailable(..., 'prefetch_missing')` (fail closed, HTTP под SQL-локом невозможен). Точки prefetch: Contingent `TransferProcessHandler::attempt` (актор, для `TransferPolicy::release`→isPlatformAdministrator). Остальные пути (sweep, IdentityPrincipals-путь в FSM/TX):
  - Clubs `ClubVettingPolicy` canReview/actorIds (global_grants) — FSM; Moderation `SanctionsPolicy` canReview — FSM; при падении в T2 — prefetch через `call()` в ProcessHandler до fire.
  - Вне IdentityPrincipals (без guard, HTTP под FSM как и до P4.3, на ревью P4.4): guardianship-адаптеры (Contingent TransferPolicy/CanManageSchoolTransition linksParentToStudent, Clubs ClubMembershipPolicy/Guard, Showcase EnrollmentRequestPolicy, Clubs MembershipAuthorization) и AiCore Http* (RunDataAdmission, ConfirmAgentRun, ConsentExclusionReview). Предложение P4.4: тот же memo/prefetch в генераторе guardianship-адаптера и AiCore IdentityConsents.
  - Contingent/Journal `exists`, `assertWritable`, SchoolOrg `isMerged` — K1 SQL, транзакционно безопасны.
- **Precheck (0.1 с, до `php -l` каждого шага):** `php helper/tools/precheck.php` — R1 команда без authorizer, R2 query без scope-проверки, R3 HTTP-клиент внутри `DB::transaction`. Allowlist `helper/tools/precheck-allow.txt` (старые identity-операции до U10 + разобранные ложные срабатывания). Разбор первых находок: 6× Moderation R1 и government.vetting.approve — ложные (authorizer передан переменной), regex исправлен/allowlist; R2 `identity.contacts.resolve` — настоящий (без scope-проверки, PII) → исправлен. TODO: R3 на один уровень в `$this->method()`.
- **Чекпоинты:** промежуточные — `tools/bin/gate --suites` с impact-селекцией; полный gate только в T5. Зеркало — только после локально зелёного того же набора; висящие run на красном коммите — cancel через API. Отложено после P4.3: шаблон БД (5), параллельные модули (8).
- **D-21c:** в зеркале `main` (только зеркало) снят nightly `schedule` из tests.yml (`f4e772d9`), вызванный этим push run отменён.
- **D-22 sweep (статический, `helper/tools/tx_identity_sweep.py` + precheck R3 с одним уровнем `$this->method()`):** реальная находка — Journal `MarkDisputeWriter::open` (guardianship.read под `lockForUpdate`) → проверка до блокировки + сверка student_id под блокировкой. Notifications `ExternalIntentMachine` — ложное (вызов вне транзакции). Contingent TransferPolicy — исправлен ранее (`3344e9c7`). Government `ReviewerAdmissionOwnerTest` — не сетевой вызов в транзакции: тестовый стаб ждал старый путь `/is-platform-administrator`, теперь `/principal/resolve` (одноразово).
- **tests.yml** проверяется локально: `/tmp/yv/bin/python -c "import yaml; yaml.safe_load(open('.github/workflows/tests.yml'))"` (venv + pyyaml).
- **T2 доп. (сессия 11:37):** (1) In-transaction fetch в `IdentityPrincipals` (7 копий) теперь fail-closed `CapabilityUnavailable prefetch_missing`, а не LogicException: тесты с RefreshDatabase всегда внутри транзакции, прежнее поведение (Unavailable → отказ) сохранено. (2) Clubs IoTest: смена identity-фактов = новый запрос (`forgetScopedInstances` + повторный resolve сервиса). (3) Government/Journal `*RunsAloneTest` (`integration.*` в run-БД): P4.3 не трогал packages/outbox, apps/*/composer, fixtures — классифицировано как pre-existing/окружение (схема создаётся owner-runtime/outbox фикстурами раньше по порядку); подтвердить на CI-чекпоинте. (4) Notifications `NotificationPartitionTest` (password auth для notifications_runtime): тест и его роли не менялись в P4.3, hba scram-sha-256 нормальный — открыто, подтвердить на CI-чекпоинте (если и там красный — отдельный пункт вне P4.3).
- **Speed (c):** Government kill/restart: env `GOVERNMENT_REPORTING_LEASE_SECONDS` (только в тестовом killed-воркере, 2 с; прод 60 с). Clubs ambient (120 с) — ещё не сделано: требует разбора таймаутов в ClubMembershipIoTest.
- **D-23 (env-падения подтверждены локально, без CI):** baseline `aa1b17d5` в worktree `/workspace/edufy-base`. (a) `NotificationPartitionTest` проходит отдельно и на baseline, и на HEAD; корень — тест менял пароль общей login-роли `notifications_runtime` на свой секрет, и идущий следом `WireDurabilityTest` (OwnerRuntimeFixture, provisioned секрет) получал auth failed → тест берёт `EDUFY_TEST_OWNER_PASSWORD` (`990b6917`). Полный Notifications 47/47. (b) `*RunsAloneTest`: полный Government на baseline тоже красный (173/174) → pre-existing; корень — `db provision` ставит техническую схему `integration` в run-БД, проверка изоляции считала её чужой → `AssertsRunIsolation` исключает `integration` (`a82de20f`), не skip.
- **Параллельные модули:** `tools/bin/suite` сериализует install vendor через `flock` (`cd60fabf`); `helper/tools/par-suites.sh` — по дорожке на сервис (EDUFY_PAR_LANES=2 по умолчанию, 15 ГБ RAM/8 CPU).
- **Clubs ambient:** после D-22 (fail-closed без HTTP) 7 кейсов по ~0.5 с вместо 120 с суммарно — ускорение получено без изменения таймаутов.
- **Шаблон БД (migrate-once):** не сделан — `tools/bin/test` делает provision+migrate на каждый запуск модуля (стр. 682/757/938); нужен template DB per service+hash migrations. Следующий шаг.
- **D-24 (ReviewerPreparationOwnerTest нестабилен под нагрузкой):** отдельно 2×HEAD + 2×baseline зелёные (3-й прогон не понадобился). Под параллельной нагрузкой — 503 вместо 404: окно свежести наблюдения `ReviewerAdmission::fresh` = 2 с (прод), а чтения у owner-runtime (files/identity) под нагрузкой его превышают. Детерминированный фикс без retry/skip: только при `APP_ENV=testing` окно можно расширить через `GOVERNMENT_VETTING_FRESHNESS_SECONDS` (не меньше 2); тест поднимает served runtime с окном 5 с, а «поздние» кейсы ждут ровно FRESHNESS+0.1 с.
- **Шаблон БД (migrate-once) — разбор:** каждый `tools/bin/suite` поднимает свежий pgsql (`down -v`) и делает provision+migrate один раз на запуск модуля; накладные ~50 с на запуск (тесты ~97 с, весь прогон ~150 с), из них migrate — часть. Template DB внутри одного контейнера ничего не даёт (там одна миграция), а template между запусками требует постоянного pgsql, что ломает изоляцию `down -v`. Решение: для полных прогонов — режим `tools/bin/suite <service>` (все модули сервиса в одном контейнере/установке) + параллельные дорожки по сервисам; template DB не вводим (предложение P-2 в PROPOSALS: общий pgsql на T-прогон с template per service+hash миграций, если накладные станут доминировать).
- **D-25 (T2F no-tests):** baseline `aa1b17d5` даёт то же самое: Tutoring unit — нет `tests/Unit` ни на baseline, ни на HEAD (5b не виноват) → честно объявлено в `apps/content/service.json suites_absent` (`Tutoring:unit`, раннер сообщает no-tests, а не PASS); Messenger application — все 11 файлов отложены в ledger ещё до P4.3 (diff ledger по Messenger пуст), exit 3 = штатный no-tests.
- **T2F полный параллельный прогон:** 30 suite за 13.5 мин (3 дорожки) против ~60+ мин последовательно; после фиксов зелёные все модули с тестами.
- **D-21d (зеркало, T2-чекпоинт):** PR #1 был `dirty` (конфликт: mirror-only правка tests.yml на main против правок tests.yml в feat) → pull_request не запускался. Исправлено новым коммитом на mirror main `4f5f89c3` (вернул исходный tests.yml, без force), PR close/reopen → run `39789023424` (pull_request, b4fd4339). Выяснилось: default branch зеркала = `feat/target-architecture`, т.е. nightly берётся из tests.yml фичи (в origin schedule остаётся), правка main на расход не влияла. PAT не может менять default branch (403 Administration). Ветка `mirror-default` создавалась под смену default branch; после D-26 (nightly удалён в 4ffe8df1) действие пользователя **не требуется** — запрос снят. Push-run на main отменён.
- **U10.1–10.3:** 30 legacy-операций удалены (60 схем, 5 handler-классов, маршруты, 5 старых WireTest → ledger `replaced_by:` новые Boundary-тесты), adr-007 +30 записей с replacement, 7 новых → `active`. Journal K1-порты (`exists`, `notificationRecipientIds` через `identity.assert_canonical_reference_v1`) из ports[] удалены как не-wire (как Contingent, D-15). 10.2: все оставшиеся `Unavailable/Identity*` привязаны (AiCore fail-closed без wire, ErasureTombstones/AnonymizedActors не трогались) — удалять нечего. 10.3: export + manifest --write, `workspace check` без ошибок (W8 закрыт).
- **CI run 39789023424 (T2-чекпоинт, b4fd4339):** «Workspace rules» красный только W8 (устаревшие сгенерированные каталоги) — ожидаемо до 10.3, закрыто в 10.3.
- **U10.4:** positive-control `"operations":162` → 139 (= 162 + 7 − 30); харнесс писал N2-фикстуры в `SchoolOrg/src/Infrastructure/Unavailable/`, которой после P4.3 нет → `mkdir -p` в базе харнесса. contracts-negatives 102/102.
- **CI run 39789023424 — причины красных job (все исправлены локально):** (1) Workspace rules — W8, закрыто 10.3; (2) Test contours + CI negatives B7 — ledger `AccountHistoryOwnerBindingTest` без runner_result, закрыто в `bc8f9f30`; (3) pint (весь код) — `helper/tools/precheck.php` и `ClubMembershipIoTest` (sed после pint); (4) Isolation government — shadow-зависимость `ext-ctype` (`ctype_digit` в env-lease, D-23c) → `preg_match`; (5) Wire contracts — тот же W8/ledger (проверю на следующем чекпоинте).
- **Системно (precheck-рутина):** перед коммитом — `pint --test` по всем изменённым файлам *после* последней правки (не до sed), `php tools/bin/test ledger`, и для правок `modules/*/src` — `tools/bin/isolation <svc>` (4 с, ловит shadow-зависимости ext-*); vendor-sync перед isolation.
- **D-26 (nightly CI отключён по решению пользователя, 2026-10-22):** из `.github/workflows/tests.yml` на feat/target-architecture (ветка по умолчанию в зеркале) удалён `schedule:`, коммит с `[skip ci]`, запушен в origin и в зеркало. Вернуть — только по решению пользователя.
- **D-27 (F-4 решение пользователя):** principal.resolve `writable` = true только при status active (suspended/merged/erased/missing → false); описание в response-схеме, тест suspended→false. Потребители поля `writable` не читают (grep): запись защищена K1 SQL `assert_canonical_reference_v1` (absent/merged — референциальная целостность; блокировка не мешает ссылаться на существующий аккаунт).
- **D-28 (P-3 решение пользователя):** единый chassis-guard: `WireClient::refuseInsideTransaction(probe)` (packages/wire, без зависимостей), probe регистрирует `OutboxServiceProvider` (outbox теперь явно требует edufy/wire — была теневая зависимость; 12 lock'ов: только reference + require). При открытой транзакции: call → unavailable/not_applied `wire.in_transaction`, postBytes → 0. ServiceTestCase пишет baseline уровня RefreshDatabase-обёртки. Убран дубль в Notifications HttpAccountReader; memo-гарды IdentityPrincipals (prefetch_missing) оставлены — у них своя семантика. Suites: 12/13 OK; Government — 2 падения при прогоне 13/13 оказались флейками D-24 (перезапуск: application 18/18, integration 18/18); guard на сервере не срабатывал.
