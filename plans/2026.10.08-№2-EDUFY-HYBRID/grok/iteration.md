# A2.4 — изоляция platform, identity, files, notifications, moderation, ai, commerce
iteration: A2.4  base: 8562b7fc3340deb78ac581aab02242ca1966ea4f  head: (commit A2.4, см. status.json iterations["A2.4"] / git log)  status: ready_for_review
previous: A2.3 — **accepted** владельцем (Дмитрий (owner), 2026-10-09, «A2.3 принимаю, продолжай с A2.4»), head 8562b7fc…, status done;
  записано в status.json/handoff.md этим коммитом. Решения A2.1-1…4 и A2.3-1…8 остаются открытыми.
review point: не gate; изоляция 0 чужих классов в 7 сервисах, все роли стартуют, различия регистраций объяснены, образы проходят inventory.
changed paths:
  modules/{platform,identity,files,notifications,moderation,ai,commerce}/**: Application/Ports/<Owner>/* (локальные копии + узкие порты),
    Infrastructure/Unavailable/<Owner><Capability> (CapabilityUnavailable до SQL/IO, pending:<B/C>), провайдеры (только свой surface,
    registerUnavailableAdapters()), factories на ID, миграции без чужих классов, composer.json (edufy/runtime, ext-*)
  identity: AuthorizationEngine (fail-closed, pending:B2.1), удалены интеграционные файлы AzGuard 0.5; ai: config aicore.api_capabilities;
  commerce: Billing\Domain\LegacyMorphTypes; moderation: без axiomasoft/azguard
  apps/{platform,identity,files,notifications,moderation,ai,commerce}/{composer.json,composer.lock (mirror),bootstrap/providers.php};
  apps/*/bootstrap/catalog/*.json (ServiceCatalog slices); packages/runtime (ServiceCatalog, CapabilityUnavailable, PrincipalResolver binding)
  tools/bin/isolation (cda: self-package shadow ignored), tools/tests/module-tests-in-app.sh (MODULE_TESTS_EXCLUDE),
  tools/tests/workspace-negatives.sh (copy list: capabilities/data-ownership/catalogs)
  architecture/ledger/{hybrid-progress.json (runtime_links.a2_4), test-migration.json (a2_4_app_context)},
  architecture/composition/runtime-di-bindings.json (a2_4_disposition); grok/{iteration.md,results/A2.4.json}; status.json; handoff.md
ledger: runtime_links.a2_4 = 708 ссылок → pending:B2.1 142, pending:B4.2 106, removed 103, local 61, pending:C4.2 59, event 54,
  pending:A3.1 43, pending:C4.1 38, pending:B4.1 30, pending:C1.1 29, kernel 27, pending:C5.1 6, pending:B2.2 4, pending:C3.1 4, pending:C5.2 2;
  pending:A2.4 = 0. DI recipes 18: 14 framework default, 3 removed (App\Runtime), 1 explicit binding (PrincipalResolver).
  test-migration: per-file a2_4_app_context — blocked (чужие фикстуры/классы, исключены) 118, failed 25 файлов, passed 1 файл.
checks (TEST_RUN_ID a24_540351_<s>; tools container PHP 8.5.8 / Composer 2.10.2):
| команда | exit | counts |
|---|---|---|
| composer update (mirror) identity/moderation/ai/commerce | 0 | только edufy/* + dev faker/mockery; moderation без azguard |
| tools/bin/workspace check / manifest --check | 0 / 0 | W1–W8 OK / no changes |
| workspace-negatives.sh host / COMPOSER_NEGATIVE=1 | 0 / 0 | 14/14, 15/15 (copy list исправлен) |
| fetch-private --check (host) | 0 | pins fb89b1b3, 8d6b2ac0 |
| tools/bin/isolation ×7 | 0 | phpstan 0 errors / 0 unknown refs; cda exit 0 (8 модулей); негатив: найдено 1+2 |
| phpunit Boot ×7 | 0 | 7/7 OK |
| роли ×7: about, route/event/schedule:list, list, /up, queue:work --once, scheduler, console | 0 | 7/7, /up 200 |
| сравнение регистраций ×7 | — | всё present, кроме no_routes_file (legacy no-op) и commerce 2× in-process observer (объяснено) |
| module-tests-in-app ×7 | 2/1 | тесты падают честно: <svc>.migrations.execute (A3), чужие таблицы, root paths; ничего не засчитано |
| image build --boot-probe=strict + inventory ×7 | 0 | package:discover ok; 76–79 пакетов, 0 violations |
| php -l / pint (новые файлы) | 0 | 420 / 198 файлов |
not_run: GitHub Actions; исключённые тесты (blocked, A4.1); DB-тесты (миграции недоступны до A3); запуск ролей из образов; A2.5-сервисы;
  pint по изменённым legacy-файлам.
blocked: нет
decisions_needed: A2.4-1 AzGuard 0.6 fail-closed до B2.1 vs pin 0.5; A2.4-2 размещение FSM (NamedStateMachine → packages/runtime?);
  A2.4-3 миграции, зовущие чужие capability (SettingsCatalogSync, DataLifecycleRegistry); A2.4-4 legacy morph-значения;
  A2.4-5 тесты с чужими фикстурами (A4.1 переписать vs tests/System); плюс открытые A2.1-1…4, A2.3-1…8.
rollback: по сервису — revert хунков modules/<s>/, apps/<s>/ и записей ledger; Unavailable-адаптеры не удалять без замены.
  Целиком: git revert <A2.4 commit>. БД не менялась. Локально: rm -rf apps/*/vendor storage/hybrid/A2.4 storage/hybrid/module-tests.
next: A2.5
