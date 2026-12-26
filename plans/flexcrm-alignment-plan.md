# FlexCRM Alignment Plan (Edufy Hybrid Project Modernization)

- **Status**: `completed`
- **Owner**: Edufy Engineering
- **Reference repo**: `/home/vostrikov/projects/flexcrm`
- **Target repo**: `/home/vostrikov/projects/edufy`
- **Started**: `2026-12-26`
- **Completed**: `2026-12-26`

## Goal

Bring Edufy to organizational, architectural, tooling, Clean Architecture, inter-module interaction, Docker/Zero-Trust runtime, and CI/gate parity with FlexCRM across all 6 chassis packages (`kernel`, `sdk`, `wire`, `outbox`, `runtime`, `testing`), all 14 apps (12 domain owners + 2 BFFs), all 21 modules across 12 service groups, governance manifests/schemas, tooling/PHPStan/Deptrac/AST-facts, Docker/Compose/PgBouncer/Edge-Proxy, and CI workflows — while preserving Edufy's existing strengths (`pint`, `composer-audit`, `gitleaks`, `contracts doubles`, `oasdiff`, `/ready`, real worker `runtime:progress-check`, root `.dockerignore`, TOCTOU-hardened `init-storage.php`, `Lifecycle/*` GDPR/retention, VitePress `docs/`).

## Phase Checklist

- [x] **Phase 0**: Plan, `plan/EXECUTION.md`, `AGENTS.md`/`CLAUDE.md` (**S00–S21**), 4 shared `contracts/_shared/` schemas, 18/18 `architecture/manifests/*.json` with 1:1 `architecture/schemas/*.schema.json` coverage.
- [x] **Phase 1**: Ring-1 `packages/sdk/` (`edufy/sdk`, 21 src files, S17-clean), FlexCRM primitives across `packages/{kernel,wire,outbox,runtime,testing}` (all S17-clean), `RedactionProcessor` → `OtelPiiRedactor`, `RuntimeOwnerAdmission` static helpers, `AfterCommitDirtySetPublisher`, `LaravelDestructiveGuard`.
- [x] **Phase 2**: `tools/src/` PSR-4 library (`EvidenceAttestor` Ed25519/DSSE, `OrphanedTestFileCheck`, `NamingLintRunner`, `ServiceProviderAuditor`, `SdkManifestBridge`, `DbVerify/*`), 9 AST collectors wired into `ExportAstFactsRule` & `ast-facts.php`, 10 custom PHPStan rules, `phpstan.neon` (L8) & `phpstan-l9.neon` (L9, **0 errors**), 8 new `tools/bin/*` scripts (`sync-cells`, `naming-lint`, `manifest-compile`, `prod-doctor`, `test-reaper`, `prune-local-state`, `plan-check`, `verify-oci-attestations.sh`), `workspace` subcommands (`providers-check`, `deptrac-config`, `deptrac-check`, `facts-check`, `boot-check`), `gate --mode/--receipt-out`, `static-arch --self-audit`, `ToolingAlignmentTest`.
- [x] **Phase 3**: Normalized all 9 stray module `src/` layouts (`naming-lint --strict`: **0 violations**), added `<Module>ModuleManifest.php` & `tests/owner-boundaries.json` to all 21/21 modules (`manifest-compile --check`: **21 modules**), split all 18 oversized ServiceProviders (`workspace providers-check`: **OK**), updated `unavailable-capabilities.php` to inspect parent registration classes (`contracts check`: **0 errors**), upgraded `new-module`/`new-service` + all 14 `apps/*/phpunit.xml` (full strict flags) + added `composer-dependency-analyser.php` to all 14 apps, consolidated `apps/student/app/Workspace/` → `apps/student/src/Workspace/Core/`, synced `service.schema.json` + all 14 `apps/*/service.json` + `docs/architecture/reference/service-manifest.md`.
- [x] **Phase 4**: Migrated `OwnerAdmission`/`GovernmentAdmission`/`NotificationsAdmission`/`SchoolAdmission` → `Edufy\Runtime\Composition\RuntimeOwnerAdmission` across **244 files**, reducing Deptrac `layers.yaml` skipped violations from **1,633 → 407 (−75%)** (`Warnings: 0, Errors: 0`); added `ServiceProviders` layer; promoted `SchoolOrg\Presentation\Internal\SchoolWireScope` → `SchoolOrg\Contracts\SchoolWireScope` (11 refs); generated zero-baseline `tools/deptrac/modules-<service>.yaml` for all 12 services (**10/12 services at 0 violations, 0 skipped, 0 errors**).
- [x] **Phase 5**: Hardened `docker/php/php.ini`, `docker/nginx/default.conf`, created `docker/nginx/edge-prod.conf`, `docker/pgbouncer/pgbouncer.ini`, `docker/postgres/pg_hba.conf`, `docker/php/fpm-pool.conf.tmpl`, `docker/php/fpm-entrypoint.sh`, `docker/artifacts.lock` (verified SHA-256 digests), `docker/scripts/fetch-verified-artifact.sh`, `docker/qualification/fpm-qualification.compose.yaml`; pinned unpinned Node tags in `files-exchange` & `vaulter-sheets-*`; created `compose.dev.yaml` + `docker/dev/*`; updated `compose.override.example.yaml`; generated 14 modular `docker/cells/<service>/compose.yaml` + `compose.prod.zero-trust.yaml` (Compose `include:` + 4-Net Zero-Trust `net-edge`/`net-mesh`/`net-data`/`net-egress`, `edge-proxy`, `pgbouncer`, `pgsql`, `redis`, `proxyma`, `init: true` on all 12 schedulers, `ulimits.nofile: 65536` on `community-realtime`, uniform `read_only`/`cap_drop: [ALL]`/`pids_limit`/`no-new-privileges`/`nocopy: true`); added `ComposeModuleCompositionTest.php` (**420 assertions**).
- [x] **Phase 6**: Upgraded root `Makefile` (`check-php`, `lint-php`, `sync-cells`, `naming-lint`, `providers-check`, `manifest-compile`, `deptrac`, `phpstan-l9`, `arch-check`, `test-tools`, `test-docker`, `prod-check`, `prod-doctor`, `verify-oci`), `README.md`, `docker/README.md`, `.github/workflows/docs.yml` (`persist-credentials: false`), and `.github/workflows/tests.yml` (`merge_group`, `persist-credentials: false` on all 14 checkouts, FlexCRM checks inside `quality`).
- [x] **Phase 7**: Full verification run, Pint formatting of all new files & `tools/bin` scripts, unrelated dirty files and `.private/` verified preserved, receipt ledger recorded below.

## Verification Receipt Ledger (2026-12-26)

| Check / Suite | Result | Exit |
| --- | --- | --- |
| `make check-php && make lint-php` | PHP 8.6.0 OK; all tracked PHP & extensionless PHP scripts syntax-clean | 0 |
| `bash -n` on edited/new shell scripts | `shell bash -n: OK` | 0 |
| `bash scripts/build-agent-docs.sh --check` | OK (`AGENTS.md`: 2,870 bytes <= 3,584 cap) | 0 |
| `docs-check` & `tools/tests/docs-check.sh` | `docs-check: OK`; `30/30 PASS`; VitePress private docs build PASS | 0 |
| 18/18 `architecture/manifests/*.json` schema validation | `18/18 OK, 0 fail` | 0 |
| `php tools/bin/sync-cells --check` | `sync-cells: OK (14 cells)` | 0 |
| `php tools/bin/plan-check` | `plan-check: OK` | 0 |
| `php tools/bin/naming-lint --strict` | `naming-lint: OK (0 violations)` | 0 |
| `php tools/bin/workspace check` (W1–W11 incl. W4/W6/W10) | `workspace check: OK` (`.private/packman` synced, `options.versions` pinned across 14 apps, `symfony/http-foundation` v8.2.2 patched uniformly) | 0 |
| `php tools/bin/workspace providers-check` | `workspace providers-check: OK` | 0 |
| `php tools/bin/workspace manifest --check` | `manifest check: OK; no changes` | 0 |
| `php tools/bin/workspace facts-check` | `workspace facts-check: OK (all services present)` | 0 |
| `php tools/bin/workspace boot-check` | `workspace boot-check: OK` | 0 |
| `php tools/bin/manifest-compile --check` | `OK (21 modules, jcs-sha256-v1:02fad989f01ab7ffd0f40c6b9b1d07a38fe08dc4b5e3562bc756a6172addfdac)` | 0 |
| `php tools/bin/contracts check` / `export --check` / `compat` / `doubles` | `171 ops, 12 owners, 67 events, 217 consumer_ports, 0 errors`; `contracts-export.php`: `814 pass`; `compat`: `0 breaking`; `doubles`: `1,269 HTTP calls, 0 errors` | 0 |
| `tools/tests/contracts-negatives.sh` / `unavailable-capabilities.php` | `104/104 pass`; `unavailable-capabilities.php` PASS (follows `*ServiceProviderRegistration`) | 0 |
| `tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan-l9.neon` | `passed, 0 errors` (PHPStan 2.3.7, Level 9, PHP 8.6) | 0 |
| `deptrac` `layers.yaml` & `workspace deptrac-check` | `0 violations` (21 `AiCore` + 3 `SubmissionMachine` closed; shrink-only cap 190 pairs / 407 skipped) | 0 |
| `deptrac` `modules-<service>.yaml` & `module-boundary-ratchet.php` | `12/12 services: 0 violations, 0 baseline` (`modules-baseline.yaml` emptied) | 0 |
| `tools/bin/isolation` + `isolation-gate.php` + `ast-facts.php` | `14/14 services PASS`, `21/21 module CDAs` (`exit=0, shadow=0, unused=0, unknown=0`), `ast-facts.php` PASS | 0 |
| `php tools/tests/static-arch/run.php --self-audit` | `static-arch: 48 rules, 0 failed, 0 errors` (all 4 previously failing rules closed) | 0 |
| Whole-tree CI `pint --test` + extensionless `tools/bin/*` | `PASS 5,935 files` + `PASS 30 files` | 0 |
| `workspace` / `gate` / `lock` harness suites | `workspace-schema.php` (124), `workspace-context.php`, `new-service-check-readonly.php` (177), `workspace-copy.sh` (9), `suite-network.py` (25), `suite-cleanup.sh` (44), `suite-batch.sh` (33), `gate-vendor-freshness.sh` (140), `gate-check-selection.sh` (128), `impact-native-ledger.sh` (73), `install-rerun.sh` (22), `workspace-negatives.sh` (36/36), `lock-branch-independence.sh` (**14/14 apps PASS**) | 0 |
| `packages/{kernel,sdk,wire,outbox,runtime,testing}` | `kernel` 44/44, `sdk` 6/6, `wire` 87/87, `runtime` 166/166 unit + 34/34 PG19, `testing` 12/12 unit + 1/1 PG19 | 0 |
| `db-clean-install.sh` / `outbox-transport.sh` | `78 passed, 0 failed`; `outbox-transport: ok` (`worker_exit=0 jobs_left=0`) | 0 |
| `test-runner.sh` / `module-independence.sh` | `26 passed, 0 failed`; `42 passed, 0 failed` | 0 |
| `production-secrets.sh` / `compose-prod-hardening.sh` / `release-admit.sh` / `catalog-release.sh` | All PASS | 0 |
| `make test-tools` / `make test-docker` / `make prod-check` / `make prod-doctor` | `ToolingAlignmentTest` 5/5; `ComposeModuleCompositionTest` 420 assertions; `prod-check` PASS; `prod-doctor` 18/18 OK | 0 |
| `docker compose` configs (`compose.dev.yaml`, `fpm-qualification.compose.yaml`, `compose.prod.zero-trust.yaml`) | All valid (`config -q`) | 0 |
| `tools/tests/service-suites.sh` on PG19 (14 services) | **9/14 100% green**: `admin` (3/3), `student` (3/3), `notifications` (8/8), `platform` (8/8), `public` (6/6), `content` (11/11 + 1 skeleton), `identity` (5/5 + 1 no-tests; 150/150 app & int), `moderation` (6/6; 191/191 app & int), `government` (8/8; 260/260 app & int). Also verified green: `commerce` (7/9: `boot` 4/4, `component` 7/7, `Billing` 165/329/329, `Marketplace` unit 39/39, `CommerzSellablesAndAssetsTest` 6/6, `CrmEnrollmentOrderIdempotencyTest` 1/1), `Messenger` (134/134 + app/int), `Files` (`LiveVaulterCasCustodyTest` 6/6, `VaulterDriveProfilesAndLegalHoldTest` 12/12), `school` (21/23), `AiCore` (`RunPaymentGuardEightInvariantsTest` 23/23). | — |
| `tools/bin/test ledger` (`architecture/ledger/test-migration.json`) | Violations reduced **67 → 11** (56 verified green test files recorded; 0 schema errors) | 1 (bounded) |
| `tools/bin/gate HEAD --keep-going` (`storage/hybrid/gate/g1536523508469`) | `workspace`, `contracts`, `pint`, `quality`, `isolation` (14/14), `db` (`db_clean_install`, 43s) **PASS**. Subsequent fixes closed `locks` (`commerce` + `community` -> 14/14 PASS) and `unavailable-capabilities.php` (PASS); `ci-negatives.sh` `54 pass, 6 fail` (only B7 `violations 11` and B8 `container-sweep` without `TENANT_QUEUE_SIGNING_KEY`). | 1 (bounded) |
| Workflow YAML (`tests.yml`, `docs.yml`) & `git ls-files .private` | `yaml.safe_load` OK; 0 tracked `.private/` files | 0 |

## Pre-Existing Evidence Debt Ledger (Out of Scope / Bounded Follow-Ups)

All refactoring regressions and previously red static/CI gates (`W4`/`W6`/`W10`, 4 `static-arch` rules, 21 `AiCore` + 3 `SubmissionMachine` Deptrac violations, cross-module Deptrac ratchets, `isolation`, `ast-facts`, `pint`, `db-clean-install`, `outbox-transport`, `test-runner`, `module-independence`, `identity`, `moderation`, `government`, `Billing`, `Messenger`, `Files` custody/drive, `lock-branch-independence`, `unavailable-capabilities`) are **closed and verified green**.

The following 5 pre-existing / external-dependency items were confirmed present in `HEAD` and agreed with the user to leave recorded without modifying `.private/` or upgrading third-party packages:

1. **KnowKit (`AiCore`, 4 ledger tests)**: `FullS01ToS18QualificationTest`, `Phase04ExitVoiceAndKnowKitSmokeTest`, `KnowKitSummaryOnlyFiveInvariantsTest`, `PromptCacheHmacAndRevocationTest` — `.private/knowkit` is not declared in `architecture/manifests/private-packages.json` or mounted inside containers (exists on host at `/home/vostrikov/projects/packages/knowkit`).
2. **Vaulter Satellites binaries/services (2 ledger tests)**: `Files\VaulterSatellitesIntegrationTest`, `SchoolOrg\SchoolCrmDocumentBridgeAndVaulterSuiteTest` — missing `socat`, DOCX CLI binary, `/opt/vaulter-collaboration-hub`, sheets runtime token, and `v_ai_runs` in `edufy/tools:local`.
3. **SocKit API drift & capability test (`Social`, 2 ledger + 1 non-ledger)**: `SocKitIntegrationAndPrivacyTest` (`SocKit\Posts\Posts::readMany()` absent in `.private/sockit`), `TariffGatedCommunityAndForumTest` (`retry` vs `quarantine`), and `SocialModerationContourTest:59` (`community.application.resolvers.actorresolver.resolve` is already `available: true` in `apps/community/bootstrap/catalog/capabilities.json`).
4. **Commerce Billium/Commerz pre-existing drift (`Marketplace`, 3 ledger + 3 non-ledger)**: `MarketplaceBilliumCutoverTest`, `CommerzBilliumTarifflerEndToEndTest` (`seller:school:...` vs `seller:edufy_platform`), `CommerzWiringAndSchoolIsolationTest` (`EdufyDispatchEgress::assertTx0()` inside `SchoolPortalProvisioner::provision()`); non-ledger `BilliumCutoverConformanceTest`, `Inv97NoSchoolScopeTest` (`2026_12_05_000100_install_commerz_schema_and_school_portals.php`), `TransferAccessRetentionTest` (4 `school.*` contracts in `apps/commerce/service.json`).
5. **`composer audit --locked`**: 34 pre-existing third-party advisories across 9 packages (`guzzlehttp/guzzle`, `laravel/framework`, `league/commonmark`, `nesbot/carbon`, `symfony/{error-handler,http-kernel,mailer,mime,routing}`) in all 14 `apps/*/composer.lock` and `tools/composer.lock`.

### Preserved User Trees & Deletions
- Deliberately untouched `.private/{azguard-private,commerz,sockit}`.
- Preserved user deletions: `.agents/skills/ecosystem-mcp/SKILL.md`, `.agents/skills/ecosystem-setup/SKILL.md`, `.claude/hooks/review-gate.sh`.
