# Передача разработки Grok Code — 2026-10-09, редакция 4

Текущая инструкция: [grok/README.md](grok/README.md). Ветка
`feat/edufy-hybrid-2026-10-08`. Реализует Grok, проверяет Codex.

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

### Working repository switched to the mirror (owner, 2026-10-10)

- All Edufy work now happens only on the private mirror **https://github.com/edufier/edufy**, branch `main`, seeded with
  3c9ddbf6 (= axiomasoft feat branch / draft PR #14). axiomasoft/edufy is frozen: local remote renamed to `axiomasoft`,
  its push URL disabled; local branch `main` tracks `mirror/main`. Auth: GITHUB_TOKEN_EDUFIER via a per-command http
  extraheader (never stored).
- A5.2-5 is satisfied by one green Tests run (incl. ci-gate) on mirror `main` — run URL goes to status.json
  `wave_A_review.a5_2_5`.
- **Blocked (external):** the mirror token cannot read runs: 403 with `x-accepted-github-permissions` actions=read
  (actions/runs, workflows), checks=read (check-runs/suites), statuses=read; secrets API needs secrets=read/write. Owner:
  grant the fine-grained PAT Actions: Read, Checks: Read, Commit statuses: Read (and Secrets: Read and write only if a
  secret must be set — the workflow currently needs none: azguard-private is fetched anonymously, CHATOM_TOKEN is unused).
- B1.1 still not started (needs a green Tests run and an explicit owner "go").
- **Checkpoint 2026-10-10 (token updated: actions/runs, jobs, logs readable; actions/permissions still 403):**
  A5.2-5 green run on mirror main: **https://github.com/edufier/edufy/actions/runs/38025715493** (push of 3c9ddbf6, impact full) — 38/38 jobs success:
  impact, workspace, db-clean-install, test-contours, contracts, quality, ci-negatives, isolation ×15, suites ×15, ci-gate
  ("ci-gate: OK (9 blocking jobs)"). Numbers from the job logs: service-suites 108/69/33/6/0, isolation-gate 15/15, sweep
  15/15, ci-negatives 45/0, workspace negatives 18/0, install-rerun 18/0, db matrix 824/824, contracts negatives 20/0,
  wire 13/819, deptrac 0, pint 3177+12 PASS. Second run https://github.com/edufier/edufy/actions/runs/38025728592 (cb38883e, docs only, matrix skipped by impact,
  ci-gate success). No workflow or code fix was needed. Remaining before B1.1: explicit owner "go".

### Removed from tree (2026-10-10, owner request; no history rewrite)

Removed with `git rm` (still in Git history; last commit that has them: **cec7b5ea**). Full path list: `plans/2026.10.08-№2-EDUFY-HYBRID/grok/removed-from-tree-2026-10-10.txt`.
Rule: a file was removed only if no kept tracked file references it (path, directory or bare file name; git grep,
fixed point) and the Grok README does not require it.

| Path | Files | Size | Why |
|---|---|---|---|
| `plans/2026.10.08-№2-EDUFY-HYBRID/execution/**` (all but 27 files) | 218 | 1.56 MB | old A2 LIVE/STOP/lease notes, cheap-model prompts, detail/review drafts — history, not tasks (README §1); unreferenced |
| `.deptrac.cache` | 1 | 2.85 MB | generated cache of the removed legacy root deptrac run |
| `.phpstan-errors.json`, `.phpstan-report.txt` | 2 | 0.13 MB | generated reports of the legacy root PHPStan run (paths `Modules/...` no longer exist) |

Kept (still referenced): the 27 `execution/` files linked from waves/A-foundation.md, contracts.md, status.json,
architecture/manifests/{contracts,kernel}.json; `artifacts/A1/**` (ledger code-links.json, baseline-findings.json);
FOUNDATION `artifacts/**` (38 MB), `plans/archive [removed from tree 2026-10-10]/**/artifacts/**` (44 MB) and `audits/2026-09-19-execution/evidence [removed from tree 2026-10-10]/**`
(all linked from their own plan/audit documents or docs/03_Dev). Dropping those needs an owner decision to retire the
whole historical bundles (documents + evidence) — see decisions_needed in status.json.
The 53.9 MB `plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-controls-correction-recheck/commands/independent-positive-index-decompress/stdout`
was already removed from the tree on 2026-10-09 (c144021b; last commit with it: **1362f225**); it exists only in history,
which is not rewritten, so the GitHub large-file warning on a full push stays.

`.gitignore` now ignores `/plans/2026.10.08-№2-EDUFY-HYBRID/execution/**` (the 27 kept files stay tracked), `/.deptrac.cache`,
`/.phpstan-errors.json`, `/.phpstan-report.txt`.

Restore locally if needed:
```
git restore --source=cec7b5ea --pathspec-from-file=plans/2026.10.08-№2-EDUFY-HYBRID/grok/removed-from-tree-2026-10-10.txt          # everything removed on 2026-10-10
git checkout cec7b5ea -- .deptrac.cache                              # one file
git checkout 1362f225 -- 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-controls-correction-recheck/commands/independent-positive-index-decompress/stdout'
```
(restored files under ignored paths are untracked local copies; do not `git add -f` them.)

After pulling: `git pull --ff-only` deletes the removed files from the working tree. Leftover ignored copies (e.g. from
older checkouts) can be listed and removed with
`git clean -ndX -- 'plans/2026.10.08-№2-EDUFY-HYBRID/execution' 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts' .deptrac.cache .phpstan-errors.json .phpstan-report.txt`
(dry run), then the same with `-fdX`. `-X` touches only ignored files; tracked files are never removed by it.

#### Batch 2 (2026-10-10, owner decision: retire historical bundles)

Owner (Дмитрий, 2026-10-10) approved removing the historical bundles together with the documents that link to them.
Removed with `git rm` — 3202 files, 104.28 MB; last commit that has them: **85e63cec**;
full list: `plans/2026.10.08-№2-EDUFY-HYBRID/grok/removed-from-tree-2026-10-10-b.txt`.

| Path | Files | Size |
|---|---|---|
| `audits/2026-09-19-edufy-audit.md` | 1 | 0.04 MB |
| `audits/2026-09-19-evidence.json` | 1 | 0.02 MB |
| `audits/2026-09-19-execution/**` | 271 | 4.42 MB |
| `audits/2026-09-19-structure-second-pass.md` | 1 | 0.01 MB |
| `plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/**` | 531 | 38.25 MB |
| `plans/2026.09.23-№1-EDUFY-FOUNDATION/ (docs linking into removed paths)` | 91 | 1.38 MB |
| `plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/.gitignore` | 1 | 0.00 MB |
| `plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A1/**` | 335 | 3.39 MB |
| `plans/archive/**` | 1970 | 56.78 MB |

- FOUNDATION plan: `artifacts/**` plus the 91 plan documents (views/knowledge/bundles/decisions/phases) that linked into
  removed paths and are not referenced from live files. Kept (still referenced by `plans/ACTIVE.md`,
  `architecture/manifests/foundation-crosswalk.json`, `docs/03_Dev`, hybrid `foundation-reconciliation.md`): plan.json,
  phases P2.4/P5.5/P5.7–P5.10/P7.2 and the remaining plan files; their links into removed paths are marked
  `[removed from tree 2026-10-10]`.
- audits: the whole `2026-09-19-execution/**` bundle and the 2026-09-19 audit documents that link into it
  (`2026-09-19-edufy-audit.md`, `2026-09-19-structure-second-pass.md`, `2026-09-19-evidence.json`).
- `artifacts/A1/**`: kept only what the live ledger/baseline needs — `A1/baseline/a1_legacy_20261008g/report.json`
  (architecture/manifests/baseline-findings.json), `A1/links/manual-witnesses.json` (architecture/ledger/code-links.json)
  and the 35 files of run `a1_legacy_20261008g` that report.json cites (37 files, 0.28 MB). Removed: superseded baseline
  runs a–f, the other run-g outputs, catalog/data/program scratch (335 files) — nothing live reads them; the ledger was
  generated from them in A1 and is the source of truth now.
- Dangling links in kept docs (docs/03_Dev design/process docs, Database_Schema, FOUNDATION remaining files, hybrid
  execution notes) were marked `[removed from tree 2026-10-10]`; Markdown links to removed paths became plain text.
- `.gitignore`: `/plans/archive/`, `/audits/2026-09-19-execution/`, `/plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/`
  (hybrid `artifacts/**` was already ignored; the 37 kept A1 files stay tracked).

Restore locally:
```
git restore --source=85e63cec --pathspec-from-file=plans/2026.10.08-№2-EDUFY-HYBRID/grok/removed-from-tree-2026-10-10-b.txt     # all of batch 2
git restore --source=85e63cec -- plans/archive               # one bundle
```
After pulling: `git clean -ndX -- plans/archive audits/2026-09-19-execution plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts'`
(dry run), then `-fdX`.

## Wave B — owner GO (Дмитрий, 2026-10-10)

Explicit owner GO for wave B; historical bundles retired (cleanup commit 7ce656cf, CI run 38033300006 green, 38/38).
Owner guidance: aim for the ideal target (flexible, properly distributed microservices); execute the plan as written and
record every global problem/doubt/deviation in **Global questions & improvement proposals** below and in
[grok/wave-B-proposals.md](grok/wave-B-proposals.md) for the end-of-wave review — no out-of-plan global rework.

## B1.1 — ready_for_review (2026-10-10) — result grok/results/B1.1.json

Done locally (not yet committed): `packages/outbox` (edufy/outbox) with the moved Platform outbox/inbox/relay/dead-letter/
registry/audit + owner-local carriers in every schema; technical schema `integration` (tools/bin/db provision,
transport-catalog/-publish/-backfill/-tombstone, matrix group); kernel EventEnvelopeCodec/Cancellable; runtime Unavailable
stubs removed; new-service + 14 apps require edufy/outbox; TableOwnership rule (baseline 19); contract aicore.task.completed
+ consumes of school/academy; ledger hybrid-progress pending:B1.1 closed. Green so far: db-clean-install 43/0 (C10–C12 new,
transport-flow 27/0, matrix 970/0), package outbox unit 6/6 + pgsql 8/8, workspace check/manifest, static-arch 9/0,
deptrac 0, pint, contracts check 0 errors.

Checkpoint 2026-10-10 ~08:40 UTC: container sweep 15/15 binding=0 (admin first FAILED: NamedStateMachine needs AuditPort and
admin has no schema → runtime binds the named fail-closed `Edufy\Runtime\Audit\SchemalessAuditPort` only when
db.schema is null; RuntimeTest covers both: owner service without outbox → BindingResolutionException, BFF → fail-closed
without running the read callback). Package unit kernel 19/runtime 18/testing 11/outbox 6 green, pgsql runtime 9/testing
1/outbox 8 green. Service suites running (first pass failed only because my disposable cluster still held clean-install
databases — dropped, rerun). Image roles with DB: storage/hybrid/B1.1/image-db-roles.sh (ignored) prepared.
Checkpoint 09:25 UTC: suites 15/15 green (108 suites, 0 failed), ci-negatives 47/0, contracts-negatives 20/0, ledger 0
violations, test-runner 20/0, module-independence 42/0, workspace/manifest/contracts OK. Image roles with DB: school, ai,
commerce, community green (probe oracle fixed: local-only events are delivered without an integration append); the
other 10 services not run — shared box disk at 100% (not Edufy artifacts; I only removed my own PHPStan temp caches under
storage/hybrid/*/isolation). Isolation (PHPStan) left to CI. Owner: STOP after B1.1, B1.2 not started; maximal question list
in grok/wave-B-proposals.md. B1.1 commit 9dc18af4 pushed; CI run 38041230521 failed 4 jobs, root causes fixed in the follow-up commit: (1) pint
`not_operator_with_successor_space` in RuntimeTest; (2) ContentStudio uses `Edufy\Outbox\OutboxReader` without requiring
edufy/outbox (shadow dependency) → require added, apps/content lock updated; (3) Isolation community: artifact upload ELOOP
on `isolation-report/<s>/vendor`, a self-referencing link Orchestra Testbench (Larastan fallback) creates in the work dir →
tools/bin/isolation removes that link after PHPStan; (4) CI gate followed from 1-3.

## Global questions & improvement proposals (wave B)

Full entries (context, why, options, recommendation): [grok/wave-B-proposals.md](grok/wave-B-proposals.md).

Summary (B1.1): P-B1.1-1 subscriptions declared by the producer (move to consumer, B5.1); -2 Platform tenancy allowlist is
a cross-service table catalogue; -3 transport settings via config, not Platform SettingsPort; -4 public has no scheduler
and learning has neither worker nor scheduler (relay backstop missing); -5 no maintenance process role for audit
partitions; -6 31 registry events without contracts (mark local-only); -7 18 platform api links re-assigned to B4.1
(D-B1.1-2) + orphan `platform.event_outbox_reader`; -8 `integration` DDL not versioned; -9 catalog owner hard-coded;
-10 W3 exemption for `integration` is chassis-wide; -11 schema-less BFF and chassis ports (split runtime-core/-data);
-12 no sanctioned ops view of owner outbox/DLQ; -13 content port misnomer; -14 package pgsql single admin user;
-15 image build rebuilds base and moves edufy/base:runtime; -16 shared-box disk/CPU make local gates flaky; -17 outbox
jobs share the business queue. Plus 26 questions for B1.2–D4.1 (retry owner, consumer pump role, cross-database
atomicity, aggregate revision, Identity token model, K1/K2 vs database-per-service, settings snapshot distribution,
typed tenancy key, maintenance role, C-iteration sizes, realtime, private packages in CI, load/partitioning, base pin,
rollback with catalog versions).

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

## Остановка 2026-10-10 (после B1.1)

Владелец остановил работу после B1.1 для review. Новых итераций нет.
- Волна A: принята (r2 + green CI run 38025715493); статусы A2.1…A5.2 и A-review-fix → done/accepted.
- B1.1: 9dc18af4 + 78cf0f19, CI run 38042138894 green 38/38; ready_for_review.
  Хвост: роли из образов с БД не проверены для 10 сервисов (academy, content, files, government,
  identity, learning, moderation, notifications, platform, public) — диск общего компьютера.
- Вопросы для review: grok/wave-B-proposals.md (17 из B1.1 + 26 по B1.2–D4.1).
- Продолжение: grok/CONTINUE.md.
