# A3.1 — схемы владельцев: классификация, migrator на сервис, удаление cross-service FK, clean install
iteration: A3.1  base: f280a3ed207e387ae4cabca19a732de5d724166d  head: (commit A3.1, см. status.json iterations["A3.1"] / git log)  status: ready_for_review
previous: A2.5 ready_for_review (gate отложен владельцем до review волны A после A5.2; A3.1 стартовал по санкционированному
  владельцем **DEVIATION** от «A3.1 зависит от принятого A2.5»).
paths:
  packages/runtime/{src/RuntimeServiceProvider.php (search_path = DB_SCHEMA | service.json db.schema; framework-миграции по схеме),
    database/migrations/* (перенесены из root database/migrations: cache, cache_locks, jobs, job_batches, failed_jobs), tests/RuntimeTest.php};
  tools/bin/db (provision/migrate/catalog/verify/digest/reset), tools/tests/db-clean-install.sh, .github/workflows/tests.yml (job db-clean-install),
    docker/compose.tools.yaml (профиль db для pgsql);
  modules/**/database/migrations: cross-service FK → owner id (лог 201 правок: 170 constrained(), 19 foreign()->on(), 11 SQL, 1 K1 trigger),
    чужие side effects в миграциях удалены (SettingsCatalogSync/SettingsPort → B4.1, RegisterModuleCategories → B5.1,
    DataLifecycleRegistry → собственный контекст, ai reverse credit FK → C4.2), 14 AcademyAdmission cross_owner_fk удалены;
  modules/school/Contingent EnrollmentWriteGuard (исключение миграции по суффиксу пути); modules/identity/Identity/composer.json (+ext-posix),
    apps/identity/composer.lock; architecture/manifests/{capabilities.json,data-ownership.json} + apps/*/bootstrap/catalog/*;
  architecture/ledger/{hybrid-progress.json (runtime_links.a3_1), test-migration.json (a3_1)}; grok/{iteration.md,results/A3.1.json}; status.json; handoff.md
ledger: runtime_links.a3_1 — code links pending:A3.1 139 → removed 110, pending:B2.2 (K1, identity users) 29; pending:A3.1 после = 0.
  data links (cross-service, источник — миграция) 460 → removed 339, pending:B2.2 (K1) 121. Доказательство: db-clean-install C2 (V3: 0 cross-schema FK)
  и C5 (migrator без доступа к чужим схемам). test-migration a3_1: FirstAdminCommandTest 3/3 в app context (CI — A4.1);
  OnboardSchoolCommandTest blocked (нет mockery в apps/school require-dev, A4.1).
checks (TEST_RUN_ID a31_1791549355; disposable pgvector/pgvector:pg16, tmpfs; tools PHP 8.5.8):
| команда | exit | counts |
|---|---|---|
| tools/tests/db-clean-install.sh ×2 | 0 | 28/28 оба прогона (C1 provision+14 migrate, C2 verify, C3 school-local FK, C4 reset school → 13 digests неизменны, school воспроизведена, C5 изоляция migrator, C6 4 негатива + чисто) |
| tools/bin/db verify (catalog) | 0 | relations 310, functions 15, triggers 19, FK 215 все локальные (school 134), framework tables 84 (14×6), 0 violations |
| packages/runtime phpunit | 0 | 10 tests, 29 assertions |
| phpunit Boot ×15 | 0 | 15/15 OK |
| tools/bin/isolation ×15 + isolation-gate | 0 | 15/15 (первый прогон identity: cda shadow ext-posix — дефект A2.5, исправлен) |
| workspace check / manifest --check / negatives | 0/0/0 | OK / no changes / 15 pass |
| install-rerun.sh (host) | 0 | 18/18 |
| lock-branch-independence government/admin/identity | 0 | 6/6 PASS |
| php -l + pint (112 PHP + tools/bin/db) | 0 | 0 ошибок |
| FirstAdminCommandTest (apps/identity, guarded DB) | 0 | 3 passed, 14 assertions, 3 warnings (.env отсутствует) |
| OnboardSchoolCommandTest (apps/school, guarded DB) | 2 | 3 errors: Class "Mockery" not found — не засчитано |
not_run: GitHub Actions (новый job db-clean-install удалённо не запускался); image builds (Dockerfile/рантайм образов не менялся);
  полные module test suites (A4.1); перенос данных существующих инсталляций из public в схемы владельцев (dev DB не трогалась); роли/гранты сверх migrator (A3.2).
blocked: OnboardSchoolCommandTest — mockery/mockery отсутствует в apps/school require-dev (A4.1).
decisions_needed: A3.1-1…8 (results/A3.1.json): btree_gist в public; pgvector не ставится; admin без схемы → 14 схем; side effects миграций
  (settings B4.1, категории уведомлений B5.1); потеря CASCADE/SET NULL удалённых FK до событий B/C; SESSION_DRIVER database вне identity;
  миграция данных существующих инсталляций; migrator LOGIN + общий пароль до A3.2. Плюс открытые A2.5-1…7, A2.4-1…5, A2.3-1…8, A2.1-1…4.
rollback: git revert <A3.1 commit>; постоянные БД не затрагивались (все прогоны на tmpfs). Локально: rm -rf storage/hybrid/A3.1 storage/hybrid/module-tests.
next: A3.2
