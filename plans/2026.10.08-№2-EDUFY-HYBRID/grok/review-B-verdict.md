# B5.1 / конец волны B — независимый вердикт Codex

**Вердикт: needs_changes.** Проверено 2026-10-11. B5.1 остаётся
`ready_for_review`; независимой приёмки волны B нет. Найдены F1–F11 ниже.
Реализацию продукта Codex не менял. Следующая работа — исправления этой точки
и ограниченная перепроверка, максимум два будущих цикла fix→recheck.
Волна C, merge PR #14, main, force-push и deploy не разрешены этим ревью.

## Объект проверки и обязательный внешний gate

- Свежий clone: `/tmp/edufy-b-review-VC53XXbY/repo`; исходная рабочая копия
  `/home/vostrikov/projects/edufy` не использовалась.
- Проверенный tip: `60ac46b73dc448d8cb0d4de67bbc9194d80b9e8f`.
- Код B5.1: `5957c02274846f6ea7ab4217268a841d1b4e4d76`.
- Diff всей B: `5e3fd1f3ab98269d91f652695a16c3f47efd3865..60ac46b73dc448d8cb0d4de67bbc9194d80b9e8f`.
- [PR #14](https://github.com/axiomasoft/edufy/pull/14) при первом и повторном
  чтении OPEN, draft, на этом tip. `gh pr view 14 --repo axiomasoft/edufy
  --json headRefOid,state,isDraft,statusCheckRollup`: exit 0.
- [Run 38114193779](https://github.com/axiomasoft/edufy/actions/runs/38114193779):
  FAILURE, в том числе [CI gate](https://github.com/axiomasoft/edufy/actions/runs/38114193779/job/114395709603).
  `gh api repos/axiomasoft/edufy/actions/runs/38114193779/jobs`: exit 0;
  шесть failed jobs имеют `runner_id=0`, `steps=[]`, четыре downstream jobs skipped.
  Annotations CI gate, прочитанные через `gh api .../check-runs/114395709603/annotations`,
  exit 0: “The job was not started because recent account payments have failed
  or your spending limit needs to be increased.”

По `review.md:40` (§6) красный ci-gate сам по себе ограничивает вердикт до
`needs_changes`. Разрешение владельца от 2026-10-10 разрешало начать B, но не
отменяло её приёмочный gate. Это **не blocked**: доступ к репозиторию,
закреплённым AzGuard/Chatom и собственной БД получен. F1–F11 также требуют
изменений независимо от биллинга.

## Среда и способ запуска

Одноразовый PostgreSQL 16/pgvector, tmpfs, без опубликованного порта.
Основной проект/network: `edufy-codexb-261011vc`; собственный label
`net.edufy.test-run=codexb_261011vc`. Каждая БД имеет имя
`edufy_<TEST_RUN_ID>_test` и COMMENT `edufy-test-run:<TEST_RUN_ID>`.
Использованы реальные `identity_runtime`, `school_runtime`, `government_runtime`,
`academy_runtime`, `files_runtime`, `notifications_runtime`, `platform_runtime`,
`learning_runtime`, а также остальные LOGIN в матрице; migrator/maintenance
отдельны. Dev .env и dev-БД не использовались.

Логи, JSON результатов и временные reviewer-пробы сохранены **вне git**, в
`/tmp/edufy-b-review-VC53XXbY/`. Сокращения команд далее:

```text
R84 = python3 /tmp/edufy-b-review-VC53XXbY/run.py
R85 = python3 /tmp/edufy-b-review-VC53XXbY/run85.py
fresh85 <run> = REVIEW_USE85=1 python3 /tmp/edufy-b-review-VC53XXbY/fresh.py <run>
```

R84 запускает именно `/usr/bin/php8.4` 8.4.26 в контейнере со своим label;
R85 — `/usr/local/bin/php` 8.5.8 tools-образа. `REVIEW_RUN` устанавливает
`TEST_RUN_ID` и имя БД. fresh85 создаёт отдельный чистый кластер для указанного
прогона. Laravel-сьюты идут через `tools/bin/test`; отдельные SQL/static
проверки и временные reviewer-пробы перечислены ниже своими командами.

Изначальный `php8.4 composer ... install --dry-run` отказал, exit 2:
приложения требуют `~8.5.0`. Предварительные проверки 8.4 использовали
игнорируемый vendor, установленный из lock с `--ignore-platform-req=php
--no-scripts`; это ограничение предварительного прогона, не изменение продукта.
Lock показывает Laravel `^8.3`, PHPUnit/Pest 8.4, а не заявленное мной в первом
уточнении требование 8.5 у этих библиотек. Владелец разрешил Laravel-сьюты на
8.5; четыре основных сьюта повторены на 8.5 без изменения исходников.
`php8.5 composer -d apps/notifications check-platform-reqs`: exit 0, PHP 8.5.11
на host удовлетворяет требованиям. Сервисные образы собраны штатно на pinned
8.5 base из Dockerfile. Миграция PHP в репозитории не выполнялась.

## Реальные команды и counts

В строках SQL-проб exit 0 означает, что проверяющий скрипт подтвердил указанный
результат, включая воспроизведённый дефект; это не PASS продукта.

| Команда | Exit | Counts / результат |
|---|---:|---|
| `php8.4 tools/bin/fetch-private` с токеном текущей gh-сессии в env | 0 | AzGuard `fb89b1b3`, Chatom `8d6b2ac0`, 2 pinned checkout |
| `php8.4 tools/bin/workspace check` после fetch | 0 | 0 violations |
| `php8.4 tools/bin/test ledger` | 0 | 478 files; moved 66, obsolete 19, pending 365, replaced_by 28; violations 0 |
| `php8.4 tools/bin/contracts check` | 0 | 216 operations, 44 events, errors 0 |
| `XDEBUG_MODE=off php8.4 tools/tests/static-arch/run.php` | 1 | 9 rules, 2 failed, 0 errors; F10 |
| `XDEBUG_MODE=off php8.4 /tmp/edufy-b-review-VC53XXbY/ownership-probe.php` | 0 | actual hits 13; новая ссылка в новом файле обнаружена, в blocked файле — нет; F8 |
| `R84 tools/bin/db provision`; `R84 tools/bin/db migrate school/identity/files/notifications` | 0 | 59 roles, 42 LOGIN; четыре owner migrations зелёные |
| `R84 tools/tests/outbox-transport.php` (`codexb_261011vc`) | 0 | 8 PASS: rollback, append replay, pinned fan-out, grants |
| `REVIEW_RUN=cbfence01 R84 tools/bin/db provision`, затем `db migrate school`, `notifications`, `files` | 0 | новая отмеченная БД для fence |
| `REVIEW_RUN=cbfence01 R84 tools/tests/delivery-fence.php` | 0 | 20 passed, 0 failed |
| `R84 tools/tests/k1-canonical-reference.php` (`codexb_261011vc`) | 0 | 15 passed, 0 failed |
| `R84 tools/tests/k2-binding.php` (`codexb_261011vc`) | 0 | 19 passed, 0 failed |
| `fresh85 cb85id01 tools/bin/test module Identity --suite application` | 0 | 43 passed, 246 assertions, failed/errors/skipped 0, deferred 0 |
| `fresh85 cb85files01 tools/bin/test module Files --suite application` | 0 | 16 passed, 114 assertions, failed/errors/skipped 0, deferred 0 |
| `fresh85 cb85plat01 tools/bin/test module Platform --suite application` | 0 | 98 passed, 553 assertions, failed/errors/skipped 0, deferred 0 |
| `fresh85 cb85ntf01 tools/bin/test module Notifications --suite application` | 0 | 15 passed, 73 assertions, failed/errors/skipped 0, deferred 9 |
| `REVIEW_RUN=cbsorg01 R84 tools/bin/test module SchoolOrg --suite application --filter=RawSchoolSqlGuardTest\|TerritoryAncestryGuardTest` | 0 | 4 passed, 8 assertions, failed/errors/skipped 0, deferred 4 |
| `fresh85 cb85gov01 tools/bin/test module Government --suite application --filter=MinistryAzGuardGrantTest` | 1 | 1 test, 0 passed, 1 error, 0 assertions, skipped 0, deferred 15; F11 |
| `REVIEW_RUN=cbclean01 R85 /review/government-probe.php` (проба также выполнена R84) | 0 | allowed within ministry=true; without scope=false; platform-admin=false; exception=null |
| `REVIEW_RUN=cbclean01 R85 /review/school-probe.php` | 0 | own director=true, другой аккаунт без роли, чужая школа denied; schoolIds SQLSTATE 42P01; F7 |
| `REVIEW_RUN=cbclean01 R84 tools/bin/db provision`, `db migrate all` | 0 | все 14 owner schemas установлены |
| `REVIEW_RUN=cbclean01 R84 tools/bin/db catalog --out=/review/db-catalog.json` | 0 | catalog для следующей команды |
| `REVIEW_RUN=cbclean01 R84 tools/bin/db verify --catalog=/review/db-catalog.json --out=/review/db-verify.json` | 1 | relations 461, functions 44, triggers 110, local FKs 227; V1 violations 33; F9 |
| `REVIEW_RUN=cbclean01 R84 tools/bin/db matrix --out=/review/db-matrix.json` | 0 | 868 checks, 868 pass, 0 miss |
| `REVIEW_RUN=cbclean01 R84 /review/sql-probe.php` | 0 | 6 prepared INSERT denied 42501; противоположные FOR SHARE оба commit; 2 реально видимых PUBLIC grants всё ещё denied 42501 |
| `REVIEW_RUN=cbclean01 R85 /review/notifications-probe.php` | 0 | 3 воспроизведения F1–F3, повторены на 8.5; отдельные backend PID 864/865 |
| `REVIEW_RUN=cbclean01 R85 /review/platform-fence-probe.php` | 0 | эффект=1 при integration state=pending, local claim age=1000s; F4 |

Команды `--out=/review/<name>.json` в логах дают те же counts. Предварительные
четыре application-прогона R84 дали те же итоговые зелёные counts. До отделения
чистых кластеров Notifications/Platform падали из-за уже созданных LOGIN с
другими паролями; первый fence запуск был загрязнён предыдущим transport
прогоном. Эти результаты не считаются продуктовыми findings и не выдаются за
зелёные. Первый ошибочный image `--base` с неверно скопированным digest и
первый запуск дочернего PHP с несовместимым ini также отброшены после исправления
только reviewer-среды. Продуктовые изменения не делались.

`REVIEW_RUN=cbcmp<service-prefix> R84 tools/bin/test service <service> --suite component`:

| Service | Exit | Tests / assertions | Failed/errors/skipped |
|---|---:|---:|---:|
| notifications | 0 | 7 / 47 | 0 |
| identity | 0 | 7 / 49 | 0 |
| files | 0 | 7 / 44 | 0 |
| platform | 0 | 7 / 51 | 0 |
| school | 0 | 7 / 93 | 0 |
| academy | 0 | 7 / 50 | 0 |
| government | 0 | 7 / 52 | 0 |

В каждой строке исполнен `test_tenant_sql_guard_denies_raw_and_foreign_school_sql`.
`R84 tools/tests/container-sweep.php <service>`: exit 0 у тех же семи; classes
64/44/51/57/265/85/57 соответственно; binding/other/unloadable 0.
`container-sweep.known.json` пуст. `R84 tools/bin/test service notifications
--suite boot`: exit 0, 3 tests / 8 assertions.

`R84 tools/bin/test module Journal|Contingent|Clubs --suite unit
--filter=HttpNotificationIntent\|HttpFiles`: exit 0; соответственно 7/11,
3/5, 2/3 tests/assertions, failed/errors/skipped 0. Эти фильтры не считаются
полными сьютами.

Для каждого из семи сервисов реально выполнены `TEST_RUN_ID=codexb_261011vc
php8.4 tools/bin/image build <s> --tag=edufy/codex-b-<s>:261011vc` и
`php8.4 tools/bin/image inventory <s> --tag=...`:

| Service | Build/inventory exit | Packages / classes | Inventory violations | Runtime `artisan edufy:outbox:sweep` exit |
|---|---:|---:|---:|---:|
| notifications | 0 / 0 | 81 / 4525 | 0 | 1, F5 |
| identity | 0 / 0 | 82 / 4936 | 0 | 0 |
| files | 0 / 0 | 81 / 4521 | 0 | 0 |
| platform | 0 / 0 | 81 / 4541 | 0 | 1, F6 |
| school | 0 / 0 | 86 / 5438 | 0 | 0 |
| academy | 0 / 0 | 81 / 4574 | 0 | 0 |
| government | 0 / 0 | 82 / 4969 | 0 | 0 |

Runtime-команды запускались `docker run --label net.edufy.test-run=codexb_261011vc
--network edufy-codexb-261011vc --entrypoint /usr/local/bin/php <image> artisan
edufy:outbox:sweep`, с test DSN, своим runtime LOGIN и `QUEUE_CONNECTION=database`.
Пять зелёных команд: published=0, claimed=0. School дополнительно:
`/review-school.php before` exit 0, business fixture + audit + outbox commit,
published=1/jobs=1, foreign Identity class absent; `artisan queue:work --once
--stop-when-empty --queue=school` exit 0, один OutboxPublishedJob DONE;
`/review-school.php after` exit 0, jobs_left=0. Это проверка publication worker,
а не обещание внешней доставки. Сценарии записаны в `worker-*.log`.

## Findings

Все findings имеют severity **Major**: нарушают поведение или обязательную
проверку этой точки. Ни один не основан на предпочтении стиля.

**F1 — теряются получатели.** `modules/notifications/Notifications/src/Application/Delivery/ExternalIntentMachine.php:151`.
Trigger: submit через настоящий WireKernel с двумя валидными recipient IDs.
Expected: обработать обоих и подтверждать intent после требуемых доставок.
Actual: resolve/submit только для первого; calls=1 вместо 2, intent=confirmed.
Impact: второй получатель, в том числе crisis, молча теряет уведомление.
Нарушены `02-B.md` B5.1-1/2/4; контракт допускает до 100 IDs.

**F2 — отзыв во время resolve не закрывает отправку.**
`modules/notifications/Notifications/src/Application/Delivery/ExternalIntentMachine.php:148`;
обновление лишь pending — там же `:54`.
Trigger: sensitive intent уже submitting; пока contacts.resolve выполняется,
тот же owner через WireKernel передаёт новый operation с тем же audience_ref
и `authorization_allowed=false`, до первого provider submit.
Expected: ещё не отправленное намерение становится failed, provider calls=0.
Actual: первая проверка authorization уже прошла; submitting не инвалидируется,
calls=1, state=confirmed. Impact: sensitive отправка после принятого отзыва.
Нарушены `02-B.md` B2.1-4 и B5.1-2.

**F3 — живой submit принимается за остаток упавшего worker.**
`modules/notifications/Notifications/src/Application/Delivery/ExternalIntentMachine.php:99`, `:140`.
Trigger: relay A ещё выполняет provider.submit; relay B на другом соединении
видит submitting и provider status=absent до завершения первого запроса.
Expected: сохранить владение активным submit; второй submit не запускать.
Actual: B меняет state на pending, A получает accepted, но saveIfSubmitting
уже ничего не сохраняет; следующий relay повторяет submit. Реально calls=2,
один и тот же provider key; после первого accept state=pending.
Impact: повтор внешнего эффекта у провайдера без idempotency либо потеря
подтверждения. Нарушен `02-B.md` B5.1-3.

**F4 — Platform обходит integration fence.**
`modules/platform/Platform/src/Infrastructure/Outbox/OutboxRelay.php:50`;
вызванный legacy путь — `packages/outbox/src/Relay.php:240`.
Trigger: реальный platform_runtime, local claimed_by совпадает, local claim
старше 1000s, integration delivery ещё pending, lease не выдавалась.
Expected: до актуального integration fence effect=0.
Actual: привязанный OutboxRelay.deliver выполняет local handler и commit
effect/inbox; effect=1, integration всё ещё pending. Проба не снимала guard
и не добавляла runtime grants; заменён только локальный handler/registry.
Platform.sweep сохраняет общий local claim/retry вместо per-consumer lease.
Impact: запрет stale эффекта и единый retry owner не обеспечены для Platform.
Нарушены `02-B.md` B1.2-1/2/3 и `grok/README.md` §2.6.

**F5 — Notifications transport не стартует.**
`modules/notifications/Notifications/src/NotificationsServiceProvider.php:93`,
`modules/notifications/Notifications/src/Infrastructure/Composition/NotificationsOperations.php:53`.
Trigger: штатный outbox sweep из собранного Notifications image под runtime LOGIN.
Expected: разрешённый B1.1 local EventRegistry, exit 0.
Actual: `Capability unavailable: notifications.events.attest (not_in_service_catalog)`,
exit 1 при разрешении EventRegistry. Sweep binding проверял только concrete
classes и пропустил отказ interface resolution.
Impact: Notifications не берёт transport deliveries штатной командой.
Нарушено `02-B.md` B1.1 «Готово» (реальные EventRegistry/worker всех владельцев).

**F6 — Platform publication блокируется tenant guard.**
`packages/outbox/src/Relay.php:122`;
`modules/platform/Platform/src/Infrastructure/Tenancy/PlatformTenantSqlCarrierRule.php:50`.
Trigger: штатный sweep Platform image даже на пустом outbox.
Expected: owner publication reader допускается narrow rule при сохранении
tenant guard, exit 0. Actual: publishRows SELECT не содержит tenant predicate;
rule перечисляет sweep/deliver/ack/fail, но не publication path;
`Каждый школьный SQL-носитель требует tenant-предикат`, exit 1.
Impact: durable Platform publication не обслуживается. Нарушены `02-B.md`
B1.1-4/«Готово», B4.2 (рабочие maintenance-команды). Guard не ослаблялся.

**F7 — собственный каталог школ упирается в чужую таблицу.**
`modules/school/Contingent/src/Infrastructure/SchoolMembershipEloquentReader.php:34`,
`modules/school/Contingent/src/Infrastructure/Tenancy/ContingentTenantSqlExemption.php:102`.
Trigger: новый B2.1 SchoolOrg local adapter, активный Director в настоящей
school-таблице; вызов schoolIds на чистой owner-схеме.
Expected: school ID из school membership без SQL в Identity.
Actual: SQL exemption читает idt_parent_links на school connection и падает
с 42P01 до результата. inSchool у своего директора работает; другой аккаунт
не получает роль, чужая школа denied. Impact: каталог membership не работает
даже для staff без родительских отношений.
Место было ledger-blocked с owning iteration B2.1, но новый local binding
сделал его частью обещанного работающего каталога. Нарушены `02-B.md`
B2.1-3/«Готово», ADR-006 и `grok/README.md` §2.5.

**F8 — residual_foreign_sql маскирует новые SQL-места.**
`tools/tests/static-arch/TableOwnershipTest.php:202`, `:127`.
Trigger: в отдельной reviewer-копии добавить новое DB::table('ai_agents')
в `modules/commerce/Billing/src/Infrastructure/Detectors/OrphanConsumeEntryDetector.php`,
который уже blocked для owner ai. Expected: новое место отсутствует в ledger
и должно обнаруживаться. Actual: из site удаляется line, исключение становится
file+owner; новый SQL не добавляет finding. Контроль: тот же SQL в новом файле
обнаруживается. Impact: можно расширять foreign SQL без падения правила.
Нарушено `02-B.md` B1.1 «Готово» (TableOwnership/shrink-only).

**F9 — 33 новых relation отсутствуют в ownership manifest.**
`packages/outbox/database/migrations/2026_10_11_130100_create_policy_snapshot.php:14`;
`modules/notifications/Notifications/database/migrations/2026_10_11_180000_create_notification_external_intents.php:18`.
Trigger: provision + migrate all + db catalog + db verify на чистой БД.
Expected: каждый установленный объект классифицирован ровно по owner.
Actual: V1=33 — carrier_policy_snapshot/override у 14 владельцев (28),
Notifications external intents/authorizations (2), Platform audit_projection,
audit_projection_cursor, set_scope_ancestry (3).
Impact: clean-install gate красный; полный registered inventory не согласован
с установленной схемой. Нарушены ADR-006 (сохранённые V1–V7), `02-B.md` B4.2-5.
Гранты отдельно прошли 868/868; это не утверждение о broad grant leak.

**F10 — blocking static-arch не согласован с волной B.**
`architecture/ledger/table-ownership-baseline.json:18`;
`modules/school/SchoolOrg/tests/Feature/Tenancy/TerritoryAncestryGuardTest.php:21`;
`modules/files/Files/src/FilesServiceProvider.php:75`;
`modules/platform/Platform/src/PlatformServiceProvider.php:93`.
Trigger: штатный static-arch на неизменённом clone.
Expected: обязательные правила зелёные, baseline только уменьшается.
Actual: TableOwnership — 5 устаревших Platform entries, новый неучтённый
SchoolOrg org_regions; baseline 17, actual hits 13. TenantBypass — две новые
dynamic dispatch формы. Всего 9 rules / 2 failed / 0 errors.
Impact: после восстановления Actions quality gate всё равно падает на этом
коде. Это совместимость реализации с принятым blocking rule, не утверждение,
что сама fixed-map dispatch даёт обход авторизации.
Нарушены `02-B.md` B1.1/TableOwnership, B4.2 (перенос owner-тестов), ADR-006
(blocking static rules сохраняются).

**F11 — moved проверка ministry grants красная на этой точке.**
`modules/government/Government/tests/Feature/MinistryAzGuardGrantTest.php:13`.
Trigger: собственный application suite с фильтром на fresh PostgreSQL, PHP 8.5.
Expected: representative positive/negative grants тест действительно зелёный.
Actual: factory после K1 migration обращается к отсутствующей identity schema;
3F000, 1 error, 0 assertions. Impact: прежний B2.1 PASS не является текущим
доказательством; проверка не совместима с текущим owner test contour.
Нарушены общее «Готово» `02-B.md` (c), B2.1 «Проверки», `review.md` §2.
Отдельная проба на реально provisioned K1 под government_runtime подтвердила
within-ministry allow и outside-scope deny; реализации grants отдельный дефект
на основании этого тестового сбоя не приписывается.

## Что подтверждено и где предел

Transport-пробы действительно проверяют rollback inbox/effect, независимые
consumers, expired/stale lease, reclaim против held effect, dead payload,
replay append и pinned recipients. В git delivery-fence.php введён одним
коммитом B1.2 и далее не менялся. Исходник первого незафиксированного 17/2
прогона отсутствует: утверждать, что его байты не ослаблялись, невозможно.
Текущие 20/0 реально исполнены; ослабления между сохранёнными версиями нет.
Общий FencedConsumer зелёный не закрывает отдельный дефект Platform F4.

Identity application включает cookie/CSRF, opaque sha256 credentials около
60s, online deny expired/revoked/merged/missing, canonical races, contacts
PII minimization/8-hop bound и UserErasure. K1 owner NOLOGIN, no PUBLIC,
learning 42501, конфликт UPDATE против SHARE и совместимые SHARE проверены.
197 historical pending:B2.2 IDs закрыты 197 K1 overlay IDs, unmatched 0;
latest test ledger pending:B для этой точки не найден. Исторические строки
не следует трактовать как текущий незакрытый тест. Consent owner=identity,
ministry context owner=government в capabilities совпадают с кодом;
принятое владельцем распределение не пересматривалось.

Files suite включает bytes/storage, scan unavailable fail-closed, permission
adapters school/academy/content, upload/prepare/download и tombstone/hold.
K2 real-LOGIN 19/0 включает rollback approval+binding+audit, rebind/partial/
stale/expired denial, same hash/reuse, role membership, race/revoke, bounded
retry. Шесть собственных INSERT-проб исключили подделку prepared потребителем;
PUBLIC EXECUTE, даже реально выданный, не отменил session_user denial.
Полные domain approval workflows трёх consumers не запускались: raw K2
fixture не выдаётся за их end-to-end приёмку.

Platform 98/553 включает snapshot/floors/null scope, stale policy,
owner audit+outbox rollback, projection dedup/outage, current-version terminal
acks, missing ack отказ, hold/previous-version отказ, maintenance credentials,
scheduler second replica blocked без изменения заявки. AccountRetentionClock
и LifecycleSchoolDirectory читают local acknowledgement, не identity.users/
org_schools. Отдельно исполнены SchoolOrg territory, Files tombstone,
Notifications partition detach/finalize/recovery/maintenance-deny и Identity
user deletion; они не skipped. Команды erasure:run, relay:sweep,
retention:purge присутствуют и проверялись Platform suite. Их общий transport
publication остаётся затронут F6.

Notifications штатные 15/73 подтверждают idempotent submit/status/409,
pending revoke, merged successor, timeout-after-accept uncertain без повторного
submit, reconciliation submitting и crisis intent confirmed при невызываемом
AI порте, который настроен бросить ошибку. Последнее не является проверкой
всего старого crisis routing. Production provider возвращает rejected/unknown
без сетевого вызова. ResolveRecipients использует owner IDs, foreign Journal/
Clubs/School readers из этого пути удалены. F1–F3 показывают границы зелёных
одноадресных и последовательных fixtures.

Девять deferred Notifications files не запускались и не считаются PASS:
CategoryRegistryTest, ClubVettingRoutingTest, Digest/DigestWindowTest,
DigestConcurrencyTest, DurableDeliveryTest, EnrollmentAcceptanceTest,
GovernmentVettingRoutingTest, NotificationsTest, Routing/TransferConsumerContractTest.
В NotificationsTest:36 остаётся обязательный crisis сценарий immediate in-app
при daily_digest/disabled preferences; в DurableDeliveryTest:165 — продолжение
доставки второму получателю после отказа первого. Эти ветви не доказаны
штатным B5.1 suite. F1 отдельно воспроизведён на новом API.

Не запускались полные Journal, Clubs и Contingent suites, все service
images/56 process roles, остальные image inventories, полный module
independence/isolation/runner-negative прогон волны A, deptrac/pint, весь
commerce/AI/community продукт и полный crisis routing. Не запускался Actions
workflow вручную; прочитан живой status/annotations. Эти пределы не подменены
прошлыми PASS Grok. Неизменённые проверки A не повторялись; clean install/matrix
повторены из-за изменённых B DDL, K1/K2 и grants.

`python3 /tmp/edufy-b-review-VC53XXbY/cleanup-review.py`: exit 0; остановлен
1 собственный PG-контейнер, удалён 91 контейнер, 8 networks, 8 images / 9 tags,
0 volumes. Перед удалением каждого объекта проверен точный label
`net.edufy.test-run=codexb_261011vc`; глобальные операции не использовались.
После cleanup собственных containers/networks/images осталось 0; три
запрещённых BuildKit container IDs проверены через read-only inspect:
все сохранились в exited.
Cleanup касается только собственных label-объектов; dev resources,
`edufy-k1b22a`, `edufy_clean_k1clean2` и три stopped BuildKit из grok/cleanup.json
не использовались/не удалялись. Global prune и изменение default builder не
выполнялись. Результат review — документационный commit в той же feature
ветке; разрешён только fast-forward push. Approval не разрешает deploy.
