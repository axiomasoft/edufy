# Выравнивание feat/edufy-hybrid-2026-10-08 с mirror main

Решение владельца (Дмитрий, 2026-10-11): разобрать вручную 7 коммитов `mirror/main` поверх общей базы
`3c9ddbf6`, перенести недостающее, затем `git merge -s ours mirror/main` (обычный push, без force).
Main: `cb38883e cec7b5ea 85e63cec 7ce656cf 9dc18af4 78cf0f19 b1ea162e`. Feat до выравнивания: C5.1 `85c42b76`.

Обозначения: **УЖЕ НА FEAT** — то же есть на feat; **ПЕРЕНЕСЕНО** — в этой серии коммитов;
**ЗАМЕНЕНО** — сознательно не берём, есть причина; **ОТЛОЖЕНО** — в предложения/решения.

## Сводка

| Коммит main | Что | Решение |
|---|---|---|
| cb38883e | docs: рабочий репозиторий — зеркало edufier/edufy | УЖЕ НА FEAT (status.json `ci_mirror`/`repo`, handoff, README) |
| cec7b5ea | docs: зелёный Tests run 38025715493 для A5.2-5 | ПЕРЕНЕСЕНО: `iterations.A-review-fix.a5_2_5`, review_ref |
| 85e63cec | cleanup batch 1: 221 файл | ПЕРЕНЕСЕНО целиком (`git cherry-pick -n`) |
| 7ce656cf | cleanup batch 2: 3202 файла + ссылки в оставшихся документах | ПЕРЕНЕСЕНО целиком |
| 9dc18af4 | B1.1 main (outbox-пакет, schema integration) | ЗАМЕНЕНО линией feat (c4d7a78d → B5.1), 3 фикса/идеи перенесены, 1 отложена (P12) |
| 78cf0f19 | B1.1 CI follow-up | ContentStudio→edufy/outbox и pint: УЖЕ НА FEAT; vendor-link в isolation: ПЕРЕНЕСЕНО |
| b1ea162e | docs: стоп после B1.1, статусы приёмки волны A, CONTINUE.md | статусы A2.1–A5.2/A-review-fix: ПЕРЕНЕСЕНО; stop/B1.1/CONTINUE.md: ЗАМЕНЕНО (feat ушёл дальше, свой handoff) |

## 1. Cleanup (85e63cec, 7ce656cf)

- Удалено 3423 пути (221 + 3202). Полные списки — `grok/removed-from-tree-2026-10-10.txt` и
  `grok/removed-from-tree-2026-10-10-b.txt` (перенесены как есть). Группы: `plans/archive/**` 1970,
  FOUNDATION `artifacts/**` 531 + 91 документ, hybrid `artifacts/A1/**` 335 (+.gitignore), hybrid
  `execution/**` 218, `audits/2026-09-19-execution/**` 271 + 3 аудит-документа, корневые `.deptrac.cache`,
  `.phpstan-errors.json`, `.phpstan-report.txt`.
- Проверки на feat (база 3c9ddbf6 → 85c42b76):
  - ни один удаляемый путь не изменён на feat (0 из 3423); новых файлов в удаляемых каталогах нет (0);
  - точные ссылки на удалённые пути (git grep -F, 3423 шаблона) после применения: 25 строк в 9 файлах —
    тот же набор, что на main (кроме handoff.md main); все помечены `[removed from tree 2026-10-10]`
    или являются историческим описанием (`.gitignore`, results A2.1/A2.2, wave-A-summary);
  - совпадения по «голому» имени файла в изменённых на feat файлах ведут на живые копии
    (`docs/03_Dev/design/*`, миграции и классы модулей), не на удалённые;
  - до cleanup уже висели ссылки `plans/2026.08.06-EDUFY-BUILD/findings/legal-rag-2026-08.md` (docs/03_Dev,
    6 файлов): путь не существовал и до удаления; копия была в `plans/archive/**` — см. вопрос 2.
- Markdown-ссылки (относительные, по всем *.md): битых 151 → 49; новая битая только одна —
  `audits/2026-09-19-structure-and-naming.md` → удалённый `2026-09-19-edufy-audit.md` (на main так же);
  исправлено пометкой `[removed from tree 2026-10-10]` с командой восстановления. Остальные 49 существовали до cleanup.
- 30 изменённых файлов cleanup: 28 совпадают с main байт-в-байт; `.gitignore` и `Database_Schema (Edufy).md`
  = правка main + собственные правки feat (без конфликтов). handoff.md/status.json/wave-A-summary — вручную.
- Восстановление: `git restore --source=cec7b5ea|85e63cec --pathspec-from-file=<список>`.

## 2. Docs main (cb38883e, cec7b5ea, b1ea162e)

| Файл | Решение | Причина |
|---|---|---|
| status.json: `repository`/`working_repository` | УЖЕ НА FEAT | `ci_mirror`, `repo` = edufier/edufy |
| status.json: A2.1, A2.2, A2.4, A2.5, A3.1, A3.2, A4.1, A4.2, A5.1, A5.2, A-review-fix → done/accepted | ПЕРЕНЕСЕНО | head совпадают (A5.2: b6c6e715 — предок feat); приёмка владельца после r2 + run 38025715493 |
| status.json: `tree_cleanup_2026_10_10*`, `owner_decisions_2026_10_10` | ПЕРЕНЕСЕНО | |
| status.json: `status/phase/step/next_iteration` = стоп после B1.1 | ЗАМЕНЕНО | feat в волне C (C5.1) |
| status.json: `decisions_needed_owner: []`, `continue_prompt` | ЗАМЕНЕНО | решения feat в wave-*-proposals; продолжение — grok/README.md цикл |
| handoff.md (3 коммита) | ЗАМЕНЕНО + краткая ссылка | история main; на feat — раздел «Выравнивание с main» |
| grok/wave-A-summary.md | ПЕРЕНЕСЕНО (через cleanup) | |
| grok/CONTINUE.md | ЗАМЕНЕНО | промпт продолжения после B1.1 main; feat уже прошёл B1.1–B5.1 |

## 3. B1.1 main (9dc18af4) по файлам

Feat реализовал B1.1 иначе (c4d7a78d + B1.2…B5.1, CI зелёный): carriers `carrier_outbox/inbox/audit` в каждой
owner-схеме, Relay/LocalEventBus/DeadLetter, schema `integration` (catalog/publications, lease/fence).
Main: перенос Platform-outbox в `packages/outbox`, SECURITY DEFINER функции, удаление runtime Unavailable.

| Статус | Путь | Решение | Причина |
|---|---|---|---|
| M | `.github/workflows/tests.yml` | ПЕРЕНЕСЕНО (идея) | на feat транспортное доказательство B1.1 (tools/tests/outbox-transport.sh) не запускалось в CI; добавлен шаг в job DB clean install |
| M | `apps/academy/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/academy/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/academy/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/academy/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/academy/service.json` | ЗАМЕНЕНО | feat B1.1 c4d7a78d задаёт свои service.json |
| M | `apps/admin/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/admin/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/ai/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/ai/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/ai/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/ai/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/ai/service.json` | ЗАМЕНЕНО | feat B1.1 c4d7a78d задаёт свои service.json |
| M | `apps/commerce/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/commerce/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/commerce/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/commerce/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/community/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/community/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/community/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/community/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/content/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/content/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/content/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/content/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/content/service.json` | ЗАМЕНЕНО | feat B1.1 c4d7a78d задаёт свои service.json |
| M | `apps/files/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/files/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/files/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/files/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/government/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/government/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/government/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/government/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/identity/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/identity/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/identity/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/identity/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/learning/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/learning/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/learning/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/learning/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/moderation/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/moderation/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/moderation/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/moderation/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/notifications/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/notifications/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/notifications/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/notifications/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/platform/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/platform/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/platform/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/platform/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/public/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/public/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/public/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/public/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/school/bootstrap/catalog/data-ownership.json` | ЗАМЕНЕНО | feat: carriers в architecture/ledger/table-ownership-baseline.json + data-ownership.json своей B1.1 |
| M | `apps/school/bootstrap/providers.php` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/school/composer.json` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/school/composer.lock` | УЖЕ НА FEAT | c4d7a78d: outbox в composer/providers всех 14 owner apps |
| M | `apps/school/service.json` | ЗАМЕНЕНО | aicore.task.completed у feat — pending:C4.2 (ledger), контракт появится там |
| M | `architecture/ledger/hybrid-progress.json` | ЗАМЕНЕНО | ledger/manifests feat ведутся своей линией |
| M | `architecture/manifests/data-ownership.json` | ЗАМЕНЕНО | ledger/manifests feat ведутся своей линией |
| A | `contracts/ai/events/aicore.task.completed/v1.schema.json` | ЗАМЕНЕНО | pending:C4.2 на feat |
| M | `modules/academy/Clubs/tests/Feature/Membership/TransferClosureConsumerTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| M | `modules/academy/Clubs/tests/Feature/Vetting/ClubVettingConcurrencyTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| M | `modules/community/Messenger/tests/Feature/TransferCommunicationsTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| M | `modules/content/ContentStudio/src/Application/Ports/Platform/EventOutboxReader.php` | ОТЛОЖЕНО → P12 | идея верна (ModuleStatusChanged — собственное событие content, читать свой outbox); на feat порт ещё Unavailable, а ledger говорит api/B1.1 — нужна переклассификация, решение владельца |
| M | `modules/content/ContentStudio/src/ContentStudioServiceProvider.php` | ОТЛОЖЕНО → P12 | идея верна (ModuleStatusChanged — собственное событие content, читать свой outbox); на feat порт ещё Unavailable, а ledger говорит api/B1.1 — нужна переклассификация, решение владельца |
| A | `modules/content/ContentStudio/src/Infrastructure/Outbox/OwnEventOutboxReader.php` | ОТЛОЖЕНО → P12 | идея верна (ModuleStatusChanged — собственное событие content, читать свой outbox); на feat порт ещё Unavailable, а ledger говорит api/B1.1 — нужна переклассификация, решение владельца |
| D | `modules/content/ContentStudio/src/Infrastructure/Unavailable/PlatformEventOutboxReader.php` | ОТЛОЖЕНО → P12 | идея верна (ModuleStatusChanged — собственное событие content, читать свой outbox); на feat порт ещё Unavailable, а ledger говорит api/B1.1 — нужна переклассификация, решение владельца |
| M | `modules/moderation/Moderation/database/migrations/2026_09_21_150080_register_marketplace_enum_deltas.php` | ПЕРЕНЕСЕНО | удалена проба чужой таблицы crs_courses (никогда не срабатывает под ADR-006) |
| M | `modules/moderation/Moderation/tests/Feature/NotificationRoutingTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| M | `modules/notifications/Notifications/tests/Feature/ClubVettingRoutingTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| M | `modules/notifications/Notifications/tests/Feature/EnrollmentAcceptanceTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| M | `modules/notifications/Notifications/tests/Feature/Routing/TransferConsumerContractTest.php` | ЗАМЕНЕНО | адаптация тестов к API outbox main; на feat тесты адаптированы к своему API (зелёные) |
| D | `modules/platform/Platform/routes/console.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| D | `modules/platform/Platform/src/Contracts/Cancellable.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/src/Infrastructure/Tenancy/PlatformTenantSqlCarrierRule.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/src/PlatformServiceProvider.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| D | `modules/platform/Platform/src/Presentation/Console/RelaySweepCommand.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/tests/Feature/Events/DomainEventsTest.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/tests/Feature/Events/EventRegistryIntegrityTest.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/tests/Feature/Events/concurrency-worker.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/tests/Feature/Retention/RetentionTest.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| M | `modules/platform/Platform/tests/Feature/Tenancy/TenantSqlGuardMetadataTest.php` | ЗАМЕНЕНО | main перенёс outbox Platform в пакет; feat держит Platform-outbox + carriers (свой дизайн B1.1) |
| A | `packages/kernel/src/Events/Cancellable.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/kernel/src/Events/EventEnvelopeCodec.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/composer.json` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/database/integration/integration.sql` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R089 | `modules/platform/Platform/database/migrations/2026_09_12_010030_create_audit_log_table.php → packages/outbox/database/migrations/2026_09_12_010030_create_audit_log_table.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R089 | `modules/platform/Platform/database/migrations/2026_09_13_010040_create_domain_event_outbox_table.php → packages/outbox/database/migrations/2026_09_13_010040_create_domain_event_outbox_table.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R083 | `modules/platform/Platform/database/migrations/2026_09_13_010050_create_domain_event_inbox_table.php → packages/outbox/database/migrations/2026_09_13_010050_create_domain_event_inbox_table.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/database/migrations/2026_10_10_000001_add_transport_columns_to_domain_event_outbox.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/phpunit.pgsql.xml` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/phpunit.xml` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/Console/AuditPartitionsCommand.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/Console/RelayCommand.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R097 | `modules/platform/Platform/src/Infrastructure/Outbox/DeadLetterStore.php → packages/outbox/src/DeadLetterStore.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R082 | `modules/platform/Platform/src/Infrastructure/Outbox/DomainEventDeliveryJob.php → packages/outbox/src/DomainEventDeliveryJob.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R087 | `modules/platform/Platform/src/Infrastructure/Outbox/InboxDeduplicator.php → packages/outbox/src/InboxDeduplicator.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/Integration/IntegrationClient.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R083 | `modules/platform/Platform/src/Application/Events/EventRegistryReader.php → packages/outbox/src/LocalEventRegistry.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R059 | `modules/platform/Platform/src/Application/Events/PublishDomainEvent.php → packages/outbox/src/OutboxEventBus.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/OutboxReader.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R067 | `modules/platform/Platform/src/Infrastructure/Outbox/OutboxRelay.php → packages/outbox/src/OutboxRelay.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/OutboxServiceProvider.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/OutboxSettings.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R052 | `modules/platform/Platform/src/Infrastructure/Outbox/OutboxWriter.php → packages/outbox/src/OutboxWriter.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R076 | `modules/platform/Platform/src/Infrastructure/Audit/AuditRepository.php → packages/outbox/src/OwnerAuditLog.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/RelayOutboxJob.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/src/Tenancy/OutboxTenantSqlCarrierRule.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/tests-pgsql/OutboxPgsqlTest.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/tests/Fixtures/FxLocalProbe.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/tests/Fixtures/FxRegistry.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/tests/Fixtures/FxThingHappened.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/tests/Fixtures/FxVetoRequested.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| A | `packages/outbox/tests/OutboxUnitTest.php` | ЗАМЕНЕНО | feat-дизайн: carrier_outbox/inbox/audit, Relay, LocalEventBus, DeadLetter, EventCodec/NotDurable (c4d7a78d + B1.2…B5.1) |
| R061 | `packages/runtime/src/Unavailable/UnavailableAuditPort.php → packages/runtime/src/Audit/SchemalessAuditPort.php` | ЗАМЕНЕНО | feat оставил fail-closed Unavailable* bindIf как fallback (BFF); поведение эквивалентно SchemalessAuditPort |
| M | `packages/runtime/src/RuntimeServiceProvider.php` | ЗАМЕНЕНО | feat оставил fail-closed Unavailable* bindIf как fallback (BFF); поведение эквивалентно SchemalessAuditPort |
| D | `packages/runtime/src/Unavailable/UnavailableEventBus.php` | ЗАМЕНЕНО | feat оставил fail-closed Unavailable* bindIf как fallback (BFF); поведение эквивалентно SchemalessAuditPort |
| D | `packages/runtime/src/Unavailable/UnavailableEventRegistry.php` | ЗАМЕНЕНО | feat оставил fail-closed Unavailable* bindIf как fallback (BFF); поведение эквивалентно SchemalessAuditPort |
| M | `packages/runtime/tests/RuntimeTest.php` | ЗАМЕНЕНО | feat оставил fail-closed Unavailable* bindIf как fallback (BFF); поведение эквивалентно SchemalessAuditPort |
| M | `plans/2026.10.08-№2-EDUFY-HYBRID/grok/iteration.md` | ЗАМЕНЕНО | документы B1.1 main (iteration/results/proposals/handoff/status) — история main; feat имеет свои B1.1…B5.1 |
| A | `plans/2026.10.08-№2-EDUFY-HYBRID/grok/results/B1.1.json` | ЗАМЕНЕНО | документы B1.1 main (iteration/results/proposals/handoff/status) — история main; feat имеет свои B1.1…B5.1 |
| A | `plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-B-proposals.md` | ЗАМЕНЕНО | документы B1.1 main (iteration/results/proposals/handoff/status) — история main; feat имеет свои B1.1…B5.1 |
| M | `plans/2026.10.08-№2-EDUFY-HYBRID/handoff.md` | ЗАМЕНЕНО | документы B1.1 main (iteration/results/proposals/handoff/status) — история main; feat имеет свои B1.1…B5.1 |
| M | `plans/2026.10.08-№2-EDUFY-HYBRID/status.json` | ЗАМЕНЕНО | документы B1.1 main (iteration/results/proposals/handoff/status) — история main; feat имеет свои B1.1…B5.1 |
| M | `tests/Integration/Contingent/TransferBoundaryTest.php` | ЗАМЕНЕНО | адаптация к API main |
| M | `tools/bin/db` | ЗАМЕНЕНО | feat: schema integration (catalog/publications, B1.2 lease/fence) |
| M | `tools/bin/new-service` | ПЕРЕНЕСЕНО | генератор не добавлял edufy/outbox + OutboxServiceProvider (на feat `new-service --all --force` выкидывал провайдер у 14 apps) |
| M | `tools/bin/test` | ЗАМЕНЕНО | package outbox suite нет на feat; доказательство — outbox-transport.sh (теперь в CI) |
| M | `tools/bin/workspace` | ЗАМЕНЕНО | feat: TECHNICAL_SCHEMAS в tools/bin/db, workspace check зелёный |
| M | `tools/deptrac/baseline.yaml` | ЗАМЕНЕНО | PublishDomainEvent→OutboxWriter остаётся на feat (Platform-outbox); сжатие — P14 |
| M | `tools/tests/ci-negatives.sh` | ЗАМЕНЕНО | feat-вариант ci-negatives/db-clean-install |
| M | `tools/tests/db-clean-install.sh` | ЗАМЕНЕНО | feat-вариант ci-negatives/db-clean-install |
| A | `tools/tests/static-arch/TableOwnershipTest.php` | ЗАМЕНЕНО | на feat свой TableOwnershipTest + baseline |
| A | `tools/tests/transport-flow.php` | ЗАМЕНЕНО | feat: tools/tests/outbox-transport.{sh,php} |

## 4. B1.1 follow-up main (78cf0f19)

| Статус | Путь | Решение | Причина |
|---|---|---|---|
| M | `modules/content/ContentStudio/composer.json` | УЖЕ НА FEAT | `edufy/outbox` в require |
| M | `apps/content/composer.lock` | УЖЕ НА FEAT | lock feat содержит edufy/outbox |
| M | `packages/runtime/tests/RuntimeTest.php` | УЖЕ НА FEAT | порядок импортов уже Pint-чистый |
| M | `tools/bin/isolation` | ПЕРЕНЕСЕНО | удаление самоссылки `<work>/vendor` от Testbench (ELOOP при upload artifact) |
| M | `handoff.md` | ЗАМЕНЕНО | история main |

## 5. Перенесено в коммите `fix(hybrid): port main B1.1 fixes`

1. `tools/bin/isolation` — снимает vendor-symlink в каталоге отчёта (защитно; на feat ELOOP не воспроизводился).
2. `tools/bin/new-service` — `edufy/outbox` + `OutboxServiceProvider` для owner-сервисов со схемой
   (проверено: `--all --force` во временной копии больше не выкидывает провайдер; остальной дрейф — P13).
3. `.github/workflows/tests.yml` — шаг «B1.1 transport proof» (`tools/tests/outbox-transport.sh`) в job DB clean
   install; локально exit 0: 8 PASS + after-commit job (`worker_exit=0 jobs_left=0`).
4. Moderation `2026_09_21_150080` — удалена проба чужой таблицы `crs_courses`.

## 6. Merge

`git merge -s ours mirror/main`: дерево feat не меняется; main становится предком feat, история main
сохраняется (восстановление удалённых файлов из `cec7b5ea`/`85e63cec` работает).

## Вопросы владельцу

1. P12 — ContentStudio EventOutboxReader: свой outbox (как main) или контракт Platform? (wave-C-proposals, decisions_needed 5)
2. Висячие ссылки на `plans/2026.08.06-EDUFY-BUILD/findings/legal-rag-2026-08.md` в docs/03_Dev (юр-слой):
   оставить пометку или вернуть документ в `docs/` из `85e63cec:plans/archive/2026.08.06-EDUFY-BUILD/findings/`?

Решение владельца 2026-10-11 по вопросу 2: документ восстановлен в `docs/03_Dev/legal/legal-rag-2026-08.md`, 10 ссылок в docs/03_Dev переведены на него.
