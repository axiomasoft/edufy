# Blockers Closure, Latest `axiomasoft/*` Upstreams & Copy/Branch Hygiene Plan

- **Status**: `completed`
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
- [x] Run `git fetch --all --prune`, inspect `git branch -a`, `git tag`, `git worktree list`, `git stash list`, and `git status`.
- [x] Audit all `edufy` directories/caches/logs across `/home/vostrikov` (`~/.cache/edufy-*`, `~/.grok/edufy-*`, `~/.local/state/edufy-*`, stale `storage/hybrid/*`), check whether any unmerged branches or orphan worktrees exist, and confirm clean removal plan before deleting anything outside `storage/hybrid/`.
- [x] Check `.private/*` dirty status and compare every `.private/<id>` commit against both `architecture/manifests/private-packages.json` and `/home/vostrikov/projects/packages/<name>` (and upstream GitHub `origin`). Do not lose local uncommitted changes in `.private/{azguard-private,commerz,sockit}` without explicit diff review.

### Phase 2: Pull & Pin Latest `axiomasoft/*` Upstreams Locally
- [x] Update pins in `architecture/manifests/private-packages.json` to the latest verified commits on each `axiomasoft/*` repository default branch (`php tools/bin/fetch-private --bump` / `--check`, honoring S16/S21 and token env vars only).
- [x] Add `knowkit` (from `axiomasoft/knowkit` / `/home/vostrikov/projects/packages/knowkit`) to `architecture/manifests/private-packages.json` if required by `AiCore`, and fetch cleanly into `.private/`.
- [x] Regenerate all affected `apps/*/composer.lock`, `packages/*/composer.lock`, `tools/composer.lock`, and vendor mirrors cleanly (`workspace check` W1–W11 OK, `lock-branch-independence.sh` 14/14 OK, `new-service --all --check` OK).
- [x] Reconcile any breaking upstream API changes inside the **owning module's** adapter/port layer (keeping chassis neutral per S17, zero direct foreign imports, Deptrac zero-baseline clean).

### Phase 3: Close All 11 Ledger + 4 Non-Ledger Blockers (Zero Skips / Zero Weakened Assertions)
- [x] **KnowKit (`AiCore`, 4 ledger tests)**: `FullS01ToS18QualificationTest`, `Phase04ExitVoiceAndKnowKitSmokeTest`, `KnowKitSummaryOnlyFiveInvariantsTest`, `PromptCacheHmacAndRevocationTest`.
- [x] **Vaulter Satellites (2 ledger tests)**: `Files\VaulterSatellitesIntegrationTest`, `SchoolOrg\SchoolCrmDocumentBridgeAndVaulterSuiteTest` (provision `socat`, DOCX CLI, collaboration hub / runtime tooling or verified fixtures in `edufy/tools:local` and reconcile `v_ai_runs` schema/test).
- [x] **SocKit & Social (`Social`, 2 ledger + 1 non-ledger)**: `SocKitIntegrationAndPrivacyTest` (`Posts::readMany()` API drift against latest `axiomasoft/sockit`), `TariffGatedCommunityAndForumTest` (`retry` vs `quarantine`), `SocialModerationContourTest:59` (`actorresolver.resolve` already `available: true` in `capabilities.json`).
- [x] **Commerce Billium/Commerz (`Marketplace`, 3 ledger + 3 non-ledger)**: `MarketplaceBilliumCutoverTest` (`bil_payments` FK ordering), `CommerzBilliumTarifflerEndToEndTest` (`seller:school:...` vs `seller:edufy_platform` + `PaymentOutcomeUnknown`), `CommerzWiringAndSchoolIsolationTest` (`EdufyDispatchEgress::assertTx0()` inside `SchoolPortalProvisioner::provision()`), `BilliumCutoverConformanceTest`, `Inv97NoSchoolScopeTest` (`2026_12_05_000100_install_commerz_schema_and_school_portals.php`), `TransferAccessRetentionTest` (4 `school.*` contracts in `apps/commerce/service.json`).
- [x] Record real `runner_results` for all 11 newly green files in `architecture/ledger/test-migration.json` until `php tools/bin/test ledger` reports **`violations 0`**.

### Phase 4: Security Advisories & `ci-negatives.sh` B8
- [x] Upgrade the 9 third-party packages with 34 `composer audit --locked` advisories (`guzzlehttp/guzzle`, `laravel/framework`, `league/commonmark`, `nesbot/carbon`, `symfony/{error-handler,http-kernel,mailer,mime,routing}`) uniformly across all 14 `apps/*/composer.lock` and `tools/composer.lock`; confirm `composer audit --locked` exits 0 across all 15 targets.
- [x] Fix `ci-negatives.sh` B8 (`container-sweep` missing `TENANT_QUEUE_SIGNING_KEY` / `APP_KEY` in bare env) so `tools/tests/ci-negatives.sh` exits 0 with **0 failures** (including B7 now at `violations 0`).

### Phase 5: Full Clean-Architecture Verification & Cleanup
- [x] Re-run `workspace check`, `manifest --check`, `facts-check`, `providers-check`, `manifest-compile --check`, `naming-lint --strict`, `sync-cells --check`, `plan-check`, `docs-check`, `docs-check.sh`, `phpstan-l9`, `deptrac layers.yaml` + `workspace deptrac-check`, `deptrac modules-*.yaml` + `module-boundary-ratchet.php`, `static-arch --self-audit`, `isolation` + `isolation-gate` (14/14, 21/21 CDA), `ast-facts.php`, exact whole-tree `pint --test` + extensionless `tools/bin/*`.
- [x] Re-run all 14 `service-suites.sh` on disposable PG19 -> **14/14 services 100% green**.
- [x] Run `tools/bin/gate HEAD --full` -> **exit 0** on every single step.
- [x] Update this plan with factual receipts, remove all temp Docker/DB resources (`tools/bin/doctor prune`, `tools/bin/test-reaper`, `docker ps -a --filter name=edufy-`), and verify clean `git status`.

## Closure Receipts (2026-12-26)

- **Main implementation commit (local `main`, unpushed)**: `f5708ae97812f570421db027a79cbdc6811bb2f6` (base `ab91948e4`).
- **Billium decision**: Retired legacy PHP `axiomasoft/billium-old` (`axiomasoft/billium-contracts` / `axiomasoft/billium-core`) per explicit owner instruction; cut over 100% to Rust Billium (`axiomasoft/billium@5b7b02c461099016814c4436a328242fd5d83e7f`, `billium/laravel` 2.0.0).
- **Pinned `axiomasoft/*` upstreams (16/16 verified by `php tools/bin/fetch-private --check`, exit 0)**:
  - `azguard-private`: `098d2fc66831b326a1dc481503beb439d559a060`
  - `chatom`: `569323ba78e75b9a2b89dfab624d830659fa6c5b`
  - `agentools-platform`: `7e919e20fe8bffd8051500b1f10eb0fd3df5f86d`
  - `vaulter`: `ea998de6fdc3702ca3bfe3358866e33068857843`
  - `vaulter-ai`: `3e0290a7c99e87f08f0224f4fc01fbeb6f83c15b`
  - `vaulter-collaboration`: `0e27a9842ed606bc765a06051f72e172b6a6cf41`
  - `vaulter-editor-pro`: `f21b7fc6132bb995a8b7a40b4ae961d994e1aee4`
  - `vaulter-sheets`: `6968418b918b2f3b7eb42dca26571ba8e8b3b364`
  - `packman`: `909b7472e57af20eb65e85bbc7434a2c912655bb`
  - `tenant`: `2c3948bb2a3ed3afc10148cbc2bbc8fa24250a45`
  - `billium`: `5b7b02c461099016814c4436a328242fd5d83e7f`
  - `controllm`: `bc11d7f70ad5650f34d039c1739ca816f6e3a28a`
  - `tariffler`: `00b8dd755e019a83d67007c42a0f1bb8dcd507f3`
  - `commerz`: `dea33caadd02f1324c700eda1299d8d0c80d99ee`
  - `sockit`: `b56d9b571734b2f11c2086fb352b7a04a30f6926`
  - `knowkit`: `adc97643fa18c067f74a0409b99cbf50dd0312c2`
- **Security & lock checks**:
  - `composer audit --locked`: **19/19 clean (0 advisories)** across all 14 `apps/*`, `tools/`, and `packages/*`.
  - `lock-branch-independence.sh`: **14/14 PASS**.
- **Test ledger**: `php tools/bin/test ledger` -> `1098 legacy test files, moved 884, obsolete 19, pending 148, replaced_by 47; violations 0` (exit 0).
- **Static / Clean Architecture / Negatives / DB**:
  - `workspace check`, `workspace manifest --check`, `new-service --all --check`, `sync-cells --check` (14 cells), `naming-lint --strict` (0 violations), `manifest-compile --check` (21 modules), `contracts check` (171 ops, 12 owners, 67 events, 0 errors), `contracts export --check` (0 errors): **PASS**.
  - `phpstan-l9`: **`[OK] No errors`**.
  - `deptrac layers.yaml` + `module-boundary-ratchet.php --baseline-only`: **0 violations, 0 baseline pairs**.
  - `static-arch --self-audit`: **48/48 rules, 0 failed, 0 errors**.
  - Whole-tree `pint --test`: **PASS 5932 files + 30 `tools/bin/*`**.
  - `docs-check` + `docs-check.sh`: **30/30 PASS**.
  - `tools/tests/ci-negatives.sh`: **60 pass, 0 fail** (incl. B7 at `violations 0` and B8 `container-sweep`).
  - `tools/tests/module-independence.sh`: **42 passed, 0 failed**.
  - `tools/tests/db-clean-install.sh` (PG19): **78 passed, 0 failed** (905/905 matrix checks, 12/12 C10 rollback parity).
  - Chassis packages PHPUnit (`kernel` 44/44, `wire` 87/87, `testing` 12/12, `runtime` 166/166): **PASS**.
- **Full Gate (`tools/bin/gate HEAD --full`)**:
  - Run ID: `g1850491195778` on commit `f5708ae97` -> **`gate: PASS` (exit 0, 1h14m23s)** across all steps: `tools-image`, `tools-install`, `workspace`, `contracts`, `ledger`, `locks`, `negatives` (249s), `isolation-*` (14/14), `suites-*` (14/14 on disposable PG19 incl. `test-vaulter` for `files` and `school`), and `db` (`db_clean_install`, 55s).
