# A5.2 — impact CI, N/N−1 контракты, task envelope, приёмка A (REVIEW GATE, конец волны A)
iteration: A5.2  base: 144bf02e22fb23ef6cf1ccbf1c831461d3ac4979  head: этот коммит (см. git log / отчёт push)  status: ready_for_review
wave A: base e1fe53d9 (replan 2d14039e) → head A5.2; сводка `grok/wave-A-summary.md`, пакет ревью `grok/review-A.md`.
previous: A5.1 ready_for_review (head 144bf02e записан в status.json; также заполнены head P0/A2.1/A2.2). A2.5 gate отложен владельцем (DEVIATION) — в ревью волны.
paths: tools/bin/impact (new); tools/bin/contracts (compat); tools/bin/lib/test-ledger.php; tools/deptrac/{layers,baseline}.yaml (new);
  tools/tests/{ci-negatives.sh,service-suites.sh,lib/workspace-copy.sh,static-arch/*} (new), contracts-negatives.sh, workspace-negatives.sh;
  .github/workflows/tests.yml (impact, service-suites, quality, ci-negatives, compat; isolation по impact); contracts/README.md (compat, provenance);
  docs/03_Dev/Agent_Task_Envelope.md (new), Service_Monorepo_Standard.md §12, Test_Strategy.md §5; architecture/ledger/test-migration.json (a5_2);
  architecture/manifests/{foundation-crosswalk,requirement-transitions}.json (факты волны A); plans grok/{commands.md,iteration.md,wave-A-summary.md,review-A.md,results/A5.2.json}, status.json, handoff.md
ledger: hybrid-progress без изменений (a5_1: 5764, blocked 122); test-migration a5_2 34 файла (replaced_by 11, pending → B4.1/C4.1/C4.2/D1.1/D2.1); итог 454: moved 15, obsolete 19, pending 399, replaced_by 21; violations 0. A1 ledgers не менялись.
checks:
  - `php tools/bin/workspace check; workspace manifest --check` exit 0: OK / OK (no changes)
  - `bash tools/tests/workspace-negatives.sh` exit 0: 15/15 (now sources tools/tests/lib/workspace-copy.sh)
  - `php tools/bin/contracts check` exit 0: 215 ops, 14 owners, 43 events, 5763 ledger links marked (5764 incl. 1 client call), 557 consumer port ops, errors 0
  - `php tools/bin/contracts compat --base-dir=<git archive 144bf02e contracts>` exit 0: 215/215 ops, 43/43 events compared, 0 added, breaking 0, waived 0
  - `php tools/bin/contracts compat --base-dir=<git archive e9de9952 contracts>` exit 0: no N-1 contracts at base: note, 0 errors
  - `bash tools/tests/contracts-negatives.sh` exit 0: 20/20 (11 + 9 compat)
  - `bash tools/tests/ci-negatives.sh (tools container)` exit 0: 24/24 (B1–B7), re-run after final edits
  - `TEST_RUN_ID=a52_1551 php tools/bin/contracts doubles` exit 0: 1582 calls, errors 0
  - `packages/wire vendor/bin/phpunit` exit 0: 13 tests / 819 assertions
  - `php tools/bin/isolation <s> + tools/tests/isolation-gate.php x15` exit 0: 15/15 gate OK
  - `cd tools/deptrac && deptrac analyse --config-file=layers.yaml` exit 0: violations 0, skipped 1673, uncovered 5191, allowed 4770
  - `php tools/tests/static-arch/run.php` exit 0: 8 rules, 0 failed; STATIC_ARCH_ROOT missing -> exit 2
  - `pint --test tools/bin/contracts tools/bin/impact tools/tests/static-arch tools/bin/lib/test-ledger.php` exit 0: 10 files PASS (run.php reformatted once)
  - `bash tools/tests/service-suites.sh <s> x15 (compose test, disposable PG16)` exit 0: 15/15 services 0 failed; 93 suites: passed 50, no-tests 37, skeleton 6 (not counted)
  - `tools/tests/test-runner.sh` exit 0: 16/16
  - `tools/tests/module-independence.sh` exit 0: 42/42
  - `php tools/bin/test ledger` exit 0: 454 files: moved 15, obsolete 19, pending 399, replaced_by 21; violations 0
  - `php tools/bin/impact HEAD --files=- (final working tree)` exit 0: 32 paths -> ALL 15 (tools/.github/architecture changed)
  - `php tools/bin/image build school --tag=edufy/school:a52 (attempt 1 with --base tag)` exit 64: refused: --base must be pinned by digest
  - `php tools/bin/image build school (attempt 2)` exit 1: base build failed: apt deb.debian.org 500 / nginx.org timeout (external network)
  - `php tools/bin/image build school (attempt 3) + inventory` exit 0: build ok (package:discover strict); inventory 85 packages, 5385 classes, 0 violations; contracts in image: _shared, school + 9 consumed owners
  - `image roles school (docker run, --network none)` exit 0: http /up 200 (nginx+php-fpm, 10 s), worker 0, scheduler 0, console 0
not_run:
  - GitHub Actions (workflow never triggered on this branch: A5.2-5)
  - db-clean-install (no DB changes in A5.2; last 36/36 in A3.2)
  - images/roles of the other 14 services (only school rebuilt)
  - phpstan on tools/bin/impact (pint + php -l only)
  - Codex independent review (gate pending)
blocked:
  - 122 ledger links blocked (AzGuard 74 -> B2.1, callbacks 27 -> B4.1/B4.2/C4.1/B2.1, foreign SQL 19 at 12 sites -> owner C iterations, run retention 2 -> B4.1)
  - 67 consumer port ops not wireable
  - 0 endpoints bound: every cross-service runtime call fail-closed
decisions_needed:
  - A5.2-1: Pint is gated only on the PHP files changed by the diff (impact php_files); 870 legacy files fail the Laravel preset. Accept, and leave a mass reformat to a separate owner commit? → рекомендация: accept; reformat in one owner commit later
  - A5.2-2: Deptrac layer direction inside modules runs as a ratchet: tools/deptrac/baseline.yaml pins 1673 legacy violations (App→Infra 1147, Domain→Infra 298, Domain→App 226, Contracts→App 2); any new one fails. Accept? → рекомендация: accept; baseline only shrinks
  - A5.2-3: Impact rules: packages/, tools/, docker/, .github/, architecture/, contracts/_shared, root build files and any unknown path → all 15 services; docs/, plans/, audits/, root *.md, contracts/*.md → none; contracts/<o> → owner + declared consumers. Accept? → рекомендация: accept
  - A5.2-4: service-suites: no-tests and skeleton suites do not fail the job but are reported separately and never counted as passed (93 suites: 50 passed, 37 no-tests, 6 skeleton). Accept until owners add tests in B/C? → рекомендация: accept
  - A5.2-5: GitHub Actions never ran on this branch: workflow triggers are push to main/*.x, pull_request and schedule. Add the feature branch to on.push or open a PR (owner decision; trigger not changed by Grok)? → рекомендация: owner opens a PR or adds the branch; one real run before B1.1
  - A5.2-6: Ported TenantBypass rule found 4 raw SQL calls without tenant context — 3 pre-existing at wave start (AiCore ReconcileCreditBijection, EloquentAiTaskCreditScan, Social PromotedWithoutPendingDetector), 1 introduced in A3.2 (AiCore EnsureTaskPartitions whereRaw, catalog probe). Pinned as a shrink-only baseline. Accept? → рекомендация: accept; move EnsureTaskPartitions to explicit context in B4.1
  - A5.2-7: ModuleBoundaryGuard / SqlTableReference / table-ownership arch tests (and their fixtures) need the data-ownership model per service → pending:D1.1 in the test ledger. Accept? → рекомендация: accept
  - A5.2-8: contracts compat strictness: adding a property to a closed response/event object, widening a response enum or narrowing a request is breaking; drafts may break only via operations.json breaking_changes waivers; released ops need v<N+1>. Accept? → рекомендация: accept
  - A5.2-9: structure_ready stays false for 15/15 services until Codex/owner accept wave A; who sets it (owner after review)? → рекомендация: owner sets after acceptance
  - A5.2-10: tools/bin/impact needs git, which the tools container lacks: it runs on the host/CI runner (the impact job), and the ci-negatives bad-ref case accepts 'git is not available' inside the container. Add git to the tools image (D-phase) or accept? → рекомендация: accept; add git to tools image when the image is next revised
  - все открытые решения A2.1…A5.1 сведены по темам с рекомендациями: grok/wave-A-summary.md §7
resolved in A5.2: A4.1-5 — module suites now in CI (service-suites, impact-selected); A4.1-7 — root tests/Arch rules ported to tools/tests/static-arch or dispositioned in test-migration a5_2; A5.1-11 — school image rebuilt with the contracts subset (others at next image cycle); A5.1-12 — generator not committed (provenance in contracts/README.md)
rollback: git revert коммита A5.2 (tools/CI/docs/ledger/manifests facts); runtime и БД не затронуты.
review: ожидает Codex/владельца (accepted / needs_changes / blocked). Волна B не начата.
