# История передач (архив, решение PA3 2026-10-14)

## История — C5.1 Moderation (волна C)

Волна C начата по **owner GO 2026-10-11** (Дмитрий): выполнена только C5.1, C1.1 не начата.
Строка «следующая работа — независимый recheck B5.1» ниже устарела: recheck не выполнялся и заменён
решением владельца (`status.json` → `owner_authorization.wave_C`).

C5.1 status: **ready_for_review**. Текущий файл итерации — [grok/iteration.md](grok/iteration.md),
пакет — [grok/results/C5.1.json](grok/results/C5.1.json), предложения и decisions_needed —
[grok/wave-C-proposals.md](grok/wave-C-proposals.md).

- Moderation — владелец verdict: `moderation.prescreen.request` синхронно возвращает verdict по
  owner/object/revision/hash/policy (snapshot или Files ref), product таблицы не читаются. held = неполный
  verdict; revoke — именованный, идемпотентный, публикует `moderation.verdict.revoked`.
- Reports/held-message cascades именованы и идемпотентны (`source_key`, `held_message_key`).
- Crisis работает при выключенных AI/commerce: человек + audit `moderation.crisis.manual_without_ai`.
- Consumer adapters 7 портов (community/commerce/content/school) — HTTP wire вместо `pending:C5.1`
  Unavailable; результаты с contract double — component, не интеграция.
- Готово (a)(b)(c) + reconcile сирот (только отчёт). Интеграция с реальными product owners — в их итерациях.
- Gate: `g1711093225838` suites ×15 green (110: 85 passed, 19 no-tests, 6 skeleton, 0 failed), единственный красный
  isolation-community (shadow ext-mbstring из `mb_substr`) исправлен; повторный `tools/bin/gate` `g1759033291818` PASS.
- Mirror CI: 85c42b76 красный (V1, таблица без data-ownership) → fix 8ad83d51 →
  [run 38165535190](https://github.com/edufier/edufy/actions/runs/38165535190) 38/38 success. Gate получил шаг `db`.

## Выравнивание с mirror main (2026-10-11)

Решение владельца: 7 коммитов `mirror/main` разобраны по файлам — [grok/main-alignment.md](grok/main-alignment.md).
Cleanup main (3423 пути, списки `grok/removed-from-tree-2026-10-10*.txt`) применён заново; перенесены фиксы
isolation/new-service, шаг CI transport proof, статусы приёмки волны A; B1.1 main заменён линией feat;
затем `git merge -s ours mirror/main`. Восстановление удалённого: `git restore --source=cec7b5ea|85e63cec ...`.

## История — оставшиеся CI исправления B5.1

status: **ready_for_review**; review: **needs_changes**. Независимый recheck ещё не выполнялся.

База `a86b5c88`; исправленный code SHA `5285fc0d5526229269cb9af3948e66538de6be24`. Свежий clone вне dev-workspace.
Пакет результатов: [results/B5.1-ci-fixes.json](results/B5.1-ci-fixes.json).

- Lock independence разрешает заново только path packages, сохраняя внешний lock; оба приложения и оба режима проходят.
- Прямые CDA dependencies взяты из CI artifacts; добавлены узкие require и необходимые locks. Foreign modules, исключения и новые baselines не добавлялись.
- Application использует owning contracts для K2, Files bytes/scan и Platform retention/carriers. Membership API Contingent вынесен в Contracts с aliases старых FQN; Deptrac baseline уменьшен на четыре пары.
- Marketplace fixture использует отдельный Identity app и реальные `identity_runtime` / `commerce_runtime`, canonical IDs и настоящий K1. Timetable mocks соответствуют TenantKey contract.
- N9 использует действительно пустой disposable discovery (exit 3); non-skeleton `--allow-empty` отвергается даже при наличии тестов (exit 64). B7 проверяет текущий diagnostic; Pint negative принимает обычный и структурированный fail output.

Scoped PHP8.5.8: Marketplace application/integration по 9/26, Files 16/114,
Platform 98/550, School component 8/99, Timetable reader 4/12, Government grants 1/9.
Failed/errors/skipped=0; Marketplace deferred18, Timetable7, Government15 не считаются PASS.
PHP8.4.26: 12 isolation gates, Deptrac0/1656, static-arch10/0, whole Pint PASS,
CI negatives47/47. Runner PHP8.5.8:21/21. SQL PHP8.4.26: K1 15/15, K2 19/19.

[Tests run 38147991327](https://github.com/edufier/edufy/actions/runs/38147991327) — **38/38 jobs success** на `62ddd22e196ed8e4fdcbb7cbbb1c0c839fca49b1`;
[CI gate](https://github.com/edufier/edufy/actions/runs/38147991327/job/114496549721) **success**.
Workspace/locks, isolation15/15, Deptrac → static-arch → Pint, все suites,
runner negatives21/21 и CI negatives47/47 реально исполнены.
CI host PHP8.5.11; tools runtime PHP8.5.8 по тому же immutable base pin, что проверен локально.
Полные counts/TEST_RUN_ID/commands/job URLs/artifact URLs — в [results/B5.1-ci-fixes.json](results/B5.1-ci-fixes.json).
Собственные Docker containers3/network1 удалены; собственных ресурсов осталось0.
Основной run38147990544 не стартовал из-за billing; это не blocker и не результат проверки кода.
 Неизменённая волна A локально не повторялась.
Девять Notifications deferred сохраняются; независимой приёмки нет. Следующая работа —
**независимый recheck B5.1**, лимит циклов не сброшен, волна C не начата.

Полные локальные логи — ignored storage, облачные источники — сохранённые GitHub run/artifact URLs.
Код, fixtures, scripts, locks и краткие результаты находятся в Git; предыдущий /tmp не нужен.

## Стабилизация перед волной C (2026-10-11)

Волна C (C5.1…C6.2) разрешена владельцем; эта запись — только стабилизация, C5.1 не начата.
Причины падений A/B и меры — [grok/stability.md](grok/stability.md). Кратко: диск box (Docker vfs)
заполнялся образами → `tools/bin/doctor disk|prune` и preflight в `image build`; локальные
`apps/*/vendor` хранили устаревшие зеркала path-пакетов → `tools/bin/gate` переустанавливает их как CI;
CI-проверки впервые исполнялись после push → `tools/bin/gate` перед каждым push.
Зеркало private: fetch/push только через `storage/hybrid/mg.sh` (обычный `git fetch mirror` → 403;
`cannot lock ref` был следствием полного диска).

## Историческая передача

# Передача — B5.1 fix cycle 1 (2026-10-11)

Финальный CI на зеркале: [run 38142682020](https://github.com/edufier/edufy/actions/runs/38142682020), code SHA `ec12722107f52695be5a9756c4edea4234027cc7`, 19 success / 19 failure, CI gate failure. DB clean install и suites Government/Notifications/Platform/Community PASS. Полный пакет для облачного продолжения — [grok/results/B5.1-mirror-ci.json](grok/results/B5.1-mirror-ci.json); зависимости от локального /tmp нет. Следующее действие — независимый recheck B5.1, accepted запрещён.

Government CI contours: все тесты выполняются, строгий owner-only и K1 owner-boundary используют разные TEST_RUN_ID/БД. Полный wrapper 8/8 PASS. Последний полный mirror CI на 72d82c68: 18 success/20 failure; accepted не выставлен. Пакет [grok/results/B5.1-ci-contours.json](grok/results/B5.1-ci-contours.json).

CI follow-up: [results/B5.1-ci-followup.json](grok/results/B5.1-ci-followup.json). Mirror CI обнаружил реальные ошибки; добавлены скачивание pinned Chatom и установка отдельных fixture-owner apps. Повторный run ожидается, статус needs_changes сохранён.

B5.1 **ready_for_review**, review **needs_changes** до независимой перепроверки.
Следующая работа — **независимый recheck B5.1**. Пакет: [grok/fix-B5.1.md](grok/fix-B5.1.md),
результаты: [grok/results/B5.1-fix-1.json](grok/results/B5.1-fix-1.json).
F1–F11 исправлены; actual real LOGIN/concurrency/images и scoped suites прошли.
Девять Notifications deferred не запускались. Actions billing остаётся внешним
CI-ограничением; accepted/done не выставлены. Исходный независимый вердикт
сохранён; цикл 1 из максимум 2. Свежий clone `/tmp/edufy-b-fix-20261011`,
логи `/tmp/edufy-b-fix-evidence`. Dev окружение не использовано.

## История до исправлений

# Передача разработки Grok Code — 2026-10-09, редакция 4

Текущая инструкция: [grok/README.md](grok/README.md). Ветка
`feat/edufy-hybrid-2026-10-08`. Реализует Grok, проверяет Codex.

## Сейчас (2026-10-11)

Источник правды — [status.json](status.json). **B1.1–B4.2 done. B5.1 ready_for_review.**
Независимое ревью Codex конца волны B: **needs_changes**, F1–F11 в
[grok/review-B-verdict.md](grok/review-B-verdict.md). Проверенный tip
`60ac46b73dc448d8cb0d4de67bbc9194d80b9e8f`; свежий clone
`/tmp/edufy-b-review-VC53XXbY/repo`. B1.1–B4.2 отдельно не гейтятся;
их механизмы проверены на точке B5.1. Следующая работа — исправления B5.1
и ограниченная перепроверка, максимум два будущих цикла fix→recheck.
C5.1 следующей работой не назначена, волна B не принята.
Смена owner `identity.consent_audit` и `government.identity.ministry_context` принята.
Кластер `edufy-k1b22a` с базой `edufy_clean_k1clean2` не использовать.
A5.2-5 остаётся внешним блокером биллинга и не запрещает старт B по разрешению
владельца. Оно не отменяет review.md §6: живой
[Actions run 38114193779](https://github.com/axiomasoft/edufy/actions/runs/38114193779)
и ci-gate красные (`runner_id=0`, `steps=[]`, billing), поэтому accepted
запрещён. Доступ к репозиторию, pinned private packages и disposable БД
получен; оснований для blocked нет.

Реальные application-прогоны PHP 8.5: Identity 43/246, Files 16/114,
Platform 98/553, Notifications 15/73 tests/assertions, failed/errors/skipped 0.
Notifications deferred 9 не исполнялись. SQL fence 20/0, K1 15/0, K2 19/0,
role matrix 868/868; семь component suites и container-sweep зелёные.
Семь images собраны и проверены; runtime outbox sweep Notifications/Platform
падает, остальные пять стартуют. db verify — 33 V1 violations;
static-arch — 2 failed из 9 rules. Собственные negative probes воспроизвели
потерю получателя, отправку после отзыва, повтор submit при гонке, эффект
Platform без integration lease, чужой SQL в school catalog и маскирование
нового foreign SQL. Команды, grants, counts и пределы — в отчёте.

Codex изменил только документы ревью. Полные Journal/Clubs/Contingent,
девять чужих notification fixtures и остальные service images не считаются
пройденными. Миграция PHP — отдельная будущая задача владельца.
PR #14 не мержился; main, force-push и deploy не выполнялись.

## B5.1 — ready_for_review

Ниже сохранён пакет реализации Grok до независимой проверки. Его PASS и
перечень not_run не заменяют вердикт и реальные прогоны Codex выше.

- Notifications принимает `POST /internal/v1/intents/submit` и `status`. В намерении есть ссылка владельца (`audience_ref`), ревизия, purpose и версия, список получателей и ключ доставки. Тот же operation id и тот же input возвращают сохранённый intent. Другой input — 409. Тот же ключ доставки и тот же payload тоже возвращают сохранённый intent.
- Состояния внешней доставки: pending, submitting, confirmed, failed, uncertain, operator_needed. Timeout после принятия остаётся uncertain, повторный relay не вызывает submit. Строка, оставшаяся в submitting, сверяется только через status провайдера: absent снова pending с тем же ключом, unknown становится operator_needed.
- Чувствительный отзыв (`authorization_allowed` false) переводит ещё не отправленные intent в failed и провайдера не вызывает. Слитый получатель не получает отправку на старый id: пишется один successor в pending на канонический id.
- Identity `POST /internal/v1/contacts/resolve` отдаёт только канал `in_app`, канонический id и ревизию. Missing, revoked, deleted и цепочка длиннее 8 — отказ. Почта, телефон и имя не возвращаются.
- `ResolveRecipients` больше не читает Journal, Clubs и School. Аудитория берётся из `recipient_ids` события. У Journal, Contingent и Clubs есть свой `HttpNotificationIntent`.
- Провайдер в коде не открывает сеть и не подтверждает отправку. Проверки подменяют его песочницей. Crisis intent доходит до confirmed, когда порт AI бросает ошибку.
- Проверки: Notifications application `b51app6` 15/15, deferred 9; Identity contacts `b51id` 2/2; consent `b51cns` 5/5; адаптеры Journal, Contingent и Clubs по 1/1; boot notifications 3/3; ledger 478 files, violations 0; workspace OK; contracts check 216 ops, errors 0; compat breaking 0, waived 10.
- Не запускались образы, GitHub Actions, `db verify`, container-sweep и полные сьюты Identity, Journal, Clubs и Contingent. Девять фикстур уведомлений всё ещё строят модели чужого сервиса и не исполнялись. Dev-БД не менялась. `edufy-k1b22a` не использовался.
- Пакет ревью волны B: `grok/review-B.md`.

## B4.2 — done

- Platform хранит purpose, scope, deadline, закреплённый каталог владельцев и версию. У каждого владельца одна команда. `complete` только когда все ack текущей версии — `deleted` или `retained`. Hold, пустой владелец и ack прошлой версии оставляют заявку pending или blocked. Повтор не пишет вторую audit-строку. Platform не удаляет чужие таблицы.
- `POST /internal/v1/lifecycle/submit`, `status` и `ack` (`platform.lifecycle.ack`). Тот же operation id и тот же input возвращают сохранённый результат. Другой input — 409.
- `AccountRetentionClock` читает локальный ack identity. Нет ack — срок удаления неизвестен, партиция аудита не снимается. `LifecycleSchoolDirectory` отдаёт список из ack school. Нет текущего ack или пустой список — отказ, не пустой успех. `identity.users` и `org_schools` platform не читает.
- Команды `erasure:run`, `relay:sweep` и `retention:purge` открыты. Вторая реплика планировщика без lease печатает `blocked` и ничего не меняет. DDL партиций `audit_log` выполняется только как `platform_maintenance`. `platform_runtime` получает отказ до DDL. Пропавший carrier роняет purge явной ошибкой.
- Проверки владельцев: territory SQL по `org_schools` в SchoolOrg, tombstone файлов в Files, партиции уведомлений в Notifications (DDL только как `notifications_maintenance`), удаление пользователя в Identity. Skip нет.
- Проверки: application Platform `b42suite` 98/0; Files `b42files` 2/14; Identity `b42ident` 1/9; SchoolOrg `b42school` 1/4; Notifications `b42ntf` 4/15; ledger 473 files, violations 0; workspace OK; contracts check 216 ops, errors 0; container-sweep platform binding 0.
- Не запускались образы и GitHub Actions. `db verify` не запускался. Component-сьют platform в этой сверке не повторялся: отказ runtime и purge maintenance уже внутри `b42suite`. Dev-БД не менялась. `edufy-k1b22a` не использовался.

## B4.1 — done

- Platform отдаёт `POST /internal/v1/settings/snapshot` (`platform.settings.snapshot`). Ответ — `version` и действующие значения после обязательного floor. `scope_type` только school, ministry, club, person, platform. Пустой id принимается только у platform и не выбирает platform для остальных типов.
- Владельцы с `SettingsPort` держат `carrier_policy_snapshot` в своей схеме. Версия и срок свежести видны. Нет снимка, он устарел или версия не та — команда закрывается до бизнес-SQL. Неудачный вызов Platform не удаляет локальную строку и не подставляет значение. Локальное переопределение ниже floor отвергается. ministry и club — непрозрачные ступени platform (`carrier_table` null).
- Эффект, аудит и outbox владельца пишутся в одной транзакции. Откат снимает все три. Проекция `audit_projection` асинхронная: cursor, revision, одна строка на event id. Пока проектор не запущен, локальный аудит остаётся. Проектор не читает чужую схему.
- `TenantKey` заменяет классы chassis с именем School. Колонка `school_id` не переименована. Null id не становится platform. В `packages/kernel/src/StateMachine` доменного класса не осталось; `NamedStateMachine` остаётся в `packages/runtime`.
- Проверки: application `b41apps` 90/0; snapshot `b41verify` 6/32; unit `b41unit2` 4/8; component `b41comp3` 7/51 на одноразовом Postgres; container-sweep platform binding 0; ledger 468 files, violations 0; workspace OK; kernel phpunit 12/32.
- Не запускались образы и GitHub Actions. `contracts check` не запускался: схемы не менялись. Полные сьюты потребителей не запускались. Component на `edufy-k1b22a` отказался (exit 2): база `edufy_clean_k1clean2` без маркера прогона. Dev-БД не менялась.
- Утверждения, которым нужны чужие таблицы (`org_schools`, файлы, пользователи, партиции уведомлений), сняты с platform-сьюта. В чужой модуль они не переносились и не помечались skip. Команды erasure, relay sweep и retention purge остаются закрытыми до B4.2.

## B3.2 — done

- `files.commit_binding_v1(prepared_operation_id uuid, expected_revision integer)` возвращает void. Владелец — `files_k2` (`NOLOGIN`). `search_path` только `pg_catalog`, `PUBLIC EXECUTE` снят в том же шаге. `session_user` может быть только `academy_runtime`, `school_runtime` или `government_runtime`. `files_runtime` и `learning_runtime` получают 42501. `SET ROLE` не проходит. Временная функция с тем же именем не перехватывает вызов.
- Функция сверяет LOGIN с `caller_service` подготовленной строки и транзакционные `edufy.k2_*` с actor, object и scope этой строки. Срок, ожидаемая ревизия, чистый текущий вердикт и полный набор версий проверяются заново. Частичный набор, чужой actor/object/scope, просрочка, устаревшая ревизия и повторная привязка отвергаются. Потребление, `att_bindings`, `files.carrier_audit` и `files.carrier_outbox` пишутся в транзакции вызывающего.
- Порядок блокировок после K1 и блокировки доменного объекта: id версий файла по возрастанию, затем scan, binding и prepared, всё `FOR UPDATE`. `FOR KEY SHARE` не мешает смене неключевого вердикта. Поздний revoke запрещает новое скачивание и пишет `files.binding.revoked`. Уже зафиксированное доменное решение не откатывается.
- Approval клуба, contingent и министерства вызывает функцию на открытом соединении, когда в команде есть `prepared_operation_id`. Повтор с тем же request hash возвращает сохранённый результат и не вызывает K2 второй раз. Чужое использование operation id отвергается. Government больше не вызывает HTTP download Files внутри этой транзакции. 55P03, 40P01 и 40001 повторяют всю команду не больше трёх раз.
- Проверки: `k2-binding.sh` `b32bind5` 19/0; `db-clean-install` `b32clean` 36/0, matrix 868/0, verify violations=[]; Files application и integration `b32files` по 14/100; component 7/44; ledger 463 files, violations 0; workspace OK; contracts check 215 ops, 44 events, errors 0; container-sweep files/academy/school/government binding 0, known.json пуст.
- Не запускались образы и GitHub Actions. Полные сьюты Clubs, Contingent и Government не запускались. Dev-БД не менялась. `edufy-k1b22a` не использовался: на нём осталась неразмеченная база.

## B3.1 — done

- Files принимает `uploads/create` без байтов. Байты пишет только `POST /internal/v1/uploads/{id}/bytes` на диск files. sha256 и размер должны совпасть, иначе версии нет. Идентификатор версии равен upload id. Повторная запись других байтов отвергается.
- Job сканера стоит в очереди `files` (`tries=1`). Нет сканера или он бросает исключение — статус остаётся `pending`, `clean` не пишется. Скачивание разрешено только при текущем `clean`.
- Разрешение владельца объекта — существующие `school.visibility.check`, `academy.visibility.check`, `content.visibility.check`. Files сравнивает возвращённую ревизию с сохранённой. У government такой операции нет, вызов отклоняется. Новая операция не добавлялась.
- Prepare хранит точный набор (до 100), вызывающий сервис, объект, канонический account id, ожидаемые ревизии файла и скана, operation id и срок. Набор не потребляется. Это не K2.
- Download заново проверяет разрешение, чистый вердикт и срок. Публичная видимость этот шаг не пропускает. `storage_key` в ответе — непрозрачный receipt. Байты отдаёт маршрут files после тех же проверок. Отозванный receipt и чужая школа отвергаются.
- Журнал, Contingent, Clubs и Government вызывают Files через WireClient и падают в `CapabilityUnavailable` до SQL, если вызов не успешен. `files.attachments.owner-contract` доступен. В причине указано, что K2 остаётся на B3.2.
- Проверки: Files application `b31app2` 14/100 и integration `b31int2` 14/100, 0 skipped; component `b31guard` 7/44, включая tenant raw-SQL; Journal 6/9, Contingent 2/3, Clubs 1/1, Government 2/5; ledger 463 files, 0 violations; workspace OK; contracts check 215 ops, 0 errors; container-sweep files binding 0, known.json пуст.
- Не запускались образы и GitHub Actions. Полные сьюты Journal, Contingent, Clubs и Government, кроме фильтра HttpFiles, не запускались. db-clean-install не запускался. Component шёл на свежем disposable-кластере `edufy-test-b31guard`: на `edufy-k1b22a` осталась неразмеченная база `edufy_clean_k1clean2`. Dev-БД не менялась.

## B2.2 — done

- Identity ставит одну функцию `identity.assert_canonical_reference_v1(uuid)`. Она берёт `FOR SHARE` на строку `identity.users` в транзакции вызывающего. Слитый и отсутствующий аккаунт отвергаются. Функция ничего не возвращает и не делает `UPDATE`. Владелец — `identity_k1` (`NOLOGIN`), `search_path` только `pg_catalog`, `PUBLIC EXECUTE` снят в том же шаге.
- EXECUTE есть у 13 runtime: academy, ai, commerce, community, content, files, government, identity, moderation, notifications, platform, public_portal, school. `learning_runtime` не в списке и получает 42501. `SET ROLE` не подменяет `session_user`. Чужой `SELECT` по `identity.users` по-прежнему запрещён.
- Новые и изменённые ссылки зарегистрированы явно: 120 колонок, 81 таблица, 17 модулей. Локальный триггер вызывает функцию владельца. Неизменённая историческая ссылка остаётся. Новая сессия на alias по-прежнему отвергается. Online auth не заменён этим guard. Merge блокирует те же строки users в порядке id и повторяет команду при 55P03, 40P01 и 40001, не больше трёх раз.
- `assertWritable` у Journal, Contingent и Marketplace вызывает эту функцию. `effectiveId` и `historyIds` остаются `CapabilityUnavailable`: K1 не отдаёт историю.
- Проверки: `k1b22c` 15/0; Identity CanonicalAccount application и integration по 12/73; identity component 7/49; workspace OK; static-arch 9/0; ledger 458 files, 0 violations; `k1clean2` 36/0, verify violations=[], matrix 845/0; container-sweep identity, school, commerce binding 0.
- Не запускались образы и GitHub Actions. Черновые HTTP-операции canonical resolver не привязаны. Dev-БД не менялась.

## B2.1 — done

- Identity выдаёт cookie-сессию audience `identity` (cookie `identity_session`, CSRF), exchange opaque actor credential на 60 с (хранится только sha256) и online validate. Входной `actor_id` не становится principal. Merged, blocked, deleted, revoked и просроченная сессия не проходят. Отложенный эффект вызывает validate ещё раз. Недоступный Identity — `CapabilityUnavailable`, не гость.
- Principal в `packages/runtime` несёт id, audience, scope, expiry и session revision. Это не `Identity\Domain\Models\User`. Потребители не подключают user provider Identity.
- Школьные membership и permission читаются из таблиц school. Права министерства читает government через AzGuard 0.6 по своим staff-строкам. Админ-панель Identity даёт только `account.merge` и `school.create`. Клубные права academy не переносились в Identity. Chatom `Actor` в Messenger строится из account id; channel IO остаётся закрытым до C5.2.
- Проверки: identity integration `b21verify1` 33/188, 0 failed, 0 skipped; government `MinistryAzGuardGrantTest` 1/5 (`b21verify2`, deferred 15 — другие файлы); identity component 7/49; Messenger unit 1/8; wire `PrincipalClientTest` 2/9; ledger 458/0 violations; container-sweep identity/school/government/academy/community binding 0; workspace check OK.
- Не запускались образы и GitHub Actions. Журнал и contingent внутри identity не загружаются; кросс-сервисная функция K1 остаётся на B2.2. Чужие Unavailable-адаптеры school membership не заменялись wire-вызовом. Dev-БД не менялась.

## B1.2 — done

- Delivery в `integration`: `pending → leased → completed`, отдельно `dead`. Lease token и срок 30 с, attempts и `available_at` меняет только протокол. Очередь (`tries=1`) и локальный outbox больше не ведут второй retry.
- Короткая транзакция: `lockdelivery` проверяет fence до inbox и эффекта; inbox, эффект и ack коммитятся вместе. Откат не меняет retry; `retrydelivery` — отдельный шаг. Reclaim берёт тот же `FOR UPDATE` и не обходит удерживаемый lock.
- Долгий эффект пишется как `carrier_intents` и выполняется `IntentWorker` вне lock. Global delivered — все pinned recipients в `completed`, не публикация и не внешний вызов.
- Порядок по `integration.cursors` и aggregate revision. Stale и gap получают явную disposition. Unknown version остаётся в `dead` с payload; `replaydelivery` возвращает её в `pending`.
- Inbox retention 14 дней покрывает 8 попыток × 3600 с. Инв. 120 и его исторический PASS не переписывались.
- Проверки: delivery-fence 20/0 (`TEST_RUN_ID=b12fence2`); outbox-transport 8/8 и worker `jobs_left=0` (`b12keep1`); db-clean-install 36/36, verify relations=385 functions=29 fks=215 violations=[], matrix 824/0 (`b12clean1`); workspace 0; static-arch 9/0; ledger 455/0; container-sweep platform/school/notifications binding 0.
- Не запускались образы сервисов и GitHub Actions. `pending:B1.2` в test ledger не было. Dev-БД не менялась.

## B1.1 — done

- `packages/outbox` (`edufy/outbox`): локальные carrier-таблицы `carrier_outbox` / `carrier_inbox` / `carrier_audit` в каждой owner-схеме, relay с идемпотентным `integration.appendevt`, job `OutboxPublishedJob` (`tries=1`).
- Platform сохраняет свой outbox/audit (`domain_event_outbox`, `AuditRepository`) и вызывает тот же chassis-relay. `Cancellable` расширяет `Edufy\Kernel\Events\NotDurable` и в outbox не пишется.
- Schema `integration`: catalog, publications, deliveries, consumers. Таблицам нет DML-грантов. Runtime получает только USAGE и EXECUTE шести функций. Чужой consumer — SQLSTATE 42501.
- Первая публикация фиксирует получателей; новый подписчик старые события не меняет; retire не удаляет старую delivery.
- TableOwnership (A5.2-7): baseline 17, shrink-only, cap 19. Ledger-blocked foreign SQL исключён.
- Проверки: workspace 0; static-arch 9/0; ledger 455/0 violations; outbox-transport 8/8 и worker `jobs_left=0`; db-clean-install 36/36; matrix 824/0; container-sweep platform и school binding 0.
- Не запускались образы сервисов (диск). `pending:B1.1` в test ledger не было.
- Текст ниже — история входа в программу; текущее задание он не отменяет.

## Что изменилось в редакции 4

По указанию владельца («микросервисы в одном репозитории без
переиспользования кода, `apps/` и модули отдельно») механизм изоляции заменён
[ADR-006](../../docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md):
15 тонких Laravel-приложений `apps/<service>` с собственными Composer-графами и
образами, модули — пакеты `modules/<service>/<Module>`, chassis — `packages/*`,
межсервисные схемы — `contracts/`. Переиспользуемый шаблон для других проектов:
[Service_Monorepo_Standard](../../docs/03_Dev/Service_Monorepo_Standard.md).
Карта 14 владельцев + admin, одна PostgreSQL со schema/ролями, K1/K2,
outbox/inbox, протоколы B–D и поправки V1–V7 сохранены.

## Состояние

A1 done (ownership, ledger 5697 code links/5189 межсервисных, budgets,
FOUNDATION crosswalk). Прежний A2 (один root, компилятор замыкания, launch
controller, native authority) выведен из эксплуатации: его код удаляется в
A2.5, числа 0/15 closures, 0/56 pairs, 0/112 boots — история. Новая A2 не
начата: 0/15 приложений, 0/21 модулей в `modules/`, 0/56 ролей из образов.
A3–D4 не выполнялись.

## Дальше

1. P0: tooling, legacy baseline, закрепление private пакетов. Private refs в
   `composer.lock` не проверены как commits, CI клонирует плавающие ветки.
   У Grok есть доступ ко всем сторонним/private пакетам (AzGuard, Chatom,
   SocKit): получить их, закрепить точные commits, не выдавать за blocker.
2. A2.1–A2.3: chassis-пакеты, перенос модулей, 15 приложений → review A2.3.
3. A2.4–A2.5: изоляция до 0 чужих классов, 56 ролей из образов, удаление
   legacy → review A2.5.
4. A3–A5 → review A5.2; B → review B5.1; C (Moderation первой) → review C6.2;
   D → финальное review D4.1.

## Очистка и история

Тяжёлые артефакты прежнего A2 удалены в `c144021b`
([cleanup](grok/cleanup.json)); оставшиеся 505 retained inputs читает только
legacy tooling и удаляются в A2.5. Что из прежних идей переносится, а что
отменено — [unfinished-notes](grok/unfinished-notes.md). История Git не
переписывалась; три остановленных BuildKit-контейнера не трогать.

## P0 — done (2026-10-09)

- Private sources pinned: `architecture/manifests/private-packages.json` —
  `axiomasoft/azguard-private@de09959e` (core+context, 0.3 line), `axiomasoft/chatom@2c453552`.
  Lock references `bc51b4dd…/541444cc…/73fac310…` are not commits (full fetch); per-app locks are
  regenerated in A2.3. CI now uses `php tools/bin/fetch-private` (secrets `AZGUARD_TOKEN`,
  `CHATOM_TOKEN`) instead of the floating `feat/core-morph-type` (absent on the remote).
- Tooling: `tools/composer.json`+lock (phpstan/larastan, deptrac, pint, rector,
  composer-dependency-analyser, testbench 11, opis); container `docker/compose.tools.yaml`
  (`tools`, profile `baseline` = `legacy` + disposable `pgsql`). fetch-private runs on host/CI (needs git).
- Legacy baseline (`grok/results/P0-legacy-baseline.json`): root at HEAD does not boot
  («APP_RUNTIME is required and must be explicit.»); pre-hybrid `94bae3c5`: 1826 tests,
  1785 pass (each with a missing-.env warning) / 11 fail / 30 error; 24 errors are
  `no partition of relation "notifications"` for the current date. Boot: console 182 ms, http 175 ms, 0 SQL.
- Legacy marked (`LEGACY.md` in app/Runtime, scripts/hybrid, architecture/{composition,authority};
  comment in bootstrap/runtime.php); `scripts/hybrid/artifacts.py` still refers to the renamed
  compose file — legacy, removed in A2.5.
- Open for later: SocKit repository not reachable with the provided token (C5.2).
- Next: **A2.1** (chassis packages kernel/runtime/testing).

## A2.1 — ready_for_review (2026-10-09)

- `packages/kernel` (`edufy/kernel`): 40 classes from `Platform\Contracts|Domain\Models|Infrastructure\{Lifecycle,StateMachine,Tenancy}`
  renamed to `Edufy\Kernel\{Audit,Events,Lifecycle,StateMachine,Settings,Support,Tenancy}` (map in `grok/results/A2.1.json`),
  no `class_alias`; school tenancy in `Edufy\Kernel\Tenancy` (documented exception). `KernelServiceProvider` is a plain provider
  (local = autoloadable in the service); the App\Runtime witness/admission is gone, so `scripts/hybrid/test-kernel.php` and
  `test-registry-provenance.php` (legacy) no longer pass — removed in A2.5.
- `packages/runtime` (`edufy/runtime`): `Service::configure()`, `/up`, JSON errors, `CapabilityUnavailable` → 503 envelope,
  `UnavailableAction/Command`, principal guard failing closed until B2, service-prefixed defaults, no event discovery.
- `packages/testing` (`edufy/testing`): generic `TestResourceGuard`, `ModuleTestProcess`, `ModuleTestCase` (Testbench);
  `tests/Support/TestResourceGuard.php` is a root adapter (same call sites; `TEST_LEGACY_COMPOSITION` retired).
  `ModuleTestSelection` stays in root (domain lists) → decisions_needed.
- Root `composer.json`: path repos + `edufy/kernel|runtime` (require) and `edufy/testing` (dev); kernel classmap removed; lock +7 packages.
- Ledger: `architecture/ledger/hybrid-progress.json` (kernel 40 symbols / 2755 links; contracts 40 `pending:A5.1`, 2 `pending:A2.2`).
- Deptrac on Modules identical to base (35 violations, 232 uncovered). Legacy suite not_run (root unbootable as in P0).
- Owner instructions 2026-10-09 applied:
  - AzGuard is public: `fetch-private` fetches it anonymously (`"public": true`), `AZGUARD_TOKEN` optional; CHATOM_TOKEN still required.
  - Latest HEADs pinned (exact SHA): azguard-private `fb89b1b3` (main, 2026-10-09; package now `axiomasoft/azguard`,
    `azguard-context` removed), chatom `8d6b2ac0` (2026-10-08; package `axiomasoft/chatom`). Re-pin with
    `php tools/bin/fetch-private --bump [--only=<id>]` (fetch + verify before rewriting the manifest). P0 pins kept in
    `superseded_pins` (legacy baseline only). The legacy root lock no longer matches the checkouts (root CI lane was already red).
  - Incompatibilities to adapt in the owning services (not in legacy): Chatom rejects `school_messenger` sharing storage with
    `default` → community uses `aliasOf('default')` or dedicated space tables; AzGuard `AzGuard\Context\*` (8 edufy files) is gone
    → identity/school/government/moderation adapt to the new API. When: per-app locks in A2.3, code in the owning B2.x/C iterations.
  - SocKit: not implemented yet (`not_yet_implemented`, no access blocker); C5.2 records it as decisions_needed.
  - Proposal (A2.3, not done now): keep Chatom as an exact-SHA checkout + Composer `path` repo per app
    (`../../.private/chatom/packages/core`, `options.versions` pinned) — Composer `vcs` cannot consume a monorepo subdirectory.
    Simpler long-term alternatives need the Chatom owner: a split repo / tags per package (then `type: vcs` + exact tag, token via
    `COMPOSER_AUTH`), or a private Composer registry. fetch-private stays the single auth point.
- Next: **A2.2** (module packages / in-service contracts).

## A2.2 — ready_for_review (2026-10-09)

- 21 modules moved with `git mv` to `modules/<service>/<Module>` (service map from profiles.json); namespaces unchanged.
  Module tests from `tests/{Feature,Unit}/<M>` moved into `modules/<s>/<M>/tests/…` (namespaces `<M>\Tests\…`);
  cross-cutting root tests stay and are classified in `architecture/ledger/test-migration.json` (moved 345 / pending 145).
- Each module is a Composer path package `edufy/<kebab>` (PSR-4 `src/`, seeders/factories as before, `<M>\Tests\` dev,
  `extra.edufy.{service,module}`, require: kernel + same-service modules + used third-party). Cross-service usage is NOT in require:
  backlog in `hybrid-progress.json` → `symbols.modules.*.backlog` (pending:A2.4/A2.5/A5.1).
- Root composer = legacy harness: module PSR-4 removed, path repos `packages/*` + `modules/*/*` (symlink), require 21 modules;
  module dev prefixes stay in root autoload-dev (Composer ignores dependency autoload-dev). Lock +21 edufy/*.
- `Edufy\Kernel\Support\ModulePath` resolves `modules/*/<Module>` for code that built `Modules/<M>` paths dynamically.
- Contracts AttachmentKind/NotificationCategory moved into owner modules (`local`).
- Tooling: phpunit/phpstan/deptrac/pint/psr4/accept-item/Pest bindings/agent-entrypoint updated; deptrac result identical to A2.1.
- Not run: legacy suite (root unbootable), pest --list-tests (no git in image) → structural discovery 396=396 instead.
- Open: A2.1 decisions 1–4 (ModuleTestSelection stays in root until A2.5); modules.json `path` still `Modules/<M>/src/`
  (update in A2.3 with profiles/modules manifests); `__DIR__`-relative workspace paths need symlinked path repos (A2.3 image decision).
- Next: **A2.3** (app template, 15 apps/<service>, workspace checks; review gate).

## A2.3 — done, accepted by owner (2026-10-09) — REVIEW GATE (Codex, review.md point A2.3)

- 15 `apps/<service>` generated by `tools/bin/new-service` (service.json, composer.json with path repos of own service only +
  pinned `.private` for consumers, `reference: config` + `versions: dev-main`, dont-discover *, explicit providers, Boot tests);
  15 locks committed (mirror mode). admin = bff without modules. 56 roles.
- `tools/bin/workspace check` (W1–W8) + `manifest --write|--check` (profiles.json, modules.json, 19_MODULE_MAP view);
  negatives 14/14 host, 15/15 with real Composer refusal; lock re-resolution identical on another branch and without .git.
- `tools/bin/isolation` baseline: results/A2.3-isolation-baseline.json (1886 unknown class refs; boot OK only admin, learning).
- `docker/app.Dockerfile` + `tools/bin/image build|inventory`: platform, government built from staged contexts;
  inventory 0 violations (packages ⊆ lock, no foreign module classes); package:discover fails (recorded, BOOT_PROBE=record).
- `tools/bin/new-module`, compose service profiles (generated block, not started), CI jobs workspace (blocking) + isolation (report).
- Ledger: hybrid-progress.runtime_links (5484: kernel/local/pending A2.4|A2.5|A5.1).
- Symlink vs mirror: per standard §4 (no symlink key in apps; mirror in CI/Docker/tools). Pins fb89b1b3 / 8d6b2ac0 are HEAD.
- Open: decisions A2.3-1…8 in results/A2.3.json (AzGuard API break, factories in autoload-dev, public schema, root legacy lock,
  ownership fields, .private COPY, local base id, BOOT_PROBE) + A2.1-1…4.
- Next: **A2.4** only after Codex accepts A2.3.
- **Review: accepted** by Дмитрий (owner), 2026-10-09 ("A2.3 принимаю, продолжай с A2.4"); head `8562b7fc3340deb78ac581aab02242ca1966ea4f`.
  Status `done`. Limit: owner review, no separate Codex run. Decisions A2.3-1…8 / A2.1-1…4 remain open.

## A2.4 — ready_for_review (2026-10-09)

- 7 services isolated (platform → identity → files → notifications → moderation → ai → commerce): foreign references →
  consumer ports `<M>\Application\Ports\<Owner>\*` + named `Infrastructure\Unavailable\<Owner><Capability>` adapters
  (CapabilityUnavailable before SQL/IO, `pending:<B/C>`), providers register own surface only, factories on IDs, migrations without
  foreign classes; App\Runtime retired for `Edufy\Runtime\ServiceCatalog` (`apps/*/bootstrap/catalog`).
- Isolation 7/7: phpstan 0 unknown refs, cda exit 0 (self-package shadow artefact ignored in tools/bin/isolation; negative probe detected).
  Boot 7/7, roles 7/7 (about/route/event/schedule list, /up 200, `queue:work --once`, scheduler, console).
  Registration compare vs static registrations.json: only `no_routes_file` (legacy no-op) and commerce 2× in-process observer — explained.
- Images 7/7 `--boot-probe=strict` (package:discover ok), inventory 0 violations. Locks regenerated in mirror mode; workspace check OK.
- Module tests in app context: tests with other services' fixtures excluded → `blocked` (118 files); the rest fail honestly
  (`<svc>.migrations.execute` until A3, foreign tables, root paths); per-file statuses in test-migration.json. Nothing counted as passing.
- Ledger: runtime_links.a2_4 708 dispositions (pending:A2.4 = 0); DI recipes dispositioned (14 framework, 3 removed, 1 explicit).
- Decisions: A2.4-1…5 (results/A2.4.json) + A2.1-1…4, A2.3-1…8 open. Next: **A2.5**.

## A2.5 — ready_for_review (gate deferred by owner)

- **Gate deferral (owner instruction 2026-10-09):** A2.5 ends at `ready_for_review`; its gate review is deferred to the owner's wave-A
  review after A5.2, and A3.1+ proceed on that basis — an explicit, owner-authorised **DEVIATION** from "A3.1 depends on A2.5 accepted".
- A2.4 head recorded: d276c8dd63f8eebd7e8fd14eea7348e3031cfa02 (status.json, results/A2.4.json).
- Result: isolation 0 for 15/15 apps (phpstan + cda; `tools/tests/isolation-gate.php` is a blocking CI step); 15 images built,
  0 inventory violations; **55/56 roles start from images** (real nginx+php-fpm `/up` 200 on 15/15, worker/scheduler/console exit 0,
  boot SQL 0) — community `realtime` is not startable (no realtime server: Chatom pending:C5.2). Boot metrics vs P0: results/A2.5-boot.json.
- Ports/adapters for the 8 services; school/government AzGuard 0.5 integration → fail-closed (B2.1); Chatom adapter → fail-closed driver,
  chatom dropped from community (C5.2); packages/contracts removed; demo seeders → tests/System/Fixtures (A5.1).
- `edufy:bootstrap` split: `identity:first-admin`, `school:onboard`, resumable `tools/bin/install`; fault points → `tools/tests/install-rerun.sh` (18/18).
- **Legacy removed:** root Laravel app (app, bootstrap, config, routes, public, artisan, root composer.json/lock), scripts/hybrid,
  architecture/{composition,authority}, 5 legacy manifests, docker legacy builder files, plans/…/artifacts/A2, grok/retained-inputs.json;
  CI legacy root job removed; `make image` → tools/bin/image. Root `tests/**` kept as source for pending:A4.1 test-migration entries.
- Fixed on the way: packages/runtime did not load the compiled route cache (cached `/up` 404 in images); tools/bin/image failed for a
  service without modules (admin).
- Decisions: A2.5-1…7 in results/A2.5.json. Next: **A3.1**.

## A3.1 — ready_for_review (2026-10-09)

- Base f280a3ed (A2.5 head, now recorded in status.json). Started with A2.5 at ready_for_review per the owner-authorised DEVIATION.
- **Owner schemas:** 14 schemas (admin has none; public → `public_portal`). Each app migrates only its own schema as `<service>_migrator`
  (`tools/bin/db migrate <s>`); search_path from `service.json` db.schema (packages/runtime). Framework tables (cache, jobs, failed_jobs,
  migrations …) are installed per service schema from packages/runtime (moved from root database/migrations).
- **tools/bin/db** provision / migrate / catalog / verify (V1 classification vs data-ownership, V2 nothing outside service schemas, V3 no
  cross-schema FK, V4 every schema, V5 every installable object) / digest / reset (disposable only).
- **Clean install** (`tools/tests/db-clean-install.sh`, new CI job `db-clean-install`): 28/28 twice on a fresh pgvector PG16 — 310 relations,
  215 FKs all local (school 134, incl. idt_school_enrollments → org_schools), 0 cross-schema FKs, 0 violations; re-migrating school leaves
  the other 13 schema digests unchanged; school_migrator cannot read/create in identity or public; 4 injected violations fail verify.
- Cross-service FKs → owner id columns; K1 trigger removed (pending:B2.2); cross-service side effects removed from migrations
  (settings → B4.1, notification categories → B5.1, lifecycle → own context). Capabilities: 7 `*.migrations.execute` available.
- Ledger: 139 pending:A3.1 code links → removed 110 / pending:B2.2 29; 460 cross-service migration data links → removed 339 / pending:B2.2 121.
- Isolation 15/15, Boot 15/15, runtime 10/10, workspace check/negatives OK, lock-branch-independence 6/6, install-rerun 18/18 (host).
  FirstAdminCommandTest runs 3/3 in apps/identity; OnboardSchoolCommandTest blocked (no mockery in apps/school require-dev → A4.1).
- Decisions: A3.1-1…8 in results/A3.1.json. Next: **A3.2** (LOGIN/owner/runtime roles, grants, REVOKE).

## A3.2 — ready_for_review (2026-10-09)

- Base 6570885d (A3.1 head, recorded). Role model per schema: `<s>_owner` NOLOGIN owns schema + objects; `<s>_migrator` and
  `<s>_maintenance` LOGIN (limit 1, member of the owner with SET only, session role = owner); `<s>_runtime` LOGIN (limit = sum of process
  caps from resource-budgets.json, no memberships, own CRUD only, nothing on `migrations`); `integration_owner` for the empty technical
  schema. 57 roles / 42 LOGIN, caps 96 ≤ 121. PUBLIC has nothing on the database, public or any service schema; owners' default privileges
  revoke EXECUTE/USAGE from PUBLIC; `db grants` re-applies grants for existing objects after every migrate.
- **Matrix under real LOGINs** (`tools/bin/db matrix`): 824 checks, 0 miss — own CRUD allowed; foreign SELECT/JOIN/DML/DDL, PUBLIC/temp
  spoof, SET ROLE/SESSION AUTHORIZATION, self-BYPASSRLS denied (SQLSTATE 42501 required); cap+1 connection refused; default privileges on
  new objects; 3 injected grants/memberships fail the matrix.
- **Maintenance credential**: `db maintenance <s> <command>`; ai partitions created only as ai_maintenance (ai_runtime refused by PG).
- **Security fix**: finalized journal statements could be deleted by any runtime session by setting `edufy.statement_purge_id` — the trigger
  now also requires the school_maintenance LOGIN (negative proven). Worker connection hygiene (packages/runtime) resets session state per job.
- db-clean-install 36/36; Boot 15/15, isolation 15/15, runtime 11/11, workspace OK. Decisions A3.2-1…7 in results/A3.2.json. Next: **A4.1**.

## A4.1 — ready_for_review (2026-10-09)

- Base a9fff49b (A3.2 head, recorded). `tools/bin/test`: module unit/application/integration, service boot/component, ledger. Each run owns
  `edufy_<id>_test` (marker comment) and `apps/<s>/storage/framework/testing/runs/<id>` (flock'ed marker); refusals exit 2, no-tests exit 3,
  deferred (ledger pending/blocked) files are reported, never counted as passing. `Edufy\Testing\ServiceTestCase` boots the real app
  composition root (never reads the app .env); `ServiceComponentTestCase` runs as `<schema>_runtime` after provision + migrate.
- Runner negatives/positives 16/16; service boot 15/15 and component 15/15; ledger 451 files, 0 violations (moved 12, pending 410,
  replaced_by 10, obsolete 19). Module suites: only 12 legacy module test files are green in their own service — the rest depend on other
  services' code/data or the removed root harness and are pending to their owner iterations with assertions kept.
- CI job `test-contours` (runner, ledger, boot/component ×15; no continue-on-error); module suites join CI in A5.2. Decisions A4.1-1…7
  in results/A4.1.json. Next: **A4.2**.

## A4.2 — ready_for_review (2026-10-09)

- Base 71a1ab00 (A4.1 head, recorded). A4.1-3 resolved inside school: the FK to Contingent's idt_school_staff now lives in Contingent
  (020140, name kept; the column stays in SchoolOrg as new 020139), the FK to Journal's jrn_grade_scales in Journal (040109). Every
  school module closure migrates alone; new workspace rule W9 (+ negative) keeps it that way.
- `tools/tests/module-independence.sh` 42/42: Journal and Government in parallel and two parallel Journal runs, each on its own
  database/storage (trace), no government/commerce/ai code in Journal, no school code in Government, Journal integration on the real
  school schema with local FKs, nothing written outside run storage, negatives N1–N5. `tools/bin/test --out` now carries a run trace.
- Module batch: 19 passed / 0 failed / 44 no-tests (A4.1: 4 failed). db-clean-install 36/36. Decisions A4.2-1…3. Next: **A5.1**.

## A5.1 — ready_for_review (2026-10-09)

- Base e9de9952 (A4.2 head, recorded). `contracts/`: _shared envelopes/errors + 14 owners http/v1 (215 draft POST ops, 430 schemas
  with examples) + 43 event schemas. `packages/wire`: WireClient (budgets, outcome mapping), WireKernel (per-pair bearer hash,
  idempotency (caller, operation_id) + input hash → 409, schema validation, unbound → 501), ContractDouble/DoubleServer.
- Gate `tools/bin/contracts check` 0 errors (every one of 5764 ledger links marked: removed 3794, api 1641, K1 161, event 43, K2 3,
  blocked 122) and `doubles` 215 ops × 6 scenarios = 1582 HTTP calls, 0 errors; negatives 11/11; wire phpunit 13/819; CI job `contracts`.
- service.json provides/consumes for 15 apps. Pilot consumer SchoolOrg → government.territories.read (unbound, 7/7). No owner
  endpoint bound yet. Decisions A5.1-1…12. Next: **A5.2** (review gate).

Checkpoints (history):

Base e9de9952 (A4.2 head, recorded). Checkpoint 0: started — contracts/_shared + owner http v1 (wire.md minimal catalog) + events,
packages/wire (client, server middleware, idempotency registry, schema validation, contract double), ledger overlay a5_1 for every
cross-service link, service.json provides/consumes + workspace rule, pilot consumer/producer pair school→government.

Checkpoint 1 (15:30): contracts/** generated from reflected consumer ports (566 Unavailable methods → 196 owner port methods,
0 signature conflicts across consumers) + wire.md minimal catalog → 215 ops / 430 request+response schemas over 14 owners;
43 E1 event schemas from owner events-registry payload_fields; 67 consumer op strings with callables/kernel interfaces
(registration/iteration callbacks) are not wireable → blocked until their B iteration. packages/wire written (catalog, opis
2020-12 validator, Guzzle client with outcome mapping, WireKernel, CredentialStore, idempotency registry, ContractDouble +
php -S DoubleServer); phpunit 13 tests / 819 assertions green. Next: tools/bin/contracts (all ops × 6 scenarios over HTTP),
ledger overlay a5_1, service.json provides/consumes + W10, pilot SchoolOrg→government territories.read.

Checkpoint 2 (15:50): tools/bin/contracts check = 0 errors (215 ops, 43 events, 5763 ledger links / 5764 marked incl. 1
synthetic, 557 consumer port ops); doubles = 215 ops × 6 scenarios over php -S, 0 errors; contracts-negatives 11/11.
hybrid-progress a5_1 written (removed 3794, api 1641, K1 161, event 43, blocked 122, K2 3); service.json provides/consumes
filled for 15 apps. Pilot HttpTerritoryReader (SchoolOrg Clients/Government, unbound) + unit test 7/7 via tools/bin/test.
edufy/wire pinned in all 15 apps' packages path repo (W4) → locks: only kernel/runtime/testing references + content-hash;
school lock adds edufy/wire + opis/{json-schema,string,uri}. Dockerfile/tools/bin/image stage _shared + own + consumed owners.
Next: CI job, test ledger a5_1, regression checks, docs, commit.

## A5.2 — ready_for_review (2026-10-09) — REVIEW GATE (end of wave A)

- Base 144bf02e (A5.1 head, recorded; P0/A2.1/A2.2 heads filled in status.json). Wave A base e1fe53d9 (replan 2d14039e) → head A5.2.
- **Impact-scoped blocking CI:** `tools/bin/impact` (paths → services; global/unknown → all; fails closed). Workflow: `impact` job →
  `isolation` + new `service-suites` per impacted service, `contracts` + `compat` (N−1 = git archive of the impact base), new `quality`
  (deptrac ratchet, ported static-arch rules, pint on changed PHP), `ci-negatives` 24/24; no continue-on-error. **Never ran on GitHub**
  (triggers exclude the feature branch — A5.2-5).
- **Contracts N/N−1:** `tools/bin/contracts compat` — 215/215 ops, 43/43 events vs 144bf02e, 0 breaking; negatives 20/20. Generator not
  committed (A5.1-12 resolved, provenance in contracts/README.md).
- **Arch rules:** root tests/Arch had been vacuous (Modules/ removed) → `tools/tests/static-arch` (8 rules); 4 TenantBypass findings pinned
  (A5.2-6). Deptrac layers ratchet: 1673 baseline, 0 new.
- service-suites 15/15 services, 93 suites: 50 passed, 37 no-tests, 6 skeleton (not counted), 0 failed. isolation 15/15, runner 16/16,
  independence 42/42, ledger 0 violations (454 files). School image rebuilt with contracts: inventory 0, roles 4/4.
- Task envelope: docs/03_Dev/Agent_Task_Envelope.md. Crosswalk/transitions facts updated. structure_ready 0/15 until acceptance.
- **Wave A summary: `grok/wave-A-summary.md`; review package: `grok/review-A.md`.** Decisions A5.2-1…10 in results/A5.2.json.
- Next: **B1.1 only after Codex/owner acceptance of wave A** (incl. the deferred A2.5 gate).

## A-review-fix — ready_for_review (2026-10-09, round 2) — fixes for review-A-verdict.md

Owner answers (Дмитрий, 2026-10-09): R1 accepted, R2 accepted, pint = one mass-reformat commit then pint on the whole
codebase in CI, draft PR to main allowed (never merge, never ready). Facts: `grok/results/A-review-fix.json`, `grok/iteration.md`.

- Round 1 (dd73cd98, 782afb8a): F3, F5, F6, F7, M1/M2/M4, F8; F2 b/c; ci-gate.
- Round 2: commit A = pint mass reformat (php_unit_method_casing off); commit B = R1 (generic tenant/FSM/ancestry SQL guards
  in packages/runtime for every service with a schema, owner exemptions in modules, negative tests in 15 component suites +
  SchoolOrg + runtime tests-pgsql), R2 (NamedStateMachine in runtime, sweep known = 0), `tools/bin/test package`, ledger
  `a_review_fix`, review §6 rules in 02-B/03-C/04-D/review.md.
- Pushed 333e7efe (pint) + 609f99e2 (R1/R2) + docs commit; draft PR #14 (never merge). Fresh clone 609f99e2: all checks exit 0.
- **Blocked (external):** GitHub starts no job of this repository since 2026-10-03 (run 37988884854: all jobs 0 steps, no runner; main fails the same). Owner: restore Actions (billing / spending limit / org policy), then re-run; token lacks actions:read/checks:read to read the annotation.
- Open: decision_needed on the platform ports AccountRetentionClock / LifecycleSchoolDirectory (contract, B4.2).
- Next: re-review limited to F1–F7 (review.md, ≤2 cycles). **B1.1 not started** (waits for acceptance of wave A).

### Review r2 (grok/review-A-verdict-r2.md, 9e183204) and round 3 (2026-10-10)

- Verdict: **F1–F7 closed**; A2.5 accepted; A5.2 and wave A accepted on code. needs_changes only for **A5.2-5** (green
  Actions run) — **open, blocked_external**, reason: account billing ("recent account payments have failed or your spending
  limit needs to be increased"); owner action. Numbers: review r2 §3 (all matched).
- **B1.1 must not start** until a green Tests run on PR #14 **and** an explicit owner "go".
- Round 3 (residual notes): R-1 — tenant/FSM/ancestry guard re-arms after a failed migration (window opened by the Migrator
  lasts only while a Migrator frame is on the stack; RuntimeTest `test_tenant_guard_comes_back_after_a_failed_migration`);
  R-2 — limit of `scanned_php_files` documented in tools/tests/isolation-gate.php and tools/bin/isolation (no logic change).
  R-3/R-4: no action. Facts: `grok/results/A-review-fix.json` → `round3`.

## Wave A notes (collected for the wave-A summary after A5.2)

Owner instruction (2026-10-09): the owner reviews wave A himself after A5.2; A2.5 gate counts as owner-reviewed only if he says so.
Running list of problems, open decisions and attention points:

- **A2.3 accepted by owner** (2026-10-09); decisions A2.1-1…4, A2.3-1…8 still unanswered.
- **AzGuard HEAD fb89b1b3 (0.6 rewrite) breaks Identity** (no PermissionResolverInterface/PermissionLayer/Context/HasPermissions/DirectGrant;
  config key `azguard`, new panels/sources/storage tables). A2.4 keeps Identity bootable with a fail-closed `AuthorizationEngine` seam
  (CapabilityUnavailable `identity.authorization.*`, pending:B2.1); 0.5 integration files (panel providers, IdentityPermissionLayer,
  ApiCapabilityCatalogBuilder, config/az-guard.php) removed — B2.1 must rebuild them on 0.6 and migrate grant storage. Security-relevant.
- **Moderation had an Identity-side implementation** (PlatformModerationReaderAdapter reading users + AzGuard grants) → removed,
  port bound to Unavailable (pending:B2.1); Contingent `PlatformBanStaffMembership` contract never existed in legacy (dangling) → local port.
- **Cross-service FKs by table name remain in migrations** (e.g. 28× `constrained(table: 'users')`); A2.4 removed only class references
  (`(new School)->getTable()` → `'org_schools'`). Conversion to owner IDs is A3.1.
- **FSM engine placement**: `Platform\…\NamedStateMachine` (generic, kernel-only deps) implements kernel `StateMachinePort` used by
  ai/commerce/school/content/…; outside platform apps the port is unbound → decision needed (move to packages/runtime vs platform capability).
- **Root `config/settings.php`** holds cross-service setting definitions; module tests needing `settings.definitions` fail outside root (B4.1).
- **Module tests can't run migrations** in apps (`<svc>.migrations.execute` capability unavailable until A3; FKs to foreign tables) →
  most DB tests fail honestly; statuses go to test-migration ledger, not counted as passing.
- **Legacy morph values** (`SchoolOrg\Domain\Models\School`, `Identity\Domain\Models\User`) are persisted in billing/notifications
  rows; kept as string constants (`Billing\Domain\LegacyMorphTypes`) — morph-map normalisation is an open data question (A3/B).
- No runtime legacy registration baseline exists (root unbootable since P0); A2.4 compares against static `architecture/manifests/registrations.json`.
- **A2.4 additions**: Billing `OrphanConsumeEntryDetector` reads `ai_tasks` by SQL (foreign SQL, A3.1). 16 AI API capability slugs moved
  from root `config/az-guard.php` to `aicore.api_capabilities`. Migrations calling foreign capabilities via ports (SettingsCatalogSync in
  ai/commerce seeds, DataLifecycleRegistry in notifications) will throw in A3.1 → decision A2.4-3.
- **Tests**: 118 of 144 test files in A2.4 services depend on other services' fixtures/classes (e.g. `Identity\Tests\Feature\PrivacyReviewFixtures`)
  → excluded/blocked; files and notifications have 0 runnable tests. Needs a plan in A4.1 (decision A2.4-5).
- **Tooling found stale**: `tools/tests/workspace-negatives.sh` did not copy capabilities/data-ownership manifests and app catalogs
  (all 14 negatives errored) — fixed in A2.4; the A2.3 "14 pass" was likely recorded before those manifests were added. cda self-shadow artefact fixed in tools/bin/isolation.
- **Identity authorization is fail-closed** until B2.1 (any AzGuard-gated action throws `identity.authorization.*`) — security-relevant, decision A2.4-1.
- **A2.5 additions:** disk on the shared box was filled by the Docker vfs build cache (each service image ≈6 GB on vfs); freed with
  owner-allowed `docker builder prune -af` (edufy build cache only) — future image cycles must prune or budget disk (A2.5-7).
- **Runtime route-cache bug** (packages/runtime) hid every route incl. `/up` when routes were cached — found only by running real
  images; the A2.4 role runs did not catch it. Image runs are now the reference for roles.
- **Realtime role** of community has no server until C5.2 (Chatom rewrite / Reverb) → roles 55/56.
- **Authorization fail-closed** now also in school and government (AzGuard 0.6 port pending B2.1) — security relevant (A2.5-6 = A2.4-1).
- **Root dev/prod compose and Makefile** still describe the removed root app (A2.5-2); root tests/** not runnable until A4.1 (A2.5-3).
- Legacy deletion was first blocked by Auto-review (approval card interrupted); executed once the owner was present (2026-10-09).
- **A3.1 additions:** fresh installs no longer get settings catalog entries, marketplace setting seeds or notification module categories
  (were cross-service side effects of migrations) until B4.1/B5.1 (A3.1-4). ON DELETE CASCADE/SET NULL of the removed cross-service FKs
  is gone → orphan owner ids possible until owner events (A3.1-5) — data-integrity relevant.
- **Existing installations** keep all tables in `public`; moving them into owner schemas needs its own data-migration plan (A3.1-7). Dev DB untouched.
- **SESSION_DRIVER=database** only works in identity now (sessions table there) — other apps need another driver (A3.1-6).
- `<service>_migrator` roles currently share one password from env (disposable runs only); real role model/secrets in A3.2 (A3.1-8).
- **A2.5 defect found by the isolation re-run:** identity used `posix_geteuid` without declaring ext-posix (cda shadow) — A2.5 had run
  isolation before FirstAdminCommand existed. Fixed in A3.1 (ext-posix declared, identity lock updated).
- `packages/runtime` had to apply the DB_SCHEMA override explicitly: the framework DB config hard-codes search_path `public`, so schema
  isolation silently did nothing before. Module vendor copies are mirrors — editing modules/ requires re-sync/re-install of apps/*/vendor.
- EnrollmentWriteGuard exempts its migration by path suffix (fragile). btree_gist lives in `public` as a database-level extension (A3.1-1);
  pgvector not installed (no owner object, A3.1-2).
- **A3.2 additions:** a session setting was being used as an actor — finalized journal statements were deletable by any runtime session
  (`set_config('edufy.statement_purge_id', …)`); fixed by binding the purge to the school_maintenance LOGIN. Security relevant; review
  other `current_setting` guards when they appear.
- **Maintenance work has no process role yet** (A3.2-2): ai partitions, platform partition retention (scheduler lifecycle), journal purge and
  billing backfill now need `<s>_maintenance`; under the runtime LOGIN they fail closed. Platform's retention also drops ai/notifications
  partitions — PostgreSQL now denies that (pending:B4.1).
- `billing:ledger:backfill-seq` can never run from the CLI (requires a platform context nobody sets) — legacy defect, kept unavailable.
- Roles are cluster-global; production needs 42 LOGIN secrets (`EDUFY_DB_PASSWORD_<ROLE>`) and max_connections 150 (stock default 100).
- Workers now `RESET ALL` + release advisory locks before every job (A3.2-7).
- **A4.1 additions:** undeclared same-service migration coupling (SchoolOrg FK → Contingent idt_school_staff, Contingent → Journal
  jrn_grade_scales) — module application suites of SchoolOrg/Timetable/Contingent cannot migrate alone (A4.1-3, proposed for A4.2).
  Only 12 of 297 module test files green in their service; 3 files fatal at load (Identity PrivacyReviewFixtures trait used by AiCore,
  Social, Moderation). Runtime LOGIN caps exhausted by tests that keep PDOs — ServiceTestCase now disconnects after each test.
  The box resolver answers `*.invalid` with a proxy IP (198.18.0.1): "disabled" hosts hang instead of failing — DB moved to 127.0.0.1:1,
  REDIS_HOST still `.invalid` (attention). Platform TenantSqlGuard throws on raw SQL without explicit context (component probe uses PDO).
  Component suites need a test-only cluster (cluster-global roles, A4.1-6).
- **A4.2 additions:** 020140 split (column 020139 in SchoolOrg, FK 020140 in Contingent) changes the migration history of any
  installation that already ran 020140 — part of the A3.1-7 data-migration plan (A4.2-1). Pest junit names class-based tests by a
  display name; the runner now maps them to files (before, results of class-based tests could not be attributed). An empty selection
  was reported `failed` (PHPUnit failOnEmptyTestSuite) — now `no-tests`. Module suites still prove little business behaviour: 44 of 63
  suites have every file deferred to B/C owners.
- **A5.1 additions:** residual foreign SQL left in 12 code sites (19 links, blocked to owners): Clubs detectors; AiCore
  ReconcileCreditBijection, EloquentAiTaskCreditScan, WithdrawnSubjectActiveRunDetector; Billing OrphanConsumeEntryDetector;
  Marketplace ListingPublicationGuard (crs_courses); Contingent ContingentTenantSqlExemption (idt_parent_links); Journal
  AiConfirmedMarkDetector. AzGuard 0.6 keeps 74 identity links blocked (B2.1). 67 consumer port ops pass callables/kernel
  interfaces (registration/iteration callbacks) and cannot become wire calls — they need events/registries in B4.1/B4.2/C4.1/B2.1.
  Files inverse visibility callbacks were marked removed; the capability must be designed in B3.1. Contracts are draft and were
  reflected from consumer ports (loose arrays); no endpoint is bound, so every cross-service runtime call is still fail-closed.
  edufy/wire pin caused lock churn in all 15 apps (A5.1-10).
- **A5.2 additions:** the ported root arch rules had silently checked nothing since A2.2 (Modules/ path) — 4 TenantBypass findings surfaced
  (3 pre-wave, 1 from A3.2). 3 stale pending:A5.1 ledger entries → D2.1 (ledger now refuses pending on a past iteration). git C-quotes
  non-ASCII plan paths → impact would select everything; fixed. pint (870 files) and deptrac (1673) legacy debt handled as gates on changed
  files / ratchet. Image base rebuild failed once on apt mirrors (external) and re-tagged edufy/base:runtime — restored. commands.md
  documented a non-existent `tools/bin/image run` — fixed. GitHub Actions still never ran on this branch.


## C4.2 — накопленные записи до checkpoint 2026-10-16

# Передача — C4.2 ai (волна C), 2026-10-16

- C4.2 U7b legacy publication scope (`cc66b4bc`): Integration fences ambiguous legacy null-school publications before N/N-1 handlers. New append records explicit platform; existing APIs retained. Pending32 unchanged. Gate `g0715062292092` PASS.

- C4.2 U7b shared carrier origin (`aec8bf38`): Shared carrier records explicit origin; relay restores school/platform and retains unknown origins. Technical scope evidence only; pending32 unchanged. Gate `g0653452195308` PASS.

- C4.2 U7b crisis local truth (`c2071d21`): Crisis fork4 native committed cases promoted; false parent-notified stamp removed. Delivery receipt remains mandatory; pending32 remain. Gate `g0612162061478` PASS.

- C4.2 U7b native lifecycle declarations (`cf786bfa`): Native lifecycle declaration1 case promoted: eight actual policies/erasures and registration order; Platform effects remain D2.1. Pending33 remain. Gate `g0555562008286` PASS.

- C4.2 архитектурный вход: owner→AI user principal/deferred propagation не определён существующим Identity exchange; вопрос записан в grok/wave-C-proposals.md. Native units продолжаются, user HTTP остаётся draft/unavailable.

- C4.2 U7b cross-border policy (`3a394778`): Native cross-border13 cases promoted with explicit consent facts; report reader enabled, production recording remains refused. Pending34 remain. Gate `g0547051976807` PASS.

- C4.2 U7b production provider boundary (`1d726c42`): Production fake LLM/voice/recording refuse before fake effects; native7 cases preserve local fixtures. Pending35 unchanged. Gate `g0543031958375` PASS.

- C4.2 U7b isolation perimeter (`22af4212`): Two perimeter files replaced by workspace AST/source audit3 actual rules; discovery nonempty, Government runtime stays D2.1. Pending35 remain. Gate `g0535511923639` PASS.

- C4.2 DEBT-ai credit spend report (`7a14c363`): Read-only Commerce report wired; native12 cases cover paging, task/reservation attribution and explicit school CLI. Pending37 remain. Gate `g0528121889690` PASS.

- C4.2 DEBT-ai unused Commerce surface (`d5215331`): Nine unused Commerce methods retired from two AI ports; actual repair/report calls remain separate. Pending38 unchanged. Gate `g0515171838064` PASS.

- C4.2 U7b Socratic invariant (`dbe46a81`): Socratic invariant2 promoted: all media modes and deliberate bypass detection retained under current DI call syntax. Pending38 remain. Gate `g0511121821034` PASS.

- C4.2 U7b interactive invariant contexts (`daea125b`): Inv69/72 four cases promoted on named native contexts, populated positives and injected violations; empty context discovery refuses. Pending39 remain. Gate `g0508181805102` PASS.

- C4.2 U7b provider identification (`b150a717`): Three unchanged provider refusal cases execute on Content; foreign executable dependency removed from AI. Pending41 remain. Gate `g0504271783847` PASS.

- C4.2 TOOLS probe empty companion (`f0c533a9`): Probe accepts canonical empty companion reports as zero evidence, retaining actual per-file counts and refusal of malformed reports. Gate `g0502141765194` PASS.

- C4.2 U7b media ladder (`f4631862`): Media ladder9 promoted with typed Content facts and native audit; former ordering case runs on Content. Pending42 remain. Gate `g0458201748162` PASS.

- C4.2 U7b Content selection (`c3d97903`): Native Content selection1 preserves producer ordering on owner records; AI media-control migration follows. Pending43 unchanged. Gate `g0455461736275` PASS.

- C4.2 U7b consent ceiling (`70199314`): Consent ceiling6 promoted with committed revocation worker and typed owner facts; current-schema metadata scan is nonempty. Pending43 remain. Gate `g0447041708009` PASS.

- C4.2 U7b dictation (`59618109`): Dictation7 native cases promoted: explicit worker, AI-only reports, disabled/cross-student admission closes before provider IO. Pending44 remain. Gate `g0438251679497` PASS.

- C4.2 U7b durable lifecycle (`7eebf0b9`): FSM20/outbox3/runner7 promoted with explicit post-commit worker and native carriers; rejection checks initiator before no-op. Pending45 remain. Gate `g0426331639172` PASS.

- C4.2 U7b voice fixture (`f15df153`): Voice helper uses native opaque refs and existing owner doubles; disclosure cadence promoted1case. Dictation durable/Journal migration remains separate; pending48. Gate `g0403131564883` PASS.

- C4.2 U7b root parser architecture (`59fc0719`): Three root files execute in owning AI or workspace static audit; actual parser3, biometric2 and Billing-boundary1. Pending49 remain. Gate `g0357321534900` PASS.

- C4.2 U7b registry settings (`73db592f`): Native registry hard floors restored; registry8, relocated coverage3 and settings2 promoted with actual JUnit counts. Pending52 remain. Gate `g0353271517732` PASS.

- C4.2 TOOLS probe final section (`9d0d8561`): Probe final-section rewrite is balanced and semantically checked before writing; real-ledger and escaped-string regression cases pass. Gate `g0349271489990` PASS.

- C4.2 TOOLS probe actual counts (`da5f6570`): Probe migrations use canonical per-file JUnit counts; missing/empty/skipped/error facts cannot move a file. Dataset proof8cases from6declarations. Gate `g0340361452345` PASS.

- C4.2 U7b schemas (`5c6a370d`): AI11 and Billing15 native schema cases promoted by probe; external refs stay opaque. Real-commit tests rebuild before the next case. Gate `g0335271422189` PASS.

- C4.2 DEBT-ai entitlement (`60159556`): Current Commerce entitlement is wired before run admission; unanswered facts block without task/intent. Unused grant query retired. Gate `g0325031356593` PASS.

- C4.2 DEBT-school-commerce (`6d4efc28`): Analytics uses two current Commerce reads with local bounded iteration; seven unused methods and all nine frozen debts retired. Native calculation preserved. Gate `g0313191299388` PASS.

- C4.2 DEBT-school-commerce producer (`9bbf9b18`): Commerce serves existing school account and immutable ledger facts with bounded frozen-sequence pages; School client/retirement follows. Gate `g0304421263202` PASS.

- C4.2 DEBT-ai B3 (`20364df8`): Frozen AI debt bookkeeping cleared: B1 re-pointed within C4.2, B2 queries/local retirements done, B3 exact19 blocked to D2.1 by owner decision; no delivery PASS. Gate `g0250491224320` PASS.

- C4.2 DEBT-ai B2c-crisis-ai (`62504f16`): AI crisis recipient query is wired; all16 frozen AI B2 entries are retired by actual queries or explicit unused/local dispositions. Gate `g0244481205258` PASS.

- C4.2 DEBT-ai B2c-crisis-identity (`9500cb4e`): Identity crisis facade reads authoritative School facts over HTTP with typed UUID/roles and explicit scope. AI consumer follows. Gate `g0237531173773` PASS.

- C4.2 DEBT-ai B2c-crisis-school (`448f40ac`): School serves native crisis recipients only for a currently enrolled subject; parent outage stays unavailable. Identity facade/AI consumer remain. Gate `g0230291137374` PASS.

- C4.2 DEBT-ai B2c-privacy-ai (`81c13a64`): AI privacy authority reads Identity over HTTP and distinguishes refusal from unavailability. Crisis is the last frozen B2 debt. Gate `g0217021097954` PASS.

- C4.2 DEBT-ai B2c-privacy-identity (`0cb68212`): Identity reads current School permissions and serves its native privacy authorizer; absent platform authority remains explicitly unavailable. AI consumer follows. Gate `g0212291072025` PASS.

- C4.2 DEBT-ai B2c-privacy-school (`ce1b4ea4`): School publishes existing roleFor/actorIdsFor facts under the explicit school scope; Identity privacy integration follows. Gate `g0206071038446` PASS.

- C4.2 TOOLS native capability preflight (`97f8f3d2`): Capability preflight now detects native ServiceCatalog guards; actual-entry regression prevents a false empty admission chain. Gate `g015728984416` PASS.

- C4.2 DEBT-ai B2c-member-ai (`b4b019fd`): AI reads current schoolIds/inSchool via Identity; unused staff ports retired. Two B2 privacy/crisis entries remain. Gate `g015245956968` PASS.

- C4.2 DEBT-ai B2c-member-identity (`e4be34b4`): Identity membership facade reads School over HTTP; response lists are typed, scopes and availability stay explicit. AI consumer remains separate. Gate `g014639922086` PASS.

- C4.2 DEBT-ai B2c-member-school (`537992d7`): School publishes four existing membership reads with tenant/caller validation; Identity facade and AI consumer remain separate. Gate `g014031889249` PASS.

- C4.2 DEBT-ai B2c-history (`04cd07b2`): Identity revocation history is a wire read; AI artifact callbacks/transactions stay local and recheck current consent. Six B2 entries remain. Gate `g012940847867` PASS.

- C4.2 DEBT-ai B2c-unused (`32b89207`): Retired unused AI grant/revoke ports after relay removal; Identity retains consent ownership. Eight B2 entries remain. Gate `g011055788657` PASS.

В этой сессии владелец разрешил последовательные единицы и наблюдение detached full gate до C6.2; волна D и самостоятельная приёмка review запрещены.
C5.1, C1.1, C1.2, C2.1, C2.2, C3.1, C3.2, C4.1 закрыты (C4.1: --full g1111314000592 PASS, results/C4.1.json).

- C4.2 сделано: X1-ai, X2-ai, X2b, X2c (closed-iteration debt check), X3-ai, DB (C10 rollback), U1, U2, U2b, U3, PORTS (HEAD перед передачей — этот коммит).
- C4.2 U3 durable dispatch (`148c365b`, gate `g1725041307713` PASS; 49 local tests, suites 6/6, db 64/64): атомарная запись задачи, intent.task_id и worker inbox; ai:runs:work выполняет LLM после commit, uncertain не повторяется, результат/metering скрыты до U4. Проверки и ограничения — grok/iteration.md.
- C4.2 U4 (`32c61415`, gate `g1742311370637` PASS; suites 6/6, DB 38/38): persisted capture/release, paid output guard, local recovery after owner confirmation; legacy admission gate removed. Unknown settlement awaits U5; no automatic remote retry.
- C4.2 U5 (`d6bcd893`, gate `g1802101426059` PASS; suites 6/6, DB 38/38): ai:runs:reconcile, status-first retries with stable keys, orphan/cancel compensation, fencing and operator-needed; reserve/local finalization budgets persist before retries. Rules 31–32; evidence in grok/iteration.md.
- C4.2 U6 (`6917eeb4`, gate `g1945441682461` PASS; suites 6/6, local ai 83/83, 373 assertions): AI-only confirmation checks initiating actor/current consent/capture; attestation rechecks consent, foreign dictation routes refuse before transition/IO. Tutor fixtures are module resources; Inv60 + SocraticGate moved via probe. doctor now refuses cleanup during live gate/test (rules 33–34). Owner command transport/authorization and live consent-event delivery remain unverified; see iteration.md.
- C4.2 U7a (`8735a3d0`, gate `g20233849289` PASS; suites 6/6; local ai 94/94, 525 assertions): 11 persistence-boundary faults; post-commit acknowledgment loss no longer leaves published work in local retry, old markers converge without Commerce/LLM IO. U7 split: debt/migration before U7c closing; no full/status transition in U7a (57 pending rows remain). Rule 35; limits in iteration.md.
- C4.2 DEBT-ai B2a (`968b0594`): Identity consent read handlers/routes current/current_scoped/is_granted/revocations готовы; local 5/5 (27 assertions), foreground gate g002804630893 PASS (application/integration 55/55, suites 5 passed + 1 declared no-tests). AI client/event и остальные B2 ports ещё открыты.
- C4.2 DEBT-ai B2b1 (`15581b95`): AI consent wire reads and binding готовы; broken consent-ceiling container extension снят. Local 8/8 (16 assertions), gate g003729679776 PASS (6/6 suites; application/integration 102/102; unit 12/12). Три debt entries сняты; событийный отзыв, history и остальные Identity ports ещё открыты.
- C4.2 DEBT-ai B2b2 (`12ff6b4f`): Identity biometric revoke/audit/outbox атомарны; AI слушатель сохраняет intent, ai:consents:apply обрабатывает после commit с current owner ceiling. Удалён ConsentCeilingRelay; понижение режима работает при avatar outage; interrupted/failed work остаётся operator work. Local identity2/2 (10 assertions), ai6/6 (19); gate g004815714827 PASS (ai108/108, identity57/57 application/integration). Реальная межсервисная доставка не заявлена.
- C4.2 DEBT-ai B2c-age (`1689546b`): Identity age facts wired to AI; local6/6 (11 assertions), gate g005724752614 PASS (6/6 suites; application/integration114/114; unit12/12). В B2 осталось10 debt entries.
- C4.2 следующее: C4.2: configure this host detached full-gate path per owner correction; implement approved audit/operator-only legacy credit disposition; Notifications receipt and remaining32 pending. Owner deferred principal remains open; future mirror CI unverified.
- Pending ai: 37; root 12; commerce 7; school 1 (см. units.md Pre-flight C4.2).
- Открыто в tooling: tm.py — проверка статусов и отсутствующих строк реестра до gate (perf-plan C4.2-T).
- Host input для closing: /workspace отсутствует, sudo требует пароль. security.safe-dirs отклонил container preparation (--rm вне allowlist); команда не выполнилась, хук не менялся. Владелец получил запрос `sudo install -d -o 1000 -g 1000 /workspace`; независимая C-работа продолжается. Для записи буквального флага в документацию нужен apply_patch (rule27).
- Внешние входы запрошены 2026-10-16: SocKit URL вернул Repository not found (exit128); LLM driver только fake, реальный sandbox не настроен. Точная evidence — wave-C-proposals.md; владелец подтвердил отсутствие обоих входов и уточнил scope: миграция архитектуры без разработки отсутствующих продуктов; сохранять unavailable/skeleton, внешние проверки не объявлять PASS.
- CI на зеркале не работает (billing); владелец создаст тестовое зеркало ближе к C6.2.

История: [handoff-history.md](handoff-history.md), [status-history.json](status-history.json).


## Continuation records before paid disclosure guard (2026-10-16)

# Продолжение C4.2 — legacy credit retirement, 2026-10-16

C4.2 in_progress, next_iteration=C4.2. Выполнена первая единица продолжения (`f7fe410894591e1d9192c7c673ec3843f7d2dbb1`):
legacy credit reconciliation теперь read-only audit/operator для явных школы/счёта.
Прямые repair consume/adjustment, foreign ledger SQL, global daily schedule и
write-guard exemption удалены. Durable intents/executions/reservations не legacy
orphans. Recovery денег остаётся в существующем durable reserve/capture/release.

Probe CreditBijection8/8, AI integration296/296,1225assertions,0failed/errors/skipped,
17deferred. Gate g0756302439124 PASS,AI6/6,unit12,application/integration296/296;
DB skipped(no schema changes),contracts221/47,static27/0failed/errors.
Pending:C4.2=31(ai17/root7/commerce6/school1). Closing full не запускался.

Вторая единица (`c5a80341dfe46187e38aa591419443a29cc014ed`): completion/release и unused gate/foreign scan удалены.
New paid admission/worker требуют durable reserve; legacy task/slot остаются оператору.
Gate g0803382474728 PASS,AI6/6,unit12,application/integration300/300,17deferred.
RunIntent53/53,398assertions (четыре новых случая).

Третья единица (`c6192a1dda50333e02f6ae8963772c16e90efb74`): stale execution quarantine — unknown provider outcome не
становится failed, task/active slot сохраняются; захваченная оплата не теряет
local finalization. Legacy без execution остаётся оператору. Public cancel
отказывает при неизвестном provider outcome; ложное failure-событие не создаётся.
Gate g0812422517779 PASS:AI6/6,unit12,application/integration306/306,16deferred.
Probe SweepStaleRuns6/6,1322assertions whole AI. Pending:C4.2=30(ai16/root7/commerce6/school1).

Четвёртая единица (`c22e66a6b3802e6dbcf0ceaeff5f6935903d0c62`): paying-context detector принимает opaque reservation, а запрос
ограничен текущей школой. Нет legacy/unpriced fallback при отсутствующем Commerce.
AI Inv46/48 probe5/5; duplicate Commerce Inv78 (только AI CHECK/detector) relocated.
Gate g0819152543511 PASS:AI6/6,unit12,application/integration311/311,15deferred.
Pending:C4.2=28(ai15/root7/commerce5/school1). No closing/full.

Пятая единица (`88537b1940534a03aeb8626acfc2bee6b9b5e01a`): native person aggregate — opaque IDs, две школы и чужой
student counterexample; DTO без per-topic экспорта. Root Inv77 relocated к
native target3/3. Preflight остановил OFF own reader до тестов; включён ровно
один owner read flag после проверки исходников, catalogs regenerated.
Gate g0824242565345 PASS:AI6/6,unit12,application/integration314/314,14deferred.
Pending:C4.2=26(ai14/root6/commerce5/school1). Closing full не запускался.

Шестая единица (`08311887a858e6e1234b9e105db92d359455020f`): audit current Commerce entitlement, native5/5; root Inv45
relocated. Нет fallback grant по локальным defaults, неиспользуемый resolver
удалён, ambiguous SQL baseline уменьшен. Audit не означает publication PASS.
Gate g0836562604496 PASS:AI6/6,unit12,application/integration319/319,13deferred.
Pending:C4.2=24(ai13/root5/commerce5/school1). Closing full не запускался.

Далее: отдельный paid disclosure guard: сейчас AgentTaskReader.output проверяет
capture, но не текущий Commerce grant; isAttested проверяет consent, но не grant.
Затем async session close и остальные batches. По native crisis receipt задан
новый вопрос владельцу, конкретный E1/native inbox протокол в wave-C-proposals.md,
до ответа не выбран. Owner-to-AI principal по-прежнему deferred владельцем.

# Передача — C4.2 checkpoint, 2026-10-16

Остановка по просьбе владельца: закончить контрольную точку и передать большой
промпт новой сессии. Промпт — [grok/CONTINUE.md](grok/CONTINUE.md).
C4.2 остаётся **in_progress**, next_iteration=C4.2; review-пакет C6.2 ещё не готов.
Closing full gate C4.2 не запускался. Волна D не начата.

- Последняя функциональная реализация: `cc66b4bcc94c4bcdd8360309461dc8d992fb8c58`, records `3efed2167231d3b4ba409b01c89d79e1ecc74fa9`; оба push/remote SHA проверены.
- Предшествующий producer scope: `aec8bf3861982e31597d3e51b3b15f0c5e3dddea`, records `26a868e6b8c37687e495317dc1a9d28405bfe773`.
- Конфиг full gate: `cbe304c528ddaad89fddb70a26d1df7d05f74e45`, push/remote SHA проверен. `grok/execution-config.json` → `/home/vostrikov/projects/edufy-fullgate`; parent writable, worktree ещё не создавался. `/workspace` больше не blocker.
- Точный финальный HEAD документов передачи — актуальный HEAD ветки после pull. Функциональные SHA выше не требуют отката более новых records.
- Свежий пересчёт pending:C4.2: **32 = ai18 + root7 + commerce6 + school1**; при входе было57. Другие пункты пересчитать по актуальному ledger.
- Последний service gate `g0715062292092` PASS, exit0; все15 сервисов последовательно. AI: suites6/6, unit12/12, application/integration288/288, 0 failed/errors/skipped,18deferred. Skeleton/no-tests других сервисов не business PASS.
- DB clean install67/67, C11/C12: 3 реальные transport deliveries под ai_runtime,2 retained legacy quarantines без handler/inbox/ACK, duplicate provenance и совместимость старого school API. Это технический fixture handler, не кризисная доставка.
- Contracts221ops/47events/errors0, compat221/47/breaking0; ledger549files/moved322/obsolete19/pending173/replaced_by35/violations0; static-arch27rules/0fail.
- Config/docs gate `g0724302353804` PASS без suites; service source после предыдущего gate не менялась.

## Следующая работа

Первая разрешённая функциональная единица — audit/operator disposition legacy
credit reconciliation по явному решению владельца. `ReconcileCreditBijection`
пока содержит foreign ledger SQL и consume/adjustment; flags остаются OFF.
Старый `Reconciliation/CreditBijectionTest.php` (3repair cases) ещё pending.
Нужны owning AI records, явный school/account и существующий read-only Commerce
boundary. Capture-confirmed/local-finalization-pending не legacy orphan.
Проверь command/schedule, затем реальные callers оставшихся старых money ports;
не удаляй owner API других consumers. Новая durable recovery уже существует.

Далее U7b batches/обязательства units.md. Обязательная Notifications receipt и
CrisisContour/root acceptance остаются незавершёнными: parent_notified_at при
локальном enqueue уже убран в `c2071d21`, но это не доставка.
Session close предполагает sync output; SweepStaleRuns требует проверки durable
uncertainty. Это наблюдения по source, изменения/новые тесты ещё не начаты.

## Решения владельца и пределы

- SocKit, реальный LLM/provider/Commerce sandbox отсутствуют; новые продукты не создавать. Явные unavailable/skeleton, fake production запрещён.
- Legacy денежные расхождения — аудит/оператор; automatic recovery через durable reserve/capture/release. Решение ещё не реализовано.
- User/deferred principal owner→AI владелец оставил открытым. Не выбирать протокол и не обходить audience/actor auth; продолжать независимую работу.
- Новое зеркало владелец создаст позже. Текущий remote mirror работает для push; внешний exact-head green CI не подтверждён. Review.md fresh-clone/CI требования не объявлены выполненными.
- Live owner commands, crisis receipt, OS SIGKILL, реальные sandbox, closing full C4.2 и независимое review не подтверждены.
- Постороннее изменение: удалён `.composer-opt/chatom/packages/core`. Сохранено unstaged; не восстанавливать/не коммитить.

## Доказательства и ресурсы

Последний service gate: `storage/hybrid/gate/g0715062292092/`.
Checkpoint/journal: `storage/hybrid/C4.2/progress.md`, `units.jsonl`.
23 собственных завершённых старых gate архивированы в
`storage/hybrid/C4.2/gate-evidence-checkpoint-20261016.tar.gz`,
SHA256 `4642bba68bba3110cd08ac97a8e6b57074d9292485417ec1790f540e376c0a78`,
index `gate-evidence-checkpoint-index.json`; есть более ранний архив/index.
Зелёное не повторять из-за переноса логов. Последний service gate оставлен.
Уборка после проверок:25.5→26.7GiB; doctor prune --projects exit0, объектов0.
С начала длинной сессии было около29.3GiB по doctor (~30GiB по df).

Системные исправления: outbox producer origin и SQL fenced quarantine;
реальные commit-тесты используют общий `CommittedDatabase`, не migration rollback
над непубликованными событиями; Git paths собираются с NUL-разделением до stage.
Дополнительные counts/сбои — в iteration.md, units.md, perf-plan.md и архиве.
История прежних записей перенесена в [handoff-history.md](handoff-history.md).


## Архив checkpoint перед native AI receipt — 2026-10-16

# C4.2 — продолжение, 2026-10-16

C4.2 **in_progress**, next_iteration=C4.2. Closing full C4.2 не запускался;
пункты C4.3–C6.2 не закрыты, review-пакет не подготовлен, волна D не начата.

Завершённые функциональные единицы этой сессии (после входного 4bbef4e5):
- f7fe4108 — legacy credit audit/operator, explicit school/account, no money repair; probe8/8, AI296/296.
- c5a80341 — direct legacy consume/release и unused foreign scan retired; RunIntent53/53, AI300/300.
- c6192a1d — stale provider outcome удерживается, task/slot и capture recovery не теряются; probe6/6, AI306/306.
- c22e66a6 — paying-context detector учитывает opaque reservation; probe5/5, duplicate Commerce Inv78 relocated, AI311/311.
- 88537b19 — native person aggregate с двумя school origins и чужим student counterexample; probe3/3, root Inv77 relocated, AI314/314.
- 08311887 — current Commerce entitlement audit, no local-default grant fallback; probe5/5, root Inv45 relocated, AI319/319.
- f31764c9 — paid disclosure guard: current Commerce/consent после capture, owner outage explicit, без IO под local SQL transaction и повторного capture; RunIntent57/57,4newcases.

Последний service gate: **g0935272860974 PASS**, exit0, all15services,
110contours:96passed/10no-tests/4skeleton/0failed. DB70/70,contracts221ops/48events,
compat221ops/47previousEvents/breaking0,static29rules. AIunit12/application+integration323/323;
Notificationsunit12/application+integration20/20. Pure receipt schema target8/8.
Pending:C4.2=24(ai13/root5/commerce5/school1), closing full not run.

Дополнительные единицы этой сессии:
- c62835fc — cancellation readiness shares terminal guard; scoped63/63,AI323/323.
- 862e3cc0 — replaced/obsolete source files excluded from execution, zero PASS credit;
  Commerce gate g0921422774423:Billing130/130,Marketplace80/80,8passed/1no-tests.
- f05c6d56 — authenticated sender/name/consumer aliases bind to owning runtime LOGIN;
  C13-C15 test actual spoof denial, compatible5/12/13ABI, retained legacy quarantine/no upgrade.
- a4dd2a9f — owner-approved crisis receipt E1 schema plus bounded UUID-list validation.
  Native effect and AI receipt application are not implemented yet.

Initial all15 g0914312733059 failed on already-replaced Commerce source; exact
runner fix is above. Sender RED g0925202797201 reproduced actual foreign append;
g0928462818483 caught missing explicit owner entry for new technical relation;
exact integration metadata declaration fixed V1 without weakening checks.
Ledger formatting in cancellation commit was corrected by b4e3c0dd, preserving
complete JSON semantics; final net ledger insertion stayed8lines.
All implementation push/remote SHA verified; records follow each unit.

Native crisis inbox owner implemented 7ee34793, latest scoped gate g1003312968667 PASS:Notifications6/6/unit12/application+integration32/32,9deferred; target12/12,99assertions. Actual notifications_runtime receiver uses current contract facts and native atomic inbox/receipt/dedup. Earlier all15 gate applies to receipt-schema implementation, not this new source. AI receipt application still pending. Generic carrier-intent schema rollback protected a42b7563, gate g1031363055845 PASS:Notifications39/39,DB70/70,target7/7. Actual separate-connection race was RED before transactional carrier locks; all5 states retained before DDL and empty down/up works. Next AI receipt source binding/application.

## Следующая работа

1. Owner **одобрил** native inbox + E1 crisis receipt (2026-10-16), см.
   grok/wave-C-proposals.md. Доставка означает committed native parent inbox row,
   не human read и не внешний provider. Новый протокол уже разрешён, не спрашивать
   повторно. Schema implemented a4dd2a9f. Native effects implemented 7ee34793; AI consumer ещё не начат. Изучить настоящие Notifications bindings,
   Identity/School facts и technical carrier intent/worker pattern до wiring.
2. Cancellation readiness исправлена c62835fc, gate g0908132707413 PASS: shared local terminal guard, scoped63/63; object auth не менялась.
3. CloseSession остаётся sync: AgentRunner внутри FSM transaction и чтение output
   сразу после queued run. Async durable close/finalization ещё не исправлены.
4. Остальные native migration batches и owning Commerce/School/root cases из units.
   Mandatory receipt и все pending obligations нельзя пропускать ради closing.

## Решения и ограничения

- Owner-to-AI user/deferred principal **deferred владельцем**; нового протокола нет.
  Не пересылать login cookies, не доверять payload actor_id, чужой audience/service
  bearer как user object right. Зависимые команды закрыты, независимую C продолжать.
- SocKit, real LLM/provider/sandbox отсутствуют; новые продукты не создавать.
  Явные unavailable/skeleton, production fake запрещён; native doubles не live PASS.
- Legacy no-intent money discrepancies — audit/operator; automatic recovery только
  existing durable reserve/capture/release. Решение реализовано, старый repair не включать.
- Native receipt выбран; external mirror owner создаст позже. Exact-head green CI,
  fresh-clone mirror ci-gate, live owner commands, sandbox и OS SIGKILL не подтверждены.
- Full gate path: grok/execution-config.json -> /home/vostrikov/projects/edufy-fullgate.
  Worktree ещё не создавался; separate detached, copied .private, no parallel gate/suites.
- Постороннее удаление .composer-opt/chatom/packages/core сохранено unstaged.

## Доказательства и ресурсы

Current unit results: grok/results/C4.2-*.json. Полные логи — storage/hybrid/gate/;
progress/journal — storage/hybrid/C4.2/{progress.md,units.jsonl}. Старые23прогона
из checkpoint архивированы, index/SHA в истории; не повторять зелёное из-за архива.
Диск ~26.7GiB free. Cleanup во время проверок не запускался.

Новый missing import пойман scoped runner (53passed/4errors), импорт исправлен;
source-only AST/classmap check доказал injected missing-import RED/fixed GREEN.
HostPHP8.4 не загружает appPHP8.5: lint читает только metadata, canonical tests
идут tools/bin/test. Helper в ignored storage не canonical runner и не обязательный
fresh-clone вход. Другие failures/fixes — iteration/perf/units и unit results.

История предыдущих heads — handoff-history.md. Продолжать текущую программу до
C6.2 review package/commit/push/remote SHA, затем stop; review за владельца не принимать.


### Предыдущий iteration log

# C4.2 — checkpoint передачи, 2026-10-16

status: in_progress. Step0 done. Остановка по явной просьбе владельца о checkpoint
и большом промпте продолжения; не closing и не независимое review.

Функциональный commit: cc66b4bcc94c4bcdd8360309461dc8d992fb8c58;
records:3efed2167231d3b4ba409b01c89d79e1ecc74fa9.
Config commit:cbe304c528ddaad89fddb70a26d1df7d05f74e45.
Все push ordinary mirror, remote SHA проверены. Итоговый HEAD передачи — HEAD
после этого docs commit; не откатывать к функциональному SHA.

Изменено: origin shared carrier сохранён всеми production writers (aec8bf38);
legacy null-school публикации защищены SQL lockdelivery до N/N-1 callbacks,
старые5/12-arg API сохранены, новый13-arg append даёт explicit platform,
duplicate не повышает provenance. Non-school/platform остаётся unavailable.
Business payload прежний; real runtime fixture — только transport evidence.
Host fullgate worktree задаёт grok/execution-config.json, не /workspace.

Проверки:
- php tools/bin/test ai OutboxScopeTest:exit0,4passed/24assertions/0skipped/18deferred.
- bash tools/bin/gate --only=<all15> --suites:exit0,g0715062292092,
  AI6/6suites,unit12/12,application/integration288/288,0failed/errors/skipped.
- DB clean install:67passed/0failed; C11/C12:3real deliveries,2retained quarantines,
  no ACK/inbox/effect, duplicate provenance, legacy school compatibility, scope refusal.
- contracts check:221ops/47events/errors0; compat221ops/47events/breaking0.
- ledger549files,moved322,obsolete19,pending173,replaced_by35,violations0.
- static-arch27rules,0failed/errors; Pint/Deptrac exit0.
- config validation:resolved /home/vostrikov/projects/edufy-fullgate,parent writable,
  outside repo,worktree not created; gate g0724302353804 exit0,no suites/schema changes.
- doctor/archive cleanup:25.5→26.7GiB,23completed own runs archived+verified;
  doctor prune --projects exit0,0objects. Never ran cleanup during gate/tests.

Сбои/исправления:
- New rollback guard exposed DatabaseMigrations teardown over committed outbox
  events (g0645072150842:AI287passed/1error). Guard сохранён; общий technical
  CommittedDatabase пересоздаёт disposable DB следующего case. Scoped biometric
  regression6passed/19assertions; subsequent all15 gate g0653452195308 PASS,DB66/66.
- Git displayed a quoted non-ASCII plan path; staging exit128 before gate.
  NUL-delimited path collection and literal validation fix cause. Unchanged green
  preflight evidence reused with input/log digests. No service rerun for staging.
- Preparing docs used unsupported Delete+Add of one patch target: rejected before
  file mutation; corrected to a single whole-file write. No test/gate affected.
- Earlier failures/system guards — units.md/perf-plan.md and archived gate evidence.

Pending:C4.2=32(ai18/root7/commerce6/school1), no forward disposition in these
transport/config units. Closing full C4.2 not run; results/section rename not done.
Next: owner-approved legacy audit/operator implementation, then remaining batches
and mandatory Notifications receipt. Old reconciler still unavailable; owner
principal question explicitly open. Mirror owner will create later; external CI
unverified. Sandbox/providers/SocKit/live owner commands/OS SIGKILL unverified.

Continuation: grok/CONTINUE.md. This file is not C6.2 review acceptance.
Rollback: revert technical units only with retained origin/unknown deliveries
accounted for; never discard live reservations or unpublished scope references.


Continuation 2026-10-16: legacy credit audit/operator implemented (unit in verification).
Explicit school/account, bounded existing Commerce pages, no consume/adjustment or task write.
Durable intent/execution/reservation excluded; global schedule and reconciler write exemption retired.
Probe: actual CreditBijection8/8, whole AI296/296,0failed/errors/skipped,17deferred.
First probe295/296: factory attributes were compared with a hydrated SQL row;
fix compares two native SQL snapshots. Initial contracts check caught3 empty API
contract lists after retirement; disposition corrected to removed. Sequential
preflight subprocesses stop on nonzero status. Service gate g0756302439124 PASS, exit0: AI6/6 suites,unit12,application/integration296/296,17deferred; DB skipped(no schema changes).
Pending:C4.2=31(ai17/root7/commerce6/school1), no closing/full or review.

Implementation f7fe410894591e1d9192c7c673ec3843f7d2dbb1; mirror push and remote SHA verified.

Next unit: legacy paid completion/release retired. New writer admission refuses old account-only tasks; terminal legacy edges retain task/slot for operator. Worker retains missing/mismatched reserve before LLM. RunIntent53/53 (four new cases), preflightcreate3/transition16/worker36 methods, no OFF owner flags. First run50passed/3errors(missing enum import), import fixed and scoped53/53. Gate g0803382474728 PASS: AI6/6,unit12,application/integration300/300,0failed/errors/skipped,17deferred; DB skipped. No pending migration or closing claimed.

Legacy paid task retirement implementation c5a80341dfe46187e38aa591419443a29cc014ed; mirror SHA verified.

Stale execution quarantine unit in verification: no timer failure or money/slot release; execution/task/intent lock order, rechecks, native terminal-edge fence, legacy operator warning. Probe SweepStaleRuns6/6,whole AI306/306,1322assertions,0failed/errors/skipped,16deferred. First probe303passed/3failed: two existing timer-failure assumptions and one direct FSM entry rejected before writer; updated native FSM/outbox expectations and tested public CancelAgentRun refusal. No guard weakened. Pending:C4.2=30(ai16/root7/commerce6/school1). Gate g0812422517779 PASS:AI6/6,unit12,application/integration306/306,0failed/errors/skipped,16deferred; DB skipped(no schema). Closing full not run.

Stale execution quarantine implementation c6192a1dda50333e02f6ae8963772c16e90efb74; mirror SHA verified.

Native paying-context unit in verification: detector accepts opaque durable reservation and queries current school; no configured Commerce means retained unknown intent, not legacy fallback. Probe target5/5,AI311/311,0failed/errors/skipped,15deferred. Three duplicate AI-only cases from Commerce Inv78 relocated to this executed owner target. Pending28(ai15/root7/commerce5/school1). Gate g0819152543511 PASS:AI6/6,unit12,application/integration311/311,0failed/errors/skipped,15deferred; DB skipped. No full/closing.

Native paying context implementation c22e66a6b3802e6dbcf0ceaeff5f6935903d0c62; mirror SHA verified.

Native person aggregate unit in verification: target3/3,AI314/314,0failed/errors/skipped,14deferred; two explicit school origins and unrelated-person counterexample; root Inv77 assertions relocated. Initial preflight refused OFF own reader before tests; exactly one local read capability enabled and catalogs regenerated. No test ran under OFF. Pending26(ai14/root6/commerce5/school1); gate g0824242565345 PASS,AI6/6/unit12/application/integration314/314,14deferred,DB skipped; no closing/full.

Native person aggregate implementation 88537b1940534a03aeb8626acfc2bee6b9b5e01a; mirror SHA verified.

Current entitlement audit unit in verification: native target5/5,AI319/319,0failed/errors/skipped,13deferred; root Inv45 relocated. Current Commerce facts replace local defaults; unused local grant fallback removed, SQL baseline shrunk. Pending24(ai13/root5/commerce5/school1); gate g0836562604496 PASS,AI6/6/unit12/application/integration319/319,13deferred,DB skipped; no closing/full. New receipt protocol proposal/owner question recorded in wave-C-proposals.md; no protocol selected or implemented. Source observation: AgentTaskReader.output checks capture only and isAttested checks current consent but neither checks current Commerce grant; paid disclosure guard remains a separate necessary unit.

Current entitlement audit implementation 08311887a858e6e1234b9e105db92d359455020f; mirror SHA verified.

Paid disclosure guard unit in verification: RunIntent57/57,424assertions,0failed/errors/skipped. Captured paid output/attestation recheck current Commerce; paid personal output rechecks consent; denial retains private data and regrant does not recapture; local transaction refuses before owner IO. Initial scoped run53passed/4errors from missing AgentRunRequest import in new helper; fixed. Supplemental source symbol checker proved injected missing import RED and fixed source GREEN, uses AST + Composer metadata without app boot; initial host8.4/app8.5 mismatch corrected to metadata-only (canonical business tests still PHP8.5 wrapper). Pending24 unchanged; gate g0851592658670 PASS,AI6/6/unit12/application/integration323/323,13deferred,DB skipped; no closing/full.

Owner approved native parent inbox + E1 crisis receipt on 2026-10-16; implementation not begun. Owner-to-AI user/deferred principal remains deferred. A documentation edit used an outdated wrapped anchor and was rejected before mutation; actual range refreshed, source/test evidence unchanged.

Paid disclosure guard implementation f31764c9a77f38c92af1321394d7123570213c1e; mirror SHA verified.

Cancellation readiness: shared terminal guard, scoped63/63/493assertions; own reader flag activated after OFF preflight, no test under OFF. Preflight command used nonexistent tools/bin/static-arch and stopped before gate; corrected to existing tools/tests/static-arch/run.php after enumerating tools. Green suites were not repeated for this command-path failure.

Cancellation readiness gate g0908132707413 PASS: AI6/6/unit12/application+integration323/323,13deferred,DB skipped.

Cancellation readiness implementation c62835fcffc7b1d495d762161679c3caecb2e0aa; mirror SHA verified.

Ledger formatting correction: a full JSON serialization used indent2 instead of the existing indent1 and expanded the cancellation diff. Original bytes restored around the one inserted property, whole-document semantic equality asserted. No business/source changes or repeated suites.

TOOLS historical test discovery: receipt-schema all-service gate g0914312733059 stopped at Commerce, Billing130passed/3errors in each application/integration from the already-replaced foreign AI Inv78 source. Runner only deferred pending/blocked and erroneously executed replaced_by/obsolete history. Native AI replacement5/5 preserved. Partition now reports historical exclusions separately with zero passed credit; empty disposition refuses. Two actual workspace regression cases,29rules green. Receipt schema work temporarily stashed by exact own paths; unrelated deletion preserved. No service source was edited during gate.

Historical discovery gate g0921422774423 PASS: Commerce9suites/8passed/1no-tests/0failed; Billing130/130 and Marketplace80/80 in both contours. DB skipped. Pending24 unchanged.

Historical discovery implementation 862e3cc07d0c61acb4e68d6efe5e6998453bb527; mirror SHA verified.

Transport sender identity unit in verification: canonical RED g0925202797201 DB67passed/1failed, actual ai_runtime accepted a foreign notifications producer through13-argument append. Current code binds sender/event prefix/consumer aliases to owning runtime LOGIN from canonical module/service metadata, stores immutable publisher_role, and quarantines unproven legacy publication before receiver/ACK. All5/12/13 ABIs retained; schema receipt work stays in scoped stash. No dev database/provider or owner principal propagation changed.

Sender guard first implementation gate g0928462818483: C13/C14/C15 passed (8foreign denials,3senderABIs,ownconsumer,retained legacy quarantine/no upgrade), but whole DB68passed/2failed because new technical principal_aliases table lacked an explicit data-ownership entry (V1 and clean-again control). Added the exact integration-owned metadata declaration; no ownership rule or grant weakened.

Sender identity gate g0931242837260 PASS, DB70/70/static29/0failed/errors; tests C13-C15 prove real LOGIN denials, ABI compatibility, legacy hold and no provenance upgrade. No service source changes or closing full. Pending24 unchanged. Receipt-schema stash remains to restore.

Sender identity implementation f05c6d56d7e4a56350587811f378d538cd3d90b1; mirror SHA verified.

Receipt schema restored by exact eight own source/config paths from scoped stash; ledger row merged structurally, original discovery fix and all later records preserved. Same bounded uuid_list source and canonical unit8/8/15assertions as before; new sender binding is now proven DB70/70. Resuming all15 serial gate for schema; initial g0914312733059 remains failed, not PASS.

Native crisis receipt schema gate g0935272860974 PASS:15services/110contours/96passed/10no-tests/4skeleton/0failed, DB70/70,contracts221/48,compat221/47/breaking0,static29. Native schema unit8/8,Notificationsunit12/application+integration20/20; AI323/323,pending24. Neither empty contours nor schema tests are business delivery PASS; native effect and AI consumer remain next.

Crisis receipt schema implementation a4dd2a9fd4097e07a44795156f192fc964e5a540; mirror SHA verified.

Native crisis inbox owner in verification: canonical target12/12,99assertions,0failed/errors/skipped; actual notifications_runtime fenced receiver, deferred custody then atomic native inbox/receipt/confirmation. Current Identity facts, all-parent contacts, no generation/money/external-driver dependency. Stable notify.route_event preserved for pinned recipients. First run11passed/1failed only from JSONB object key order; semantic object comparison fixed, parent lists still exact ordered proof. Preflight1/12/2 methods, three own flags activated after OFF reports; foreign shared Identity flag left OFF. Tool traces native ServiceCatalog calls (Admission helper only indexed for AI); native four-part capability names avoid collision with wire operation IDs in Clients. Closed debt and four current consumer metadata links updated with adapter. Source publisher is an explicit test fixture; no live owner acceptance. AI receipt consumer not implemented yet.

Native crisis inbox owner gate g1003312968667 PASS:Notifications6/6/unit12/application+integration32/32,0failed/errors/skipped,9deferred; schema unchanged DB skipped,static29. Next: generic carrier-intent down() currently drops saved custody/dedup state; protect it with a real migration negative, then AI receipt/source binding. Pending24 unchanged; no closing/full or live acceptance.

Native crisis inbox implementation 7ee34793180b0d1eaa10671f078aa64e2fa48a6a; mirror SHA verified.

Generic carrier intent schema rollback guard in verification: canonical RED1passed/5failed (old down() discarded all5 saved states); GREEN6/6,32assertions from installed synchronized package migration. Empty carrier actually down/up, retained rows and fence columns verified unchanged before any DDL. Generic technical guard only, no business state in chassis. First README patch used an unverified heading and was rejected before mutation; actual source refreshed and exact heading used. Pending24 unchanged; AI receipt application remains next.

Carrier rollback follow-up: first service/schema gate g1015153011161 passed6/6 andDB70, but source review found a check/drop race. New actual second-connection insertion after the empty-check snapshot committed and was discarded (focused RED0passed/1failed, l39e846694f). Fence migration now locks inbox/intents/outbox in a transaction before the check and DDL. Canonical scoped GREEN7/7,35assertions,lcbdda77980; physical ingress blocked with exact55P03, empty round trip still works. Rerunning affected service/schema checks due this new correctness input; old gate is not final evidence for changed source.

Carrier intent rollback final gate g1031363055845 PASS:Notifications6/6/unit12/application+integration39/39,0failed/errors/skipped,9deferred; DB70/70/static29. Target7/7/35assertions, includes physical second-connection ingress fence. Pending24 unchanged, no closing full. Next AI receipt source binding and application.

Carrier intent rollback implementation a42b7563973d1eb6c0bb4c30bdcd62b65a2c5292; mirror SHA verified.

AI crisis receipt component checkpoint: canonical scoped25/25,129assertions
(receiver14, binding migration7, existing fork/order4),0failed/errors/skipped.
New own receipt handler flag activated only after OFF preflight; source6 and
detector1 indexed methods already ON, no foreign tables. AI now binds exact
school/source at detection; fenced receipt validates source/crisis/student/school,
sets receipt reference and AI observation time once. Legacy raw timestamps do not
certify delivery. Additive own schema backfills only unambiguous explicit outbox
origin and refuses rollback over used references. No foreign owner IO in receiver.
First scoped run9passed/15errors/1failed: school policy fixture missing and raw
SQL timestamp string normalization. Seeded exact school snapshot and compared
same timestamp instants; subsequent25/25. Registry formatting/ledger preparation
assertion stopped before mutation; actual compact handler anchor then used,
whole-document semantic equality checked. An accidental non-fail-fast shell ran
ledger before new rows were registered (2missing); subsequent checked sequence
registered both actual runner facts and passed554files/0violations. Static29green.
Pending24 unchanged; service/schema gate next, no closing full or live acceptance.

AI crisis receipt final gate g1056543127898 PASS:AI6/6/unit12,
application+integration344/344,1504assertions per contour,13deferred;
DB44/44 (selected AI schema plus generic controls),static29rules,
contracts221/48,compat221/48/breaking0. Earlier all-service DB70 is separate.
Preflight Deptrac refused the new Application→Infrastructure admission dependency;
native ServiceCatalog replaced it, fresh2method/ON report passed and final suites
verify changed source. Initial compat used unsupported --base spelling (zero
comparison); corrected --base-dir with _shared, actual221operations before gate.
No baseline/architecture gate weakened. Pending24; no closing full or live acceptance.
