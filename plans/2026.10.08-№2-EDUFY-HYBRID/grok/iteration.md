# A2.1 — chassis-пакеты edufy/kernel, edufy/runtime, edufy/testing
base: fd98017f7cff2bd68e7bad20e97a39573cdf3406  head: (commit A2.1, см. status.json iterations["A2.1"])  status: ready_for_review
paths: packages/kernel/** (40 классов перенесены `git mv` из packages/kernel/src/Platform/** в packages/kernel/src/<Area>, namespace Edufy\Kernel\<Area>;
  KernelServiceProvider без App\Runtime; composer.json, phpunit.xml, tests); packages/runtime/** (новый); packages/testing/** (новый;
  ModuleTestProcess перенесён из tests/Support); tests/Support/TestResourceGuard.php → тонкий root-adapter; scripts/test-module.php,
  tests/Unit/Testing/ModuleTestSelectionTest.php (FQCN ModuleTestProcess); ссылки на 40 FQCN в Modules/**, app/**, tests/**, config/**,
  database/**, routes/**, bootstrap/**, scripts/*.php (не scripts/hybrid/*.py|json), deptrac.yaml (+collectors), docs/03_Dev/{Database_Schema (Edufy).md,
  design/19_MODULE_MAP.md}; root composer.json/lock (path repos edufy/*, classmap kernel удалён); .gitignore;
  architecture/ledger/hybrid-progress.json (новый); architecture/manifests/private-packages.json, tools/bin/fetch-private,
  tools/tests/fetch-private-negatives.sh, .github/workflows/tests.yml (комментарии) — по указаниям владельца 2026-10-09 (см. ниже)
ledger: hybrid-progress.json: 40 kernel-символов → `kernel` (+path), 2755 code-links (31 символ; 9 символов без ссылок);
  42 символа packages/contracts/* → 40 `pending:A5.1` (межсервисные, 734 links) + 2 `pending:A2.2` (Files\Contracts\AttachmentKind,
  Notifications\Contracts\NotificationCategory — без межсервисных ссылок). code-links.json (A1) не менялся.
  test-migration.json не создан (по 01-A — A2.2/A4.1); в A2.1 тесты не переносились.
checks:
| команда | exit | counts |
|---|---|---|
| php storage/hybrid/A2.1/stale-check.php (token-разбор всех *.php: use/qualified/unqualified → старые 40 FQCN) | 0 | 0 stale |
| textual scan старых FQCN (\\, \\\\, \\\\\\\\) по live-файлам | 0 | 0 файлов; исключены история/legacy: ledger 5510, manifests 562, composition 25, plans 1696, audits 1923, .deptrac.cache 403, .phpstan-* 8, scripts/hybrid 4 |
| php -l по 1035 изменённым/новым *.php | 0 | 0 ошибок |
| composer -d packages/{kernel,runtime,testing} update (tools) | 0/0/0 | — |
| phpunit packages/kernel | 0 | 9 tests, 29 assertions |
| phpunit packages/runtime | 0 | 8 tests, 24 assertions (0 risky) |
| phpunit packages/testing (unit) | 0 | 9 tests, 20 assertions |
| phpunit packages/testing -c phpunit.pgsql.xml (disposable pgsql, БД edufy_a21u36623_test + COMMENT marker) | 0 | 1 test, 3 assertions |
| то же с чужим ownership marker (негатив) | 2 | guard: «…ownership marker не совпадают…» |
| composer-dependency-analyser ×3 | 0/0/0 | No composer issues |
| grep доменных namespaces/Modules в packages/{kernel,runtime,testing} (без vendor) | — | 0 совпадений |
| composer validate (root, legacy) | 0 | только warnings @dev azguard (существовавшие) |
| composer update edufy/kernel edufy/runtime edufy/testing (root, legacy, no-scripts) | 0 | +7 пакетов в lock (edufy/* ×3, testbench-core, sidekick, composer/semver, polyfill-php83), 0 изменённых |
| autoload-smoke в root vendor | 0 | 40/40 новых FQCN грузятся, 0 старых |
| deptrac analyse (Modules) HEAD vs A2.1 | 1/1 | идентично: 35 violations (тот же набор), 232 uncovered, 6926 allowed |
| phpstan level 6 runtime / level 6 testing / level 5 kernel (инфо, без larastan) | 0/1/1 | 0 / 1 (перенесённый ModuleTestProcess) / 6 (перенесённый код: 4 trait.unused, 1 instanceof.alwaysTrue, 1 isset.offset) |
| fetch-private (AZGUARD_TOKEN unset, CHATOM_TOKEN) && --check | 0/0 | azguard fb89b1b3 (anonymous), chatom 8d6b2ac0 |
| fetch-private --bump --only=azguard-private (temp copy, pin de09959e) | 0 | BUMP → fb89b1b3 (main), manifest rewritten |
| FETCH_PRIVATE_ONLINE=1 bash tools/tests/fetch-private-negatives.sh | 0 | 13 pass / 0 fail |
not_run: legacy root suite — root на HEAD не загружается («APP_RUNTIME is required…», как в P0), сравнение «по файлам с P0 baseline» невозможно;
  scripts/hybrid/test-kernel.php и test-registry-provenance.php (legacy, используют witness/admission KernelServiceProvider, удаляются в A2.5) — сломаны намеренно;
  root phpstan/pint по Modules; GitHub Actions (PR/merge запрещены). Legacy root `composer install` с новыми pins невозможен (см. decisions).
blocked: нет
decisions_needed:
  1. ModuleTestSelection не перенесён в packages/testing: зависит от Platform\Application\Registry\ModuleRegistryReader и содержит списки доменных модулей (README §2.3 запрещает домен в chassis). Варианты: (a) оставить в root и удалить в A2.5, (b) переписать как generic-селектор по composer path-пакетам в A2.2.
  2. StateMachineSqlGuard: проверка кадра `=== NamedStateMachine::class` (Platform) заменена на `is_a(frame, StateMachinePort)` + методы writeStatus/writeState (kernel не может ссылаться на модуль). Сейчас единственный реализатор — NamedStateMachine; подтвердить.
  3. Реестры Settings/Attachment/RetentionReader: admission-closure стала опциональной (null = без legacy composition record); подтвердить, что per-service admission не нужна.
  4. Новые pins AzGuard/Chatom (HEAD) несовместимы с legacy root lock и кодом: azguard-context и AzGuard\Context\* удалены (8 файлов edufy), пакеты переименованы (axiomasoft/azguard, axiomasoft/chatom); Chatom отвергает panel config `school_messenger` (shares storage with default) — сервис community адаптирует (aliasOf('default') или собственные таблицы space), identity/school/government/moderation — новый API AzGuard. Где: A2.3 (per-app locks) / B2.x.
rollback: git revert <A2.1 commit>; локально rm -rf packages/*/vendor packages/*/composer.lock; `fetch-private` на superseded pins (manifest.superseded_pins) для legacy baseline
