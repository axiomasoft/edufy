# A2.5 — изоляция school, government, academy, learning, content, community, public, admin; закрытие A2
iteration: A2.5  base: d276c8dd63f8eebd7e8fd14eea7348e3031cfa02  head: (commit A2.5, см. status.json iterations["A2.5"] / git log)  status: ready_for_review
previous: A2.4 ready_for_review, head d276c8dd63f8eebd7e8fd14eea7348e3031cfa02 (поле head исправлено в status.json и results/A2.4.json).
review point: **gate A2.5 отложен** — по указанию владельца (Дмитрий, 2026-10-09) review A2.5 выполняется в его общем review волны A
  после A5.2; A3.1+ идут при A2.5 = ready_for_review. Это явное **отступление (DEVIATION)** от правила «A3.1 зависит от принятого A2.5»
  (01-A.md), санкционированное владельцем.
changed paths:
  modules/{school,government,academy,learning,content,community,public}/**: Application/Ports/<Owner>/*, Infrastructure/Unavailable/*,
    провайдеры (registerUnavailableAdapters, App\Runtime → ServiceCatalog), миграции (чужие классы → имена таблиц), factories (Str::uuid7),
    composer.json (edufy/runtime, ext-*, factories в autoload, без чужих модулей/chatom);
  school: Analytics\Contracts\GovernmentSchoolFacts (+ adapter), SchoolOrg school:onboard; government: Contracts TerritoryReader/Selection,
    AzGuard 0.5 интеграция удалена (fail-closed, B2.1); community: Chatom-адаптер удалён, ChatomMessengerDriver fail-closed (C5.2);
  identity: identity:first-admin; tools/bin/install, tools/tests/{install-rerun.sh,isolation-gate.php}, tools/bin/{isolation,image};
  packages/runtime (кеш маршрутов), packages/contracts удалён; tests/System/Fixtures (3 demo seeders);
  apps/{school,government,academy,learning,content,community,public,admin}/{composer.json,composer.lock,bootstrap/providers.php};
  .github/workflows/tests.yml (isolation gate блокирующий, install-rerun, legacy root job удалён); docker/{Makefile,README.md};
  **legacy удалён:** app/, bootstrap/, config/, routes/, public/, artisan, composer.json/lock, scripts/hybrid, architecture/{composition,authority},
    manifests activation|artifacts|launches|composition|registrations, docker/{build-application.py,application-sources.json,
    tests/owner-artifact-contract.py,tests/application-image-contract.sh,php/Dockerfile.cli-authority,php/build-extensions-native.sh},
    plans/…/artifacts/A2, grok/retained-inputs.json, modules/files/Files/tests/a2-composition.php;
  architecture/ledger/{hybrid-progress.json (runtime_links.a2_5), test-migration.json (a2_5)}; grok/{iteration.md,results/A2.5*.json}; status.json; handoff.md
ledger: runtime_links.a2_5 — pending:A2.5 = 0 (132 owner-default dispositions); pending:B2.1 166, A3.1 139, C4.2 82, C1.1 81, B4.2 74,
  C1.2 64, B3.1 61, B2.2 42, B4.1 39, C4.1 25, C5.2 22, C5.1 19, kernel 9, C3.1 7, C6.1 6, C4.3 5, C2.1 4, A5.1 3, B1.1/B5.1/C3.2 по 2.
  test-migration: cross_cutting pending:A2.5 → 17 obsolete, CleanInstall replaced_by, остальные pending:A4.1; a2-composition removed; 0 orphans.
checks (TEST_RUN_ID a25_543602; tools PHP 8.5.8 / Composer 2.10.2):
| команда | exit | counts |
|---|---|---|
| tools/bin/isolation ×15 + isolation-gate.php | 0 | unknown_class_refs 0, other 0, cda 0 (admin без модулей); негатив gate → exit 1 |
| refs.php ×8 | 0 | 0 чужих классов |
| phpunit Boot ×8 (после pint) | 0 | 8/8 OK |
| workspace check / manifest --check / negatives (после удаления legacy) | 0/0/0 | OK / no changes / 14 pass |
| install-rerun.sh | 0 | 18/18; мутация ловится (2 fail) |
| image build + inventory ×15 | 0 | 15/15, 75–81 пакетов, 0 violations |
| роли из образов ×15 (nginx+php-fpm /up, worker --once, schedule:list, list) | 0 (community 1) | **55/56**; /up 200 15/15; boot SQL 0; start→up 6.2–7.2 s |
| cached roles в tools-контейнере ×8 | 0 (community 1) | 27/28 |
| registration snapshot+compare ×8 | 0 | все отличия объяснены (results/A2.5.json) |
not_run: GitHub Actions; module tests в app context (DB-тесты требуют owner migrations, A3.1); FirstAdmin/OnboardSchool command tests
  (pending:A3.1); повтор isolation после удаления legacy (пути apps/modules не менялись, кроме строки в ScaffoldModule); роль realtime.
blocked: community/realtime — нет realtime-сервера (Chatom pending:C5.2, Reverb не установлен) → 55/56.
decisions_needed: A2.5-1…7 (results/A2.5.json): Chatom до C5.2; root compose/Makefile; root tests/**и конфиги; contracts.json; пустые
  seeders psr-4; fail-closed authorization school/government (= A2.4-1); vfs/prune build cache. Плюс открытые A2.4-1…5, A2.3-1…8, A2.1-1…4.
rollback: git revert <A2.5 commit> (возвращает legacy root app и перемещённые файлы); БД не менялась. Локально: rm -rf storage/hybrid/A2.5 apps/*/vendor.
next: A3.1
