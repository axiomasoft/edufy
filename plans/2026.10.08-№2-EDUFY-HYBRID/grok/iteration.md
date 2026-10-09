# A2.2 — модули как пакеты в modules/<service>/<Module>
base: 16d444177e1ecdcf829262bff8ac6f0f1d8ea6f0  head: (commit A2.2, см. status.json iterations["A2.2"])  status: ready_for_review
paths: Modules/** → modules/<service>/<Module>/** (21, git mv; namespaces не менялись); tests/{Feature,Unit}/<M> → modules/<s>/<M>/tests/…
  (namespaces тестов Tests\Feature|Unit\<M> → <M>\Tests\Feature|Unit); 21 modules/<s>/<M>/composer.json (edufy/<kebab>);
  Files\Contracts\AttachmentKind, Notifications\Contracts\NotificationCategory → Contracts/ модулей-владельцев;
  packages/kernel/src/Support/ModulePath.php (+test); root composer.json/lock (legacy harness: path repos packages/*, modules/*/*, require 21 модулей);
  phpunit.xml, phpstan.neon, deptrac.yaml, tests/Pest.php, .github/workflows/tests.yml (pint), scripts/{check-psr4-uniqueness,accept-item}.sh;
  .ai/guidelines/agent-entrypoint.md → AGENTS.md/CLAUDE.md (build-agent-docs.sh; блоки swissknifeman/maind в CLAUDE.md сохранены);
  docs/03_Dev/Test_Strategy.md, docs/05_AI/guidelines/subagents-and-workflows.md, .dockerignore; пути в коде/тестах (138 файлов, 426 замен; 72 __DIR__-выхода);
  architecture/ledger/{hybrid-progress,test-migration}.json
ledger: hybrid-progress: 2 contracts → local (pending:A2.2 = 0); modules: 21 пакет + backlog 193 межсервисных использований модулей
  (pending:A2.4 78 / pending:A2.5 по сервису), 53 root-harness (pending:A2.5), 37 packages/contracts (pending:A5.1).
  test-migration.json (новый): 345 файлов moved (301 *Test.php; verified=false до A4.1), 145 сквозных: pending:A4.1 106 / pending:A2.5 39
  (цель по ссылкам на модули: module / apps/<s>/tests/Component / tests/System; legacy app/Runtime тесты — решение в A2.5).
checks (TEST_RUN_ID=a22-1791538231-20900):
| команда | exit | counts |
|---|---|---|
| composer update 'edufy/*' --no-scripts (root, legacy) | 0 | +21 в lock, 0 изменено/удалено; psr-4 предупреждений 40 (было 39; +1 существующий Contingent тест с namespace Tests\…) |
| autoload smoke (root vendor) | 0 | 1703 классов (src, factories, seeders, Tests) резолвятся в modules/**, 0 ошибок; edufy/kernel|runtime|testing ок |
| composer validate (root) | 0 | 2 старых @dev warning |
| composer validate --strict --no-check-lock ×21 | 0 | 21/21 |
| scripts/check-psr4-uniqueness.sh / негатив (дубль Journal\) | 0 / 1 | 75 префиксов / коллизия найдена |
| php -l изменённых *.php | 0 | 2282 файла, 0 ошибок |
| phpunit packages/kernel | 0 | 13 tests, 37 assertions (ModulePathTest +4) |
| deptrac analyse (modules) vs A2.1 | 1/1 | 35 violations — тот же набор; uncovered 232=232; allowed 6926→6930 (ModulePath) |
| структурное discovery phpunit.xml (HEAD через renames vs сейчас) | 0 | 396=396, 0 missing/extra/смен suite |
| покрытие перенесённых тестов bindings в tests/Pest.php | 0 | 0 непривязанных |
| git grep "Modules/" | — | остатки классифицированы (results/A2.2.json): история/A1 manifests, ScaffoldModule (A2.3), ModuleTestSelection (A2.5), фикстуры формы registry path, regex обоих layout |
not_run: legacy root suite (root не загружается с P0: APP_RUNTIME) — «по файлам = baseline» не сравнимо, вместо него структурное discovery;
  pest --list-tests (в образе нет git, Pest TIA); per-module install/dependency-analyser (A2.3 per-app locks); phpstan/pint по modules; GitHub Actions.
blocked: нет
decisions_needed: A2.1-1…4 (без ответа, перенесены; ModuleTestSelection остаётся в root до A2.5); A2.2-5 modules.json path/module_root
  (A1 canonical) обновить в A2.3; A2.2-6 __DIR__-пути и mirror vs symlink path repos в образах (A2.3); A2.2-7 межсервисный backlog (A2.4/A2.5/A5.1).
rollback: git revert <A2.2 commit>; затем в legacy-контейнере composer update 'edufy/*' --no-scripts (lock вернётся к 3 пакетам edufy)
