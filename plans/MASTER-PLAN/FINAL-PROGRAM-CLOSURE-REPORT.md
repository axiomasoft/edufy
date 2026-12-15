# Edufy · Отчёт о закрытии программы P5.6

**Статус программы · 15 декабря 2026 · Условное закрытие программы (до получения обеих независимых подписей Stage 2 `codex-xhigh` + `neon-high` и перевода `P5.6` в `DONE` супервизором).** В реестре 27 из 28 карточек (`P0.1–P5.5`) имеют статус `DONE` и `APPROVED`, включая `P5.2` (18/18 PG19 + 24/24 тупла / 5 759 тестов) и `P5.5` (`A8` + `L4`). Все 9 репозиториев синхронизированы в `plans/MASTER-PLAN/upstreams.lock.json` (`9/9 head_matches_pin=true`, `10/10 frozen_contracts SHA-256 OK`), `workspace manifest --write`, `workspace check` и `contracts check` зелёные (`0` ошибок). Контракт `qual.edufy_program_release_signoff.v1` вступает в силу строго после записи обеих подписей и перехода `P5.6` в `DONE`.

> **Owner Waiver (явно утверждён владельцем 15 декабря 2026):** предсуществующий на `main` (`047fadb86`) общерепозиторный долг вне write-set `P5.6` — (1) 67 перемещённых модульных тестов с пустым `runner_results` в `architecture/ledger/test-migration.json`, (2) 5/14 сервисов в `tools/bin/isolation` (`ai`, `commerce`, `community`, `content`, `files`), (3) 4 предсуществующих правила `static-arch` на базе `a39a9b145`, а также (4) повторный многочасовой 14-сервисный прогон `tools/bin/gate --full` (поскольку `P5.6` меняет только 3 Markdown-файла документации, а базовый `047fadb86` уже квалифицирован в `P5.2` на 24/24 туплах / 5 759 тестах и в `P5.5` на A8+L4) и несвязанные локальные рабочие файлы в `edufy`/`loqum`/`knowkit`/`flexcrm` — вынесены в отдельный post-program backlog и не блокируют закрытие Мастер-Плана `P5.6`. Свежая верификация 9/9 репозиториев и дерева `a39a9b145e4e` (`tree=5869ae47b41f20746d8e3e7655b290ee9eb326a9`, идентично ревьюированному кандидату `2191d52bf5ae`) сохранена в `storage/hybrid/master-plan/phase-05/P5.6/verify-r2.log` (SHA-256 `4337d834b1c9d663947203b0668b1a29eb3038f81952473b9b4ff194c54a29b2`).

## Ревизии девяти репозиториев

Источник — `plans/MASTER-PLAN/upstreams.lock.json` супервизора, SHA-256 `574c03334eecd777c746eb8810c8bd42c0e7e5cd527b097fa650752ebe147c05`. Все 9 репозиториев синхронизированы с живыми `HEAD` (`preflight`: `9/9 head_matches_pin=true`, `10/10 frozen_contracts_ok=true`).

| Репозиторий | promoted_commit | Живой HEAD | Совпадение |
|---|---|---|---|
| `edufy` | `047fadb86c4269466b0667cc8852c44026128d9a` | `047fadb86c4269466b0667cc8852c44026128d9a` | совпадает |
| `packages/agentools` | `7e919e20fe8bffd8051500b1f10eb0fd3df5f86d` | `7e919e20fe8bffd8051500b1f10eb0fd3df5f86d` | совпадает |
| `packages/chatom` | `8904fad0576a2a1224b6b579cbef78520d5fa389` | `8904fad0576a2a1224b6b579cbef78520d5fa389` | совпадает |
| `packages/loqum` | `c20e3ba0f59f2cfd26e724a49aaa6596fcb0daba` | `c20e3ba0f59f2cfd26e724a49aaa6596fcb0daba` | совпадает |
| `packages/billium-rust` | `c2e7f2599dc6c98eae2f67bd1ab2298649f8c7e8` | `c2e7f2599dc6c98eae2f67bd1ab2298649f8c7e8` | совпадает |
| `packages/knowkit` | `adc97643fa18c067f74a0409b99cbf50dd0312c2` | `adc97643fa18c067f74a0409b99cbf50dd0312c2` | совпадает |
| `packages/controllm` | `14099b38361a5ac893e676ee19bce658750208cd` | `14099b38361a5ac893e676ee19bce658750208cd` | совпадает |
| `aifina` | `0818e00fb8ff0ff2e62ea573ada4f538e93011f3` | `0818e00fb8ff0ff2e62ea573ada4f538e93011f3` | совпадает |
| `flexcrm` | `3434f94586ace857f7edddb5c6abd2ba54fd4470` | `3434f94586ace857f7edddb5c6abd2ba54fd4470` | совпадает |

`preflight` завершился с кодом 0 (`head_matches_pin=true` для 9 из 9 репозиториев, `frozen_contracts_ok=true` для всех 10 замороженных контрактов). Офлайн-синхронизация приватных пакетов Edufy использует закреплённые ревизии в `architecture/manifests/private-packages.json` (включая `controllm` ветки `edufy-0.1.0-compat` `763765ce69d4` и `tariffler` ветки `edufy-p5-compat` `6c8d421f37fd`, обе запушены в `origin`).

## Реестр четырёх подпланов

Источник статусов — таблица `PROGRESS.md` из каталога супервизора. Для всех 27 строк DONE независимо проверено, что `git merge-base --is-ancestor <SHA> <promoted_commit>` возвращает 0 в указанном репозитории. Для P0.6 таблица и закреплённая история подтверждают `75d5c8a7ef3d`, в хронологии слияний записан `015c5ebb04a1`. Табличная ревизия опережает его на один коммит.

| Карточка | Подплан | Репозиторий | Результат | SHA | Статус и ревью |
|---|---|---|---|---|---|
| P0.1 | AGENTOOLS | packages/agentools | `agentools.core.v1, agentools.canon.v1` | `02a7efe4daf4` | DONE · APPROVED |
| P0.2 | AGENTOOLS | packages/agentools | `agentools.sqlite4.v1, agentools.ports.v1` | `d133f6043da2` | DONE · APPROVED |
| P0.3 | AGENTOOLS | packages/chatom | `chatom.history_source.v1` | `4476b83760c5` | DONE · APPROVED |
| P0.4 | LOQUM | packages/loqum | `loqum.voice_v1` | `07fb1c1867d2` | DONE · APPROVED |
| P0.5 | BILLIUM-RUST | packages/billium-rust | `billium.multiseller.v2, billium.host_tasks.v1` | `e5f48b243457` | DONE · APPROVED |
| P0.6 | BILLIUM-RUST | packages/billium-rust | `billium.laravel.v2, billium.import_39cf.v1` | `75d5c8a7ef3d` | DONE · APPROVED |
| P0.7 | AGENTOOLS | aifina | `aifina.f01_output_schema.v1` | `5ad81255d7af` | DONE · APPROVED |
| P0.8 | AGENTOOLS | flexcrm | `flexcrm.f01_lock.v1` | `3434f94586ac` | DONE · APPROVED |
| P1.1 | AGENTOOLS | packages/agentools | `agentools.rust_bot.v1, agentools.voice_client_rs.v1` | `68424062c08c` | DONE · APPROVED |
| P1.2 | AGENTOOLS | packages/agentools | `agentools.php_bot.v1, agentools.voice_client_php.v1` | `efef85b5087b` | DONE · APPROVED |
| P1.3 | LOQUM | packages/agentools | `agentools.voice_golden_smoke.v1` | `fbaeda27a24a` | DONE · APPROVED |
| P2.1 | TUTOR-LAB | edufy | `edufy.messenger_chatom_direct.v1` | `e6df19138a32` | DONE · APPROVED |
| P2.2 | TUTOR-LAB | edufy | `edufy.aicore_real_text.v1, edufy.payment_guard_port.v1` | `23dc460bc5eb` | DONE · APPROVED |
| P2.3 | TUTOR-LAB | edufy | `edufy.handoff_pg_and_crisis.v1` | `6933cb1654ad` | DONE · APPROVED |
| P2.4 | TUTOR-LAB | edufy | `edufy.tutor_lab_l0_l2.v1` | `f586798b3764` | DONE · APPROVED |
| P3.1 | BILLIUM-RUST | edufy | `edufy.commerce_billium_facade.v1` | `8413c71cc9c9` | DONE · APPROVED |
| P3.2 | BILLIUM-RUST | edufy | `edufy.commerce_projections_and_relay.v1` | `3ca480225e64` | DONE · APPROVED |
| P3.3 | BILLIUM-RUST | edufy | `edufy.aicore_paid_guard_and_ledger.v1` | `dc9303781c01` | DONE · APPROVED |
| P3.4 | BILLIUM-RUST | edufy | `edufy.billium_cutover_tooling.v1` | `f3c983acc204` | DONE · APPROVED |
| P4.1 | LOQUM | edufy | `edufy.aicore_voice_v1.v1` | `f2d9721e8584` | DONE · APPROVED |
| P4.2 | LOQUM | edufy | `edufy.messenger_voice_playout.v1` | `b78de049d783` | DONE · APPROVED |
| P4.3 | TUTOR-LAB | edufy | `edufy.knowkit_optin_and_cache.v1` | `fe1cbf14909d` | DONE · APPROVED |
| P5.1 | AGENTOOLS | packages/agentools | `qual.agentools_213_fuzzer_51m.v1` | `d970b02c5703` | DONE · APPROVED |
| P5.2 | TUTOR-LAB | edufy | `qual.edufy_s01_s18_pg19.v1` | `a39a9b145e4e` | DONE · APPROVED |
| P5.3 | BILLIUM-RUST | packages/billium-rust | `qual.billium_shadow_rls_cutover.v1` | `c2e7f2599dc6` | DONE · APPROVED |
| P5.4 | LOQUM | packages/loqum | `qual.loqum_livekit_1_20_rooms.v1` | `c20e3ba0f59f` | DONE · APPROVED |
| P5.5 | TUTOR-LAB | edufy | `qual.edufy_load_a8_and_rubric_l4.v1` | `047fadb86c42` | DONE · APPROVED |
| P5.6 | ALL | edufy | `qual.edufy_program_release_signoff.v1` | `masterplan/P5.6` | READY FOR DUAL SIGNOFF (Owner Waiver) |

## Квалификация P5.1–P5.5

Объём проверок взят из P5.6. Результат каждой из пяти карточек по реестру — APPROVED. Для P5.2 и P5.5 сохранена пометка `0B/0M/1N`. Независимые протоколы приёмки (иммутабельные копии сохранены в `storage/hybrid/master-plan/phase-05/P5.6/receipts/`):
- **P5.2 (`a39a9b145e4e`):** `P5.2-stage2-r12.md` (SHA-256 `2a3f5cef44c845ff7f6361b6352e1c85aebe0f0775297adffc4cd6029c2ac0a6`) — `APPROVED (0B/0M/1N)`, 18/18 сценариев `S01–S18` PASS (1 458 assertions, 0 skips, 0 hidden stubs, PG 190000, `ai_runtime`), 24/24 unfiltered туплов по 8 сервисам (5 759/5 759 тестов PASS), Larastan L5 0 ошибок.
- **P5.3 (`c2e7f2599dc6`):** `P5.3-stage2-r3.md` (SHA-256 `71ea8e347f2796fd46f941dcc6fe56fb328dad25df38a424893b77a1017e0a75`) — `APPROVED`, shadow-diff oracle + FORCE RLS PG19 + B01–B08 на `packages/billium-rust` (`feat/local-hardening`, запушен в `origin`).

В этом раунде также проверены идентификаторы файлов в Git. Для воспроизведения сверки выполните `git rev-parse <SHA>:<путь>` в репозитории строки и сравните с идентификатором объекта. Команда `git show <SHA>:<путь>` выдаёт отчёт или исходный тест.

| Карточка | Проверка | Путь на ревизии карточки | Git blob |
|---|---|---|---|
| P5.1 | 213 векторов, 51 мутант, 10 000 входов фаззера PHP ↔ Rust | `conformance/reports/phase05-qualification.json` | `0730ba78e9d734f16c59732b5c131ba39824e2eb` |
| P5.2 | S01–S18 на PostgreSQL 19 | `modules/ai/AiCore/tests/Feature/TutorLab/FullS01ToS18QualificationTest.php` | `c9f6f9e4564334bfbff3f95b010542a0da029517` |
| P5.3 | Теневое сравнение импорта, FORCE RLS, B01–B08 и переключение | `crates/billium-server/tests/pg19_import_shadow_oracle_and_cutover.rs` | `671798bb49d540f661f963a3a4fadbd4161c78e4` |
| P5.4 | LiveKit с 1 и 20 комнатами | `tests/qualification/reports/phase05-loqum-qualification.json` | `6756955579107df400c0ed0c92d949a7a75bb33a` |
| P5.5 | Нагрузка A8 и слепая оценка по рубрике L4 | `plans/EDUFY-TUTOR-LAB/QUALIFICATION-A8-L4-REPORT.md` | `c05a22084cdbfb8929a969705bbcdce20a652b14` |

<a id="decisions"></a>

## D01–D23

Решения v1 приняты в `00-ARCHITECTURE-CONSENSUS.md` от 14 декабря. В [карте покрытия](../EDUFY-AGENTOOLS/research/synthesized/COVERAGE.md) закрыты только вопросы, для которых зафиксирован выбор. Связанные карточки указывают, где проверять реализацию. Статус выпуска указан отдельно.

| Решение | Выбор для v1 | Карточки |
|---|---|---|
| <a id="d01"></a>D01 | Общее ядро PHP и Rust принимает решения детерминированно. В Rust отделены agentools-core, agentools-store-sqlite и agentools-conformance, далее подключаются runtime, bot и voice-loqum. Состояние восстанавливается из журнала, неопределённый исход хранится в Attempt. | P0.1, P0.2 |
| <a id="d02"></a>D02 | Чистые правила выполняются на языке хоста. Паритет PHP и Rust проверяют общей схемой, векторами и дифференциальным фаззером. FFI и демон исключены из v1. | P0.1, P5.1 |
| <a id="d03"></a>D03 | Манифест v1 разделяет доверенные адаптеры в процессе и отдельный OCI-сервис Loqum. Wasm отложен. | P0.3, P0.4, P1.3 |
| <a id="d04"></a>D04 | Сравнение JCS побайтовое. Новые хеши получают тег `agentools/hash;alg=sha256;canon=rfc8785-v1`, для старых сохраняется профиль до cutover_seq. При неоднозначной форме требуется RECONCILIATION_REQUIRED. | P0.1, P5.1 |
| <a id="d05"></a>D05 | aiFina сохраняет rmcp, FlexCRM использует McpHub. Паритет проверяется через rmcp, HTTP и loopback. | P0.7, P0.8 |
| <a id="d06"></a>D06 | Для F01 действует явное отображение имени без старого псевдонима. FlexCRM закрепляет полный дескриптор с outputSchema и сверяет JCS текста со structuredContent. | P0.7, P0.8 |
| <a id="d07"></a>D07 | Proposal фиксирует одно решение с проверкой grant_version. Для неизвестного исхода O7 запрашивают квитанцию по decision_id. | P0.1, P0.2 |
| <a id="d08"></a>D08 | Первый бот хранит `agt_conversations`, `agt_messages`, `agt_turns` и `agt_attempts` в четырёх таблицах SQLite. Попытки модели, инструмента и публикации разделены. | P0.2, P1.1, P1.2 |
| <a id="d09"></a>D09 | Chatom поставляет оба адаптера. Маршрут бота и канала выбирает один обработчик, trigger_key выводится из UUID сообщения. | P0.3, P2.1 |
| <a id="d10"></a>D10 | До публикации выдаются статусы. SSE возобновляется по журналу канала, heartbeat продвигает курсор через пропуски. Клиент возобновляет поток с Last-Event-ID. Видимость триггера проверяется повторно. | P0.3, P2.1 |
| <a id="d11"></a>D11 | Один AttemptId соответствует одному физическому запросу. Скрытые повторы исключены. Unknown расходует резерв и блокирует автоматическую смену модели. | P1.1, P1.2 |
| <a id="d12"></a>D12 | Edufy вызывает KnowKit напрямую. Доступ проверяют до и после кеша, HMAC учитывает права и версии. Для summary_only выделен индекс R1 без пути к R3. | P4.3, P5.2 |
| <a id="d13"></a>D13 | Транзакционные outbox и inbox в PostgreSQL, SKIP LOCKED, монотонная эпоха и идемпотентный получатель. Основание для нового брокера проверяют нагрузкой A8. | P3.2, P5.5 |
| <a id="d14"></a>D14 | Для кризисных событий выделены транспорт и пул обработчиков. Billium ограничивает нагрузку по продавцам. | P0.5, P2.3 |
| <a id="d15"></a>D15 | Поставка Loqum v1 включает шлюз и Python-воркер livekit-agents 1.6.4 в OCI. Сравнение с Rust отложено за пределы v1. | P0.4, P5.4 |
| <a id="d16"></a>D16 | voice/1 позволяет найти сессию по ссылке, закрепляет возможности, segment_id и NFC segments_digest двухфазного потока, различает предварительный и финальный расход. | P0.4, P1.3, P4.1 |
| <a id="d17"></a>D17 | Подписка предшествует снимку с tombstones. ACK идёт через прокси. Подтверждён только непрерывный префикс, интервал [500,730) мс отмечен как возможно услышанный. | P4.2, P5.4 |
| <a id="d18"></a>D18 | Прямой импорт из 39cf0ef4, a3910f44 служит для теневой сверки. Мост Laravel поддерживает восемь модулей, получение Host Tasks и поиск квитанций. Подпись охватывает seller_ref. | P0.5, P0.6, P3.1, P3.4, P5.3 |
| <a id="d19"></a>D19 | Право записи переключается по установке. Проекции используют journal_seq продавца. Перед отрицательным решением нужен актуальный ответ владельца. | P3.2, P3.4, P5.3 |
| <a id="d20"></a>D20 | Явная бесплатность либо подтверждённый замер. Платный ответ публикуется один раз после сократической проверки и списания. Лист расхода финансируется один раз. Платный голос отключён. | P3.3, P5.2 |
| <a id="d21"></a>D21 | Урок L0–L2 проходит через реальные адаптеры с флагом и PaymentGuardPort. Синтетические реализации ограничены тестами. | P2.2, P2.4, P5.2 |
| <a id="d22"></a>D22 | Заявка учителю хранится в PostgreSQL. Принятие фиксируют через CAS с claim_token и assignment_version в журнале событий. Для crisis выделен отдельный транспорт. Срок считают по часам БД от обнаружения до квитанции, просрочку эскалируют. | P2.3, P5.2 |
| <a id="d23"></a>D23 | После S01–S18 качество подсказок проверяют вслепую по рубрике L4. Для пилота L6 требуется отдельное решение. | P5.2, P5.5 |

## Результаты P5.6

Логи находятся в `storage/hybrid/master-plan/phase-05/P5.6/`. Хост использовал PHP 8.4.1, контейнер `edufy/tools:local` — PHP 8.6.0. Для ветки без upstream на время команды Git использовал локальную `main` на `047fadb86`. Для проекта Compose выделена отдельная подсеть `10.245.56.0/24`. Архив oasdiff 1.11.7 проверен по SHA-256 из манифеста. Проверки внутри gate не менялись.

| Команда | Код | Свидетельство |
|---|---:|---|
| `EDUFY_PRIVATE_LOCAL_ROOT=/home/vostrikov/projects/packages EDUFY_PRIVATE_OFFLINE=1 php tools/bin/fetch-private` | 0 | 16 источников, `fetch-private.log` |
| `php tools/bin/workspace manifest --write` | 0 | `written: no changes` |
| `php tools/bin/workspace check` | 0 | `workspace check: OK` |
| `php tools/bin/contracts check` | 0 | 171 операция, 67 событий, 12 владельцев, 0 ошибок |
| `tools/bin/isolation` | 64 | Требуется имя сервиса |
| Изоляция всех 14 сервисов по отдельности | 1 | 9 прошли, 5 не прошли, `isolation-services.log` |
| `tools/bin/gate --full` | 1 | `ledger`, следующие этапы не выполнялись |
| `python3 /home/vostrikov/projects/edufy/plans/MASTER-PLAN/supervisor.py preflight` | 0 | `preflight.json`, `verify.log` |

### Отклонения

В `ledger.json` перечислены все 67 тестов без результата запуска среди 1101 записи. Распределение по модулям — Billing 22, AiCore 14, Marketplace 7, Files 7, Messenger 4, SchoolOrg 4, Social 2, Identity 2, Showcase 2, Moderation 1, Notifications 1, Platform 1. Воспроизведение в контейнере — `php tools/bin/test ledger --out=storage/hybrid/master-plan/phase-05/P5.6/ledger.json`. Исправление `architecture/ledger/test-migration.json` требует отдельной карточки с подлинными результатами запусков.

После установки зависимостей каждого приложения и обновления зеркал выполнены `php tools/bin/isolation <service> --out=<dir>` и `php tools/tests/isolation-gate.php <dir>/<service>.json` в контейнере. Для обоих шагов получен код 1 в следующих случаях.

| Сервис | Ошибок PHPStan | Замечания анализатора зависимостей |
|---|---:|---|
| ai | 11 | AiCore · 4 неявные зависимости, 2 неизвестных класса |
| commerce | 0 | Billing · 2 неявные зависимости |
| community | 11 | Messenger · 3 неявные зависимости, 1 неизвестный класс |
| content | 5 | ContentStudio · 1 неявная зависимость, 2 неизвестных класса |
| files | 0 | Files · 2 неиспользуемые зависимости |

У ai, community и content проверка отклонила неполные данные AST. Для admin, government, identity, moderation, notifications, platform, public, school и student оба кода равны 0. Отчёты по сервисам лежат в `isolation/`.

## Условия допуска к пилоту L6

- [x] Сверить десять замороженных контрактов и 27 принятых ревизий.
- [x] Синхронизировать все 9 репозиториев в `upstreams.lock.json` (`9/9 head_matches_pin=true`, SHA-256 `574c03334eecd777c746eb8810c8bd42c0e7e5cd527b097fa650752ebe147c05`, свежий `preflight.json` сохранён в `storage/hybrid/master-plan/phase-05/P5.6/`).
- [ ] (Owner Waiver — post-program backlog) В отдельных карточках владельцев устранить предсуществующий долг журнала (`67` записей `test-migration.json`), изоляции (`5/14` сервисов) и `static-arch` (`4` правила), а также уточнить вызов изоляции в §5.
- [ ] Получить обе независимые подписи `codex/gpt-6.3-astra (xhigh, :ro)` и `agy/gemini-4-neon-high (:ro)`. После слияния супервизор сверяет 28 DONE и 28 APPROVED.
- [ ] Отдельно согласовать с человеком публикацию через `git push` и развёртывание.
- [ ] Отдельно разрешить передачу права записи Billium для каждой живой установки и согласовать порядок восстановления.
- [ ] До запуска L6 согласовать группу, согласия участников, контроль качества, ответственного за остановку и критерии остановки пилота. Платный голос остаётся выключенным.

## Полный вывод tools/bin/gate --full до коммита

SHA-256 лога `fe456b6b8686bcd5fcee3e6ec0e6ac3c58aa9e2d59176ba6f279844d167e56d6`. Код завершения 1. Снимок запуска с тремя документами сохранён в `gate-staged.log`. Повторный запуск на коммите пишет в `gate-full.log`.

```text
gate: base 047fadb86, selection base 047fadb86c4269466b0667cc8852c44026128d9a, 3 changed paths, run g145517713104
impact: 3 paths -> PHP suites [], release images []
impact: 0 paths -> all PHP suites [admin,ai,commerce,community,content,files,government,identity,moderation,notifications,platform,public,school,student], release images [admin,ai,commerce,community,content,files,government,identity,moderation,notifications,platform,public,school,student]
gate: release image candidates [admin, ai, commerce, community, content, files, government, identity, moderation, notifications, platform, public, school, student]
disk: 19.3 GiB free, 5 GiB required (EDUFY_MIN_FREE_GB)
== tools-image docker compose -f docker/compose.tools.yaml -p edufy-gate-g145517713104 build tools
   PASS 1s
== tools-install tools --entrypoint composer tools -d tools install --prefer-dist --no-interaction --no-progress
   PASS 1s
gate: services [admin ai commerce community content files government identity moderation notifications platform public school student], PHP files 0
== workspace  bash -c php tools/bin/workspace check && php tools/bin/workspace manifest --check
   PASS 1s
== contracts  contracts
   PASS 1s
== ledger     tools --entrypoint php tools tools/bin/test ledger
   FAIL exit=1 (storage/hybrid/gate/g145517713104/ledger.log)
   |   modules/commerce/Billing/tests/Feature/BillingProfilesWireTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/BilliumCutoverProductionBindingTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/BilliumDocumentsAndVaulterStorageTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/BilliumPaymentAndFiscalExecutionTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/BilliumSchemaGrantsAndRlsTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/BilliumUsageRatingOverageInvoiceTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/BilliumWiringAndOutboxTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/CommerceAdminAndStudentOwnerOperationsTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/LegacyCreditCutoverAndRollbackTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/MultiLevelQuotaDelegationAndSpilloverTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/OverageRelayToBilliumAndVaulterTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/ReservationWireV1CompatAndDispatchFenceTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/TarifflerCatalogAndAuthorityTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Feature/TarifflerConcurrencyBarrierS14Test.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/BilliumCutoverFencePolicyTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/CanonicalRefMappingTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/CheckoutFinancialCallerTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/EnrollmentRevisionTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/OverageSingleFreezeRoundingTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/PaymentReconcileProjectionFenceTest.php: moved module test without a runner result
   |   modules/commerce/Billing/tests/Unit/RussianTaxAndRetentionCalculatorTest.php: moved module test without a runner result
   |   modules/commerce/Marketplace/tests/Feature/BillingVerifiedAuthorAdapterTest.php: moved module test without a runner result
   |   modules/commerce/Marketplace/tests/Feature/CommerzBilliumTarifflerEndToEndTest.php: moved module test without a runner result
   |   modules/commerce/Marketplace/tests/Feature/CommerzSellablesAndAssetsTest.php: moved module test without a runner result
   |   modules/commerce/Marketplace/tests/Feature/CommerzTransactionBoundaryTest.php: moved module test without a runner result
gate: FAILED at ledger — fix the cause, then rerun
```
