# Blockers Closure, Latest `axiomasoft/*` Upstreams & Copy/Branch Hygiene Plan

- **Status**: `queued`
- **Owner**: Edufy Engineering
- **Repo**: `/home/vostrikov/projects/edufy`
- **Created**: `2026-12-26`
- **Predecessor**: `plans/flexcrm-alignment-plan.md` (`completed`, Phases 0–7 + CI/gate stabilization)

## Goal

Close all remaining pre-existing and external CI blockers without weakening any assertion, pull and pin the latest `axiomasoft/*` repository HEADs locally (replacing stale pins and syncing all 14 `apps/*/composer.lock` + vendor mirrors + `tools/composer.lock`), audit all local/remote `edufy` copies, branches, worktrees, stashes, and caches so zero tails remain, and keep the entire monorepo strictly Clean-Architecture compliant (`workspace check`, `static-arch` 48/48, Deptrac `layers.yaml` + 12/12 zero-baseline `modules-*.yaml`, PHPStan L9 0 errors, `isolation` 14/14, whole-tree Pint, `tools/bin/test ledger` 0 violations, `tools/bin/gate --full` exit 0, S00–S21).

## Baseline Snapshot (2026-12-26)

- **Git**: single local branch `main`, single remote branch `origin/main` (HEAD before handoff commit: `bf5af6a9c`), single worktree `/home/vostrikov/projects/edufy`, 0 stashes.
- **Host copies/artifacts observed**:
  - Repo: `/home/vostrikov/projects/edufy`
  - Sibling reference: `/home/vostrikov/projects/flexcrm`, `/home/vostrikov/projects/flexcrm-worktrees`
  - Local package checkouts: `/home/vostrikov/projects/packages/` (33 dirs, including `knowkit`, `vaulter-collaboration`, `vaulter-sheets`, `vaulter-editor-pro`, `sockit`, `packman`, `tenant`, `billium`, `commerz`, `tariffler`, `controllm`, `agentools`, `azguard`, `chatom`, `vaulter`, `vaulter-ai`, etc.)
  - Auxiliary dirs/caches to audit (do not delete blindly without checking): `~/.brain/sync/05-projects_01-products_edufy`, `~/.cache/edufy-suite-network-*`, `~/.grok/edufy-c2-watch-*`, `~/.local/state/edufy-master-supervisor`.
- **Green baseline already verified** (see `plans/flexcrm-alignment-plan.md`):
  - **9/14 services 100% green on PG19**: `admin`, `student`, `notifications`, `platform`, `public`, `content`, `identity` (150/150), `moderation` (191/191), `government` (260/260).
  - Additional green suites: `commerce` (`boot` 4/4, `component` 7/7, `Billing` 165/329/329, `Marketplace` unit 39/39, `CommerzSellablesAndAssetsTest` 6/6, `CrmEnrollmentOrderIdempotencyTest` 1/1), `Messenger` (134/134 + app/int), `Files` (`LiveVaulterCasCustodyTest` 6/6, `VaulterDriveProfilesAndLegalHoldTest` 12/12), `school` (21/23), `AiCore` (`RunPaymentGuardEightInvariantsTest` 23/23).
  - All 6 chassis packages (`kernel` 44/44, `sdk` 6/6, `wire` 87/87, `runtime` 166/166 + 34/34 PG19, `testing` 12/12 + 1/1 PG19).
  - `workspace check` (W1–W11), `manifest --check`, `facts-check`, `providers-check`, `boot-check`, `sync-cells --check`, `naming-lint --strict`, `manifest-compile --check` (21 modules), `phpstan-l9` (0 errors), `deptrac layers.yaml` (0 violations, cap 190/407), `deptrac modules-*.yaml` (12/12 zero-baseline), `static-arch --self-audit` (48/48), `isolation` + `isolation-gate` (14/14, 21/21 CDA), `ast-facts.php`, CI `pint --test` (5,935 + 30), `docs-check` + `docs-check.sh` (30/30), `contracts` (`check`/`export`/`compat`/`doubles`/`contracts-negatives.sh` 104/104/`unavailable-capabilities.php`), `lock-branch-independence.sh` (14/14), `workspace-negatives.sh` (36/36), `db-clean-install.sh` (78/78), `outbox-transport.sh`, `test-runner.sh` (26/26), `module-independence.sh` (42/42), `production-secrets.sh`, `compose-prod-hardening.sh`, `release-admit.sh`, `catalog-release.sh`, `make check-php/lint-php/test-tools/test-docker/prod-check/prod-doctor` (18/18).
  - `tools/bin/test ledger`: **67 → 11 violations** (56 verified green test files recorded in `architecture/ledger/test-migration.json`).

## Current `architecture/manifests/private-packages.json` Pins (16 repos)

| ID | Current commit | URL | Track |
| --- | --- | --- | --- |
| `azguard-private` | `fb89b1b3b7c7` | `https://github.com/axiomasoft/azguard.git` | `default_branch` |
| `chatom` | `4476b83760c5` | `https://github.com/axiomasoft/chatom.git` | `default_branch` |
| `agentools-platform` | `d970b02c5703` | `https://github.com/axiomasoft/agentools.git` | `qualified_revision` |
| `vaulter` | `0b065ea0981b` | `https://github.com/axiomasoft/vaulter.git` | `qualified_revision` |
| `vaulter-ai` | `ca5e41a467ab` | `https://github.com/axiomasoft/vaulter-ai.git` | `qualified_revision` |
| `vaulter-collaboration` | `c84f82890335` | `https://github.com/axiomasoft/vaulter-collaboration.git` | `qualified_revision` |
| `vaulter-editor-pro` | `dc273c0b23ed` | `https://github.com/axiomasoft/vaulter-editor-pro.git` | `qualified_revision` |
| `vaulter-sheets` | `c10adbd4898f` | `https://github.com/axiomasoft/vaulter-sheets.git` | `qualified_revision` |
| `packman` | `909b7472e57a` | `https://github.com/axiomasoft/packman.git` | `qualified_revision` |
| `tenant` | `42e887e62265` | `https://github.com/axiomasoft/tenant.git` | `qualified_revision` |
| `billium` | `39cf0ef4ef56` | `https://github.com/axiomasoft/billium.git` | `qualified_revision` |
| `billium-rust` | `75d5c8a7ef3d` | `https://github.com/axiomasoft/billium-rust.git` | `qualified_revision` |
| `controllm` | `763765ce69d4` | `https://github.com/axiomasoft/controllm.git` | `qualified_revision` |
| `tariffler` | `6c8d421f37fd` | `https://github.com/axiomasoft/tariffler.git` | `qualified_revision` |
| `commerz` | `d8bd9409f29a` | `https://github.com/axiomasoft/commerz.git` | `qualified_revision` |
| `sockit` | `8b68b8eddd56` | `https://github.com/axiomasoft/sockit.git` | `qualified_revision` |

Note: `knowkit` is present on host at `/home/vostrikov/projects/packages/knowkit` and **not yet declared** in `architecture/manifests/private-packages.json`.

## Execution Phases

### Phase 1: Copies, Branches, Worktrees & `.private/` Hygiene Audit
- [ ] Run `git fetch --all --prune`, inspect `git branch -a`, `git tag`, `git worktree list`, `git stash list`, and `git status`.
- [ ] Audit all `edufy` directories/caches/logs across `/home/vostrikov` (`~/.cache/edufy-*`, `~/.grok/edufy-*`, `~/.local/state/edufy-*`, stale `storage/hybrid/*`), check whether any unmerged branches or orphan worktrees exist, and confirm clean removal plan before deleting anything outside `storage/hybrid/`.
- [ ] Check `.private/*` dirty status and compare every `.private/<id>` commit against both `architecture/manifests/private-packages.json` and `/home/vostrikov/projects/packages/<name>` (and upstream GitHub `origin`). Do not lose local uncommitted changes in `.private/{azguard-private,commerz,sockit}` without explicit diff review.

### Phase 2: Pull & Pin Latest `axiomasoft/*` Upstreams Locally
- [ ] Update pins in `architecture/manifests/private-packages.json` to the latest verified commits on each `axiomasoft/*` repository default branch (`php tools/bin/fetch-private --bump` / `--check`, honoring S16/S21 and token env vars only).
- [ ] Add `knowkit` (from `axiomasoft/knowkit` / `/home/vostrikov/projects/packages/knowkit`) to `architecture/manifests/private-packages.json` if required by `AiCore`, and fetch cleanly into `.private/`.
- [ ] Regenerate all affected `apps/*/composer.lock`, `packages/*/composer.lock`, `tools/composer.lock`, and vendor mirrors cleanly (`workspace check` W1–W11 OK, `lock-branch-independence.sh` 14/14 OK, `new-service --all --check` OK).
- [ ] Reconcile any breaking upstream API changes inside the **owning module's** adapter/port layer (keeping chassis neutral per S17, zero direct foreign imports, Deptrac zero-baseline clean).

### Phase 3: Close All 11 Ledger + 4 Non-Ledger Blockers (Zero Skips / Zero Weakened Assertions)
- [ ] **KnowKit (`AiCore`, 4 ledger tests)**: `FullS01ToS18QualificationTest`, `Phase04ExitVoiceAndKnowKitSmokeTest`, `KnowKitSummaryOnlyFiveInvariantsTest`, `PromptCacheHmacAndRevocationTest`.
- [ ] **Vaulter Satellites (2 ledger tests)**: `Files\VaulterSatellitesIntegrationTest`, `SchoolOrg\SchoolCrmDocumentBridgeAndVaulterSuiteTest` (provision `socat`, DOCX CLI, collaboration hub / runtime tooling or verified fixtures in `edufy/tools:local` and reconcile `v_ai_runs` schema/test).
- [ ] **SocKit & Social (`Social`, 2 ledger + 1 non-ledger)**: `SocKitIntegrationAndPrivacyTest` (`Posts::readMany()` API drift against latest `axiomasoft/sockit`), `TariffGatedCommunityAndForumTest` (`retry` vs `quarantine`), `SocialModerationContourTest:59` (`actorresolver.resolve` already `available: true` in `capabilities.json`).
- [ ] **Commerce Billium/Commerz (`Marketplace`, 3 ledger + 3 non-ledger)**: `MarketplaceBilliumCutoverTest` (`bil_payments` FK ordering), `CommerzBilliumTarifflerEndToEndTest` (`seller:school:...` vs `seller:edufy_platform` + `PaymentOutcomeUnknown`), `CommerzWiringAndSchoolIsolationTest` (`EdufyDispatchEgress::assertTx0()` inside `SchoolPortalProvisioner::provision()`), `BilliumCutoverConformanceTest`, `Inv97NoSchoolScopeTest` (`2026_12_05_000100_install_commerz_schema_and_school_portals.php`), `TransferAccessRetentionTest` (4 `school.*` contracts in `apps/commerce/service.json`).
- [ ] Record real `runner_results` for all 11 newly green files in `architecture/ledger/test-migration.json` until `php tools/bin/test ledger` reports **`violations 0`**.

### Phase 4: Security Advisories & `ci-negatives.sh` B8
- [ ] Upgrade the 9 third-party packages with 34 `composer audit --locked` advisories (`guzzlehttp/guzzle`, `laravel/framework`, `league/commonmark`, `nesbot/carbon`, `symfony/{error-handler,http-kernel,mailer,mime,routing}`) uniformly across all 14 `apps/*/composer.lock` and `tools/composer.lock`; confirm `composer audit --locked` exits 0 across all 15 targets.
- [ ] Fix `ci-negatives.sh` B8 (`container-sweep` missing `TENANT_QUEUE_SIGNING_KEY` / `APP_KEY` in bare env) so `tools/tests/ci-negatives.sh` exits 0 with **0 failures** (including B7 now at `violations 0`).

### Phase 5: Full Clean-Architecture Verification & Cleanup
- [ ] Re-run `workspace check`, `manifest --check`, `facts-check`, `providers-check`, `manifest-compile --check`, `naming-lint --strict`, `sync-cells --check`, `plan-check`, `docs-check`, `docs-check.sh`, `phpstan-l9`, `deptrac layers.yaml` + `workspace deptrac-check`, `deptrac modules-*.yaml` + `module-boundary-ratchet.php`, `static-arch --self-audit`, `isolation` + `isolation-gate` (14/14, 21/21 CDA), `ast-facts.php`, exact whole-tree `pint --test` + extensionless `tools/bin/*`.
- [ ] Re-run all 14 `service-suites.sh` on disposable PG19 -> **14/14 services 100% green**.
- [ ] Run `tools/bin/gate HEAD --full` -> **exit 0** on every single step.
- [ ] Update this plan with factual receipts, remove all temp Docker/DB resources (`tools/bin/doctor prune`, `tools/bin/test-reaper`, `docker ps -a --filter name=edufy-`), and verify clean `git status`.
