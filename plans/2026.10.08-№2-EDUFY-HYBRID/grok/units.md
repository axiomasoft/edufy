# Units (≤25 min each: one operation/contract + tests + `--only` gate + push)

## Step 0 — pre-flight of every item (mandatory, before its first unit)
a. Count `pending:<ID>` ledger rows and group them by root cause: foreign models in shared helpers (School/User/AiTask/seeders), missing owner doubles (identity/platform/files/audit/AI), disabled capability chains (`capabilities path`), missing contracts/ops. One probe run with the rows flipped locally (`tm.py … moved probe`, restore the ledger after) is the source of truth; ledger notes are a first guess.
b. Order units: shared-cause fixes first (helpers/doubles/caps that unblock a whole group), then features (new ops/contracts), then closing (records, `--full` in /workspace/fullgate).
c. List the doubles/contracts the item needs up front (in this file, under the item), reusing existing ones (IdentityWorld, AuditTrail, BillingPolicy, SchoolRef, AgentCatalog, CanonicalReferenceDouble, ContractDouble).
d. Honest estimates per unit (≤25 min; a group that cannot fit is split by cause, never hidden); an item is closable only when its pending rows are 0 or re-pointed forward with a recorded reason.

## Standing duties (every session)
- Observe continuously: disk (`df -h /`), stale processes/compose projects (`ps`, `docker compose ls`; kill only own), gate durations, failure log.
- After each unit: one line in perf-plan.md § "Optimization review log" — what slowed us, what to automate next.
- Every failure → reported immediately with cause + systemic fix (tool/rule/helper), not a one-off patch.

## Wave C lessons checklist (every unit)
1. Tables changed → `php tools/bin/workspace manifest --write` (data-ownership/capabilities catalogs in apps/*/bootstrap/catalog).
2. New ledger entries go to section `<id>_units` (e.g. `c4_1_units`) until the iteration closes; rename to `<id>` at close.
3. A dependency is added in the same unit as its first usage.
4. Fast local checks before the gate: `php tools/bin/contracts check`, ledger, deptrac, pint on changed files.
5. Contract shape change → run `php tools/bin/contracts compat --base-dir=<base contracts>` locally before the gate; draft op with no bound consumer → `breaking_changes` waiver, otherwise a new contract version.
6. New served path → call the use-case directly in a test (no wire) once before the gate: the wire maps any throwable to 503 `unavailable` and hides the cause (e.g. CapabilityUnavailable chains).
7. Local service tests only via `php tools/bin/test <service> [filter]` (syncs path packages into apps/<svc>/vendor first); never a bare module run on a possibly stale vendor copy.
8. Gate cost (perf-plan.md): `--only` ≈ 30 s code-only, +~30 s with schema, +~150 s when tools/ changed since the pushed ref; do not merge units to amortize the gate.
9. Before the first test run of a use-case: `php tools/bin/capabilities path <svc> <Class::method|operation-id>` lists every capability it reaches (owner/adapter, availability, tables); enable the owner set once with `--enable --reason=...` (refused if a foreign table is reached), then `workspace manifest --write`; adapter ids (foreign ports) need an owner double in tests.
10. K1 `identity.assert_canonical_reference_v1` in tests: never write a local stub. the module harness of `tools/bin/test` registers the shared accept-all double `tools/testing/CanonicalReferenceDouble` as a `ServiceTestCase` setUp hook for every database test (all services but identity; packages/* may not name it); for a denial use `CanonicalReferenceDouble::absent($id)` or `::reject([...])`; a test asserting the real owner function goes in group `k1-real`.
11. Before slicing an item (Step 0): count its `pending:<ID>` ledger rows and group them by shared failure cause (ledger note cause, or one probe run with the rows flipped locally); slice units by cause (one shared fixture/double fixes a whole group), not by file list. Pre-slice counts: see "Pre-flight plans" below.
12. Shared test helpers never touch foreign models/seeders: opaque ids + owner doubles (SchoolRef + BillingPolicy::forSchool, IdentityWorld, AgentCatalog, AuditTrail); a test that needs another service's table belongs to that service's iteration (re-point forward with reason).
13. Worker processes in concurrency tests boot the service app like ServiceTestCase (EDUFY_TEST_* env, run-storage disks) and share doubles via run storage.
14. `tools/bin/test` fails fast on pint of changed files. Trial run = `php tools/bin/probe <ID> <svc> [--apply --note=...]` (~30 s/service): flips pending:<ID> rows, runs the tests, restores the ledger, prints green/red per file + top causes; --apply moves only green files. Unavailable owner caps in its log → `php tools/bin/capabilities enable-from-log <svc> <log> --reason=...` then `workspace manifest --write`.
15. Never `pkill` by pattern (it matched our own shell); long loops via nohup scripts; `--full` only in /workspace/fullgate with the .private symlink.
16. Probe logs and backups live in /tmp/c41_* (own files only); remove them at unit end.
17. Records travel with the unit: ledger test-migration.json, architecture/manifests/capabilities.json and apps/*/bootstrap/catalog/capabilities.json are staged in the same commit (probe --apply stages the ledger; gate fails on unstaged record files). Never `git add` by hand-picked dirs only — check `git status --short` before commit.
18. No vacuous pass: tools/bin/test runs PHPUnit with failOnRisky + beStrictAboutTestsThatDoNotTestAnything and counts a zero-assertion case as failed; probe treats Pest WARN (risky/skipped/incomplete) as red. A test that loops over files must assert the set is non-empty.
19. Gate base = the last pushed head: run `bash tools/bin/gate --only=<svc>` without an explicit base (default = merge-base with mirror upstream). An old explicit base (92fe0639, C2.2) re-diffs every earlier unit and foreign commits, re-runs pint/negatives on them and inflates gate time. The gate waits up to 5 min and exits 75 "box overloaded, retry" when load >2×nproc or memory <1.5 GB; negatives name a hung case after 120 s (tools/tests/lib/case-watchdog.sh).
20. Pre-flight counts every pending:<ID> row in the ledger, including root tests/ and other services (probe prints them as NOTE); root rows are relocated into the owner module (replaced_by:<target> + a moved row for the target).
21. Platform settings in tests: `Edufy\Testing\PolicySnapshotFixture` + a per-module `<Module>Policy::DEFAULTS` (catalog defaults of the keys the module references, from modules/platform/Platform/config/settings.php) instead of platform seeders. Diagnose one file with `probe <ID> <svc> --only=<substring>`; probe reruns without a file that fatals at load and marks it red.
22. --full worktree: /workspace/fullgate with a COPY of .private (`cp -a /workspace/edufy/.private /workspace/fullgate/`), not a symlink — containers mount only the worktree; the gate refuses an outside symlink.

One unit per session. `--full` runs detached in a separate worktree at the target commit (`nohup … > storage/hybrid/gate/full-<iter>.log &`), never awaited;
the next session reads its result first and reruns only failed services scoped.
A dependency (composer require, lock change) is added in the same unit as its first usage — the isolation gate rejects unused dependencies.

## C3.2 — Learning/Tutoring (honest skeleton)
- [x] C3.2-U1 Marketplace CourseReader port (Domain CourseCompleteness), crs_* SQL removed, course listing blocked; pending:C3.2 rows re-pointed.
- [x] C3.2-U2+U3 (merged) edufy/wire in Tutoring + apps/learning lock, learning.capabilities.discover served (WireKernel, LearningWireController, routes, LearningCapabilities) + CapabilityDiscoveryWireTest (cold/cached, fake production denial). Draft: storage/hybrid/C3.2/draft-u2.
- [x] C3.2-U4 edufy/runtime into Tutoring (+lock) with Tutoring ports Identity/Commerce/Content/Ai + Unavailable adapters (skeleton_not_implemented), by_operation blocked marks, test refuses-before-IO.
- [x] C3.2-U5 records: CONTEXT.md structure_ready/behavior_status, results/C3.2.json, status.json → C4.1, proposals; detached --full.

## C4.1 — Commerce Billing/Marketplace
- [x] U1a commerce wire server (Billing WireKernel/controller/routes/config) + bil_reservations table (UNIQUE caller+operation_id, request_hash, state, amount, lease_until) + data-ownership entry.
- [x] U1b commerce.reservations.reserve served: same caller+operation_id+hash → same answer, different body → conflict; concurrent reserve test (no overspend).
- [x] U2 reserve concurrency test + amount schema {minor_units, unit XCR} (waivers).
- [x] U3 capture/release single winner (durable states, ledger consume ref bil_reservation) + concurrent test.
- [x] U3b status + renew lease; expiry of busy op → reconcile, not silent release.
- [x] U4 entitlement check current (no stale grant) — commerce.entitlements.check served.
- [x] U5 Marketplace publication via Content/Moderation/Files/learning ports (no foreign tables); Marketplace feature tests off pending:C4.1 (batch 1).
- [x] U6 Marketplace purchase guard tests (IdentityWorld owner double for identity/moderation facts; BillingPolicy snapshot replaces platform seeders).
- U6b done: LiveSessionGuard (IdentityWorld consent+sanctions, recording file id as opaque Files reference) + Inv98/Inv101/Inv102; refundpurchase.recorded flipped (reached via machine closure, not seen by `capabilities path`).
- U6c done: LiveRecordingRetention (opaque Files id; purge caps via `capabilities path`; F-93 → platform SettingsHierarchyTest, the settings owner) + TransferAccessRetention (commerce side of SC-MARKET-002).
- U7 done: AuthorPayout/AuthorPayoutConcurrency/AuthorLedger on the commerce owner runtime (IdentityWorld canonical resolver, AuditTrail double for the platform audit log, worker boots apps/commerce); recordConfirmed + commission caps enabled via `capabilities path`.
- U8 probe (2026-10-15): all 35 pending:C4.1 commerce files flipped and run; only EquationCWaiver + Inv99AppendOnlyMoney green (moved). 33 red → C4.1 cannot close yet:
  - U8a done: SchoolRef (+BillingPolicy::forSchool), AgentCatalog double, Billing owner caps via `capabilities path`; 10 files moved (Inv02/45/47/49/51/53, WebhookIdempotency, LedgerCheckpoint, LedgerSeqBackfill, Webhooks); 5 ai_tasks-coupled re-pointed → C4.2. Remaining Billing red: Grants, Inv48/50/52, LifecycleRegistryCoverage, RefundEntryRule, LedgerAppend/Concurrency, Payments, BurnRate/ChainReconciliation, BillingSchema, WebhookConcurrency (platform DomainEventOutbox/SetScopeLevels/SetDefinitions seeders, data_lifecycle_registry, refundpayment cap, workers) → U8b.
  - [x] U8b-1..4 done (a15726dc, a7923676, 8ce92a47, 3399a691): Billing 0 pending; BillingSchema, Inv48 → C4.2 (owner-approved).
  - U8b Billing webhooks/payments/reconciliation (processwebhookscommand console cap, platform data_lifecycle_registry port double, SetScopeLevelsSeeder → BillingPolicy) + concurrency workers (boot apps/commerce like AuthorPayoutConcurrency).
  - U8c Marketplace Acceptance/PlatformEconomyCompliance/Inv97/LifecycleRegistryCoverage (Identity User, Files File, ai_tasks FK reference, module paths relative to apps/commerce).
  - [x] U8c done (c3eda8d4) + U8c-2 (16f74596): Marketplace 0 pending; 3 root tests/ rows relocated into commerce modules.
  - [x] U8d records: results/C4.1.json, status → C4.2, ledger c4_1_units → c4_1, proposals, detached --full in /workspace/fullgate.

## C4.2 — AiCore durable paid execution
(Consumer tests use `Edufy\Wire\Testing\ContractDouble` for commerce; same for C4.3/C6.2 skeleton clients.)
- [x] U1 (C4.2-U1): no Billing imports left in AiCore src; ai_run_intents (operation_id UNIQUE, consent/data refs, checked states) + RecordRunIntent/ReserveRunIntent over the CommerceReservations port (Unavailable until U2).
- [x] U2 (C4.2-U2): HttpCommerceReservations (commerce.reservations.reserve, intent operation_id = wire idempotency key; refusal → rejected, timeout/unavailable → unknown, retried with the same id), bound when AI_COMMERCE_URL/_CREDENTIAL set; ContractDouble tests. Next: status-based reconcile of reserve_unknown + wiring StartAgentRun onto intents (U3).
- [x] U2b (C4.2-U2b): ReconcileRunIntents (stale reserve_unknown retried with same operation_id, cap 5 → operator_needed) + DEBT-ai B1: 18 ai.commerce.* ports re-pointed C4.1 → C4.2, removed from closed-iteration-debt.json.
- [x] U3 (C4.2-U3): RunIntentGate in StartAgentRun — with commerce bound, intent → reserve outside the task transaction → task → intent.task_id; refusal/unknown create no task (intent kept for reconcile); legacy in-process credit gate when commerce unbound (until U4). End-to-end success path waits for the lifecycle capabilities (AiTaskFsmTest, pending:C4.2).
- [x] PORTS (C4.2-PORTS): ai binds named Unavailable adapters for TopicResolution/SessionKnowledge/LibrarySegment (a5_1 blocked → C4.3); C4.3 replaces them with the content wire client.
- [x] U3 durable dispatch (148c365b): task + intent link + worker inbox commit atomically; LLM runs after commit, uncertain is durable without replay, response/metering stay private until U4.
- [x] U4 (32c61415): capture/release decision and operation key persist before IO; paid output requires confirmed capture; worker resumes local finalization without repeated LLM/Commerce calls.
- [x] U5 (d6bcd893): status-first settlement recovery, orphan/cancel compensation, durable retry budgets/backoff and claim fencing; ambiguous outcomes and exhausted local finalization go to operator_needed.
- [x] U6 (6917eeb4): AI-only proposal confirmation and current consent/capture attestation for owner commands; foreign dictation routes closed, tutor fixtures + Inv60/SocraticGate restored.
- [x] U7a (8735a3d0): 11 persistence-boundary cases prove safe replay and retire terminal retry markers; remaining debt/migration and closing stay separate.
- [x] DEBT-ai B2a (968b0594): Identity consent reads current/current_scoped/is_granted/revocations with tenant checks; B2b AI client + revocation event and B2c other Identity ports remain separate.
- [x] DEBT-ai B2b1 (15581b95): AI current/currentScoped/isGranted wire client and container binding; three closed debt entries retired. B2b2 durable revocation and other B2 ports remain open.
- [x] DEBT-ai B2b2 (12ff6b4f): Identity atomic biometric-revoked outbox + AI deferred carrier intent/worker; current ceiling and lowering survive avatar outage. Other B2 ports/migrations remain open.
- [x] DEBT-ai B2c-age (1689546b): AI uses existing Identity age contracts; unknown stays unknown, configured binding tested. Ten other B2 entries remain.
- [x] DEBT-ai B2c-unused (32b89207): Retired unused AI grant/revoke ports after relay removal; Identity retains consent ownership. Eight B2 entries remain.
- [x] DEBT-ai B2c-history (04cd07b2): Identity revocation history is a wire read; AI artifact callbacks/transactions stay local and recheck current consent. Six B2 entries remain.
- [x] DEBT-ai B2c-member-school (537992d7): School publishes four existing membership reads with tenant/caller validation; Identity facade and AI consumer remain separate.
- [x] DEBT-ai B2c-member-identity (e4be34b4): Identity membership facade reads School over HTTP; response lists are typed, scopes and availability stay explicit. AI consumer remains separate.
- [x] DEBT-ai B2c-member-ai (b4b019fd): AI reads current schoolIds/inSchool via Identity; unused staff ports retired. Two B2 privacy/crisis entries remain.
- [x] TOOLS native capability preflight (97f8f3d2): Capability preflight now detects native ServiceCatalog guards; actual-entry regression prevents a false empty admission chain.
- [x] DEBT-ai B2c-privacy-school (ce1b4ea4): School publishes existing roleFor/actorIdsFor facts under the explicit school scope; Identity privacy integration follows.
- [x] DEBT-ai B2c-privacy-identity (0cb68212): Identity reads current School permissions and serves its native privacy authorizer; absent platform authority remains explicitly unavailable. AI consumer follows.
- [x] DEBT-ai B2c-privacy-ai (81c13a64): AI privacy authority reads Identity over HTTP and distinguishes refusal from unavailability. Crisis is the last frozen B2 debt.
- [x] DEBT-ai B2c-crisis-school (448f40ac): School serves native crisis recipients only for a currently enrolled subject; parent outage stays unavailable. Identity facade/AI consumer remain.
- [x] DEBT-ai B2c-crisis-identity (9500cb4e): Identity crisis facade reads authoritative School facts over HTTP with typed UUID/roles and explicit scope. AI consumer follows.
- [x] DEBT-ai B2c-crisis-ai (62504f16): AI crisis recipient query is wired; all16 frozen AI B2 entries are retired by actual queries or explicit unused/local dispositions.
- [x] DEBT-ai B3 (20364df8): Frozen AI debt bookkeeping cleared: B1 re-pointed within C4.2, B2 queries/local retirements done, B3 exact19 blocked to D2.1 by owner decision; no delivery PASS.
- [x] DEBT-school-commerce producer (9bbf9b18): Commerce serves existing school account and immutable ledger facts with bounded frozen-sequence pages; School client/retirement follows.
- [x] DEBT-school-commerce (6d4efc28): Analytics uses two current Commerce reads with local bounded iteration; seven unused methods and all nine frozen debts retired. Native calculation preserved.
- Unbound AiCore ports TopicResolution/SessionKnowledge/LibrarySegment: Unavailable adapters pending:C4.3 in the next convenient unit.
- [x] DEBT-ai entitlement (60159556): Current Commerce entitlement is wired before run admission; unanswered facts block without task/intent. Unused grant query retired.
- [x] U7b schemas (5c6a370d): AI11 and Billing15 native schema cases promoted by probe; external refs stay opaque. Real-commit tests rebuild before the next case.
- [x] TOOLS probe actual counts (da5f6570): Probe migrations use canonical per-file JUnit counts; missing/empty/skipped/error facts cannot move a file. Dataset proof8cases from6declarations.
- [x] TOOLS probe final section (9d0d8561): Probe final-section rewrite is balanced and semantically checked before writing; real-ledger and escaped-string regression cases pass.
- [x] U7b registry settings (73db592f): Native registry hard floors restored; registry8, relocated coverage3 and settings2 promoted with actual JUnit counts. Pending52 remain.
- [x] U7b root parser architecture (59fc0719): Three root files execute in owning AI or workspace static audit; actual parser3, biometric2 and Billing-boundary1. Pending49 remain.
- [x] U7b voice fixture (f15df153): Voice helper uses native opaque refs and existing owner doubles; disclosure cadence promoted1case. Dictation durable/Journal migration remains separate; pending48.
- [x] U7b durable lifecycle (7eebf0b9): FSM20/outbox3/runner7 promoted with explicit post-commit worker and native carriers; rejection checks initiator before no-op. Pending45 remain.
- [x] U7b dictation (59618109): Dictation7 native cases promoted: explicit worker, AI-only reports, disabled/cross-student admission closes before provider IO. Pending44 remain.
- [x] U7b consent ceiling (70199314): Consent ceiling6 promoted with committed revocation worker and typed owner facts; current-schema metadata scan is nonempty. Pending43 remain.
- [x] U7b Content selection (c3d97903): Native Content selection1 preserves producer ordering on owner records; AI media-control migration follows. Pending43 unchanged.
- [x] U7b media ladder (f4631862): Media ladder9 promoted with typed Content facts and native audit; former ordering case runs on Content. Pending42 remain.
- [x] TOOLS probe empty companion (f0c533a9): Probe accepts canonical empty companion reports as zero evidence, retaining actual per-file counts and refusal of malformed reports.
- [x] U7b provider identification (b150a717): Three unchanged provider refusal cases execute on Content; foreign executable dependency removed from AI. Pending41 remain.
- [x] U7b interactive invariant contexts (daea125b): Inv69/72 four cases promoted on named native contexts, populated positives and injected violations; empty context discovery refuses. Pending39 remain.
- [x] U7b Socratic invariant (dbe46a81): Socratic invariant2 promoted: all media modes and deliberate bypass detection retained under current DI call syntax. Pending38 remain.
- [x] DEBT-ai unused Commerce surface (d5215331): Nine unused Commerce methods retired from two AI ports; actual repair/report calls remain separate. Pending38 unchanged.
- [x] DEBT-ai credit spend report (7a14c363): Read-only Commerce report wired; native12 cases cover paging, task/reservation attribution and explicit school CLI. Pending37 remain.
- [x] U7b isolation perimeter (22af4212): Two perimeter files replaced by workspace AST/source audit3 actual rules; discovery nonempty, Government runtime stays D2.1. Pending35 remain.
- [x] U7b production provider boundary (1d726c42): Production fake LLM/voice/recording refuse before fake effects; native7 cases preserve local fixtures. Pending35 unchanged.
- [x] U7b cross-border policy (3a394778): Native cross-border13 cases promoted with explicit consent facts; report reader enabled, production recording remains refused. Pending34 remain.
- Open C4.2 principal propagation question: existing School/Content/Moderation → AI user commands need an approved owner-audience/deferred principal mechanism; see wave-C-proposals.md (2026-10-16). No cookie forwarding, payload actor_id trust or wrong-audience acceptance. Continue independent native units; no debt forwarded.
- [x] U7b native lifecycle declarations (cf786bfa): Native lifecycle declaration1 case promoted: eight actual policies/erasures and registration order; Platform effects remain D2.1. Pending33 remain.
- CRISIS split (C4.2, 2026-10-16): first migrate four native fork/order cases and remove the false parent_notified_at stamp at local outbox enqueue. Then wire durable Notifications intent/status acknowledgment through its existing owner contract and migrate CrisisContour/root delivery acceptance. A queued event is not delivered; the receipt integration remains mandatory before C4.2 closing and is not forwarded merely for PASS. User-principal nested commands remain a separate open architecture question. Transport prerequisite: inspect/fix the shared OutboxWriter→Relay scope gap before delivery: the generic carrier has no school_id, default writer does not persist it and relay defaults a missing value to platform. Do not infer a school or acknowledge an unscoped event.
- [x] U7b crisis local truth (c2071d21): Crisis fork4 native committed cases promoted; false parent-notified stamp removed. Delivery receipt remains mandatory; pending32 remain.
- [x] U7b shared carrier origin (aec8bf38): Shared carrier records explicit origin; relay restores school/platform and retains unknown origins. Technical scope evidence only; pending32 unchanged.
- [x] U7b legacy publication scope (cc66b4bc): Integration fences ambiguous legacy null-school publications before N/N-1 handlers. New append records explicit platform; existing APIs retained. Pending32 unchanged.
- [x] EXECUTION host fullgate (cbe304c5): Owner-authorized config resolves an external writable worktree; no privileged /workspace preparation or full run.
- [x] DEBT-ai legacy audit/operator (f7fe4108): school/account audit uses bounded read-only Commerce pages; no money repair, durable markers excluded, global schedule retired. Probe8/8, gate g0756302439124 PASS; pending31.
- [x] Legacy paid task retirement (c5a80341): no direct consume/release or unused foreign scan; new paid admission/worker require durable reserve and legacy terminal edges retain task/slot. RunIntent53/53; gate g0803382474728 PASS,AI300/300.
- [x] U7b stale execution quarantine (c6192a1d): six native sweep cases preserve task/slot and capture recovery, terminal edges fence unknown provider outcomes; old false timeout/failure facts retired. Probe6/6,AI306/306; gate g0812422517779 PASS,pending30.
- [x] U7b native paying context (c22e66a6): detector matches account-or-reservation CHECK and current tenant; target5/5 promoted, duplicate Commerce AI-only Inv78 relocated. AI311/311,pending28; gate g0819152543511 PASS.
- [x] U7b native person aggregate (88537b19): target3/3 retains real CHECK plus cross-school/person aggregate and no topic-export assertions; root Inv77 relocated. AI314/314,pending26; gate g0824242565345 PASS.
- [x] U7b current entitlement audit (08311887): owning school rows use current Commerce facts, no local-default fallback; target5/5,root Inv45 relocated. AI319/319,pending24; gate g0836562604496 PASS. Paid disclosure guard is a separate unit.
- [x] Paid disclosure guard (f31764c9): current Commerce/consent checked after capture before paid output/attestation; no owner IO under local transaction; regrant never recaptures. RunIntent57/57,4newcases,pending24; gate g0851592658670 PASS.
- U7b remaining pending-test migration by the Step 0 root-cause batches (ai 37, root 12, commerce 7, school 1 before U7a); do not close or re-point delivered-provider behavior merely to get green.
- TRANSPORT legacy split (2026-10-16): producer-origin persistence is committed in aec8bf38. Before Notifications receipt, reject ambiguous already-published null-school events at the receiver. Retain the 5/12-argument SQL APIs; add explicit platform evidence for the new relay without rewriting old publications or changing business payload. An unproven legacy platform origin is retained quarantine, never inferred or acknowledged. Non-school/non-platform E1 remains outside the current ABI and unavailable.

  U7b media boundary split (2026-10-16, pending43): first verify the existing Content clip-selection query on native owner records; then move the one producer ordering assertion out of AI MediaLadder and keep AI's nine media-control cases on explicit owner-selected facts. Content publication/wire/paid delivery remains C4.3. No selection algorithm is copied into an AI double and no original assertion is dropped before native producer evidence exists.
- U7c closing only after pending:C4.2 is zero or explicitly justified forward dispositions: results/C4.2.json, status transition, ledger section rename, one detached --full in /workspace/fullgate with a COPY of .private.

## C4.3 — ContentStudio/Library publish gates
- U1 Files/AI/commerce owner clients in content (remove foreign modules).
- U2 moderation request bound to hash/revision/policy; revision change invalidates approval.
- U3 publication local tx + audit/outbox; publish/withdraw facts versioned.
- U4 paid delivery after current entitlement.
- U5 embeddings owner schema (Library honest skeleton status moved to U6 records).
- U6 Library skeleton status + AI→commerce→content case (uncertain capture ≠ publication), KB invariants 61/62, records, detached --full.
- DEBT-content: content.commerce.* (3) → C4.3 U4; content.identity.* (1) + content.platform.* (9) → D2.1.

## C5.2 — Community Social/Messenger + real packages
- U1 fetch axioma-studio/sockit, pin in private-packages.json + apps/community lock, together with SockitSocialDriver on its actual API (first usage); production forbids fake driver.
- U2 Chatom adapters; mandatory verdict before publish (revision-bound).
- U3 identity/membership/consent/files over contracts; realtime per profiles.
- U4 report/cascade/crisis through packages; AI outage keeps crisis routing.
- U5 image inventory/boot, records, detached --full.
- DEBT-community: community.identity.* (21), community.notifications.* (3), community.platform.* (2) → C5.2 U3.

## C6.1 — Showcase/public projection
- U1 publish-fact intake schema (minimum public fields, private field rejection).
- U2 revisions/tombstones; late older publish doesn't undo newer withdraw.
- U3 rebuild generation/checkpoints/catch-up, freshness/expiry.
- U4 authoritative owner validation for critical output; outage closes it.
- U5 independent public HTTP/storage/grants, records, detached --full.
- DEBT-public: public.identity.* (8), public.notifications.* (3), public.platform.* (8) → C6.1.

## C6.2 — Admin BFF
- U1 modules/admin/Backoffice skeleton: audience/session/CSRF, zero business DB, with the first owner discover client (navigation) so its wire dependency has a usage.
- U2 commands via identity/school owner APIs (actor/reason/idempotency).
- U3 commands via commerce/content owner APIs + owner-down handling (no direct SQL).
- U4 image inventory (no foreign routes/models/providers), CapabilityUnavailable disposition sweep.
- U5 records, detached --full, Codex review package.

## Pre-flight plans (Step 0 applied 2026-10-15; counts from the ledger, probe pending per item)
Cross-cutting first (one unit each, reused by every item): **X1** platform policy snapshot fixture per service (`<Svc>Policy::forPlatform/forSchool`, as BillingPolicy) replaces SetScopeLevelsSeeder/DatabaseSeeder — unblocks 52 rows (C4.2 36, C4.3 13, C5.1 3), est. 1 unit per service. **X2** opaque ids + IdentityWorld-style owner double per service for School/User models (~25 rows), est. 1 unit per service.

### C4.1 — closed 2026-10-15 (0 pending:C4.1; results/C4.1.json)

### Recount 2026-10-15 after C4.1 (ledger, incl. root tests/ and other services — rule 20)
C4.2 73 (ai 50, root 15, commerce 7 re-pointed from C4.1, school 1) · C4.3 46 (content 25, root 21) · C5.1 9 (moderation 9) · C5.2 33 (community 14, root 19) · C6.1 8 (public 3, root 5) · C6.2 0. Root rows need a relocation unit per item (replaced_by + moved target row). Ready tooling: probe (WARN=red, NOTE for out-of-service rows), capabilities enable-from-log (multi-class files), ServiceWorker::boot, LocalLifecycle, gate overload guard.

### C4.2 — AiCore (73 rows: ai 50, root 15, commerce 7, school 1)
Causes: 36 platform seeders (X1-ai); 7 relocation-only (AiCore tests, EvalTutor/Inv60/SocraticGate); 2 ai.platform caps + School; ~21 cross-service (ai+moderation+notifications, identity fixture). Doubles/contracts: AiPolicy snapshot, IdentityWorld-ai, commerce `ContractDouble` (reserve/capture/release/status), moderation verdict double, notifications port double. Units: X1-ai (1) → X2-ai (1) → relocation batch (1) → U1–U6 features (6) → root relocation (15 rows, 1–2) → C4.1 re-pointed commerce tests (7: CreditGate, Inv06_46, Inv41, Inv78, LedgerConsumeAtomicity, BillingSchema, Inv48; 1) → U7 closing (1). Est. 12–13.

### C4.3 — ContentStudio/Library (46 rows: content 25, root 21)
Causes: 13 platform seeders; 6 relocation-only; 5 Identity User; ~21 cross-service (content+identity[+school], content+platform); 1 PipelineSupport path. Doubles/contracts: ContentPolicy snapshot, IdentityWorld-content, Files/AI/commerce ContractDoubles, moderation request double. Units: X1-content (1) → X2-content (1) → relocation+path (1) → U1–U5 (5) → U6 closing (1). Est. 9.

### C5.1 — (9 rows)
Causes: 3 platform seeders; 3 School; 1 Identity User; 1 identity fixture; 1 moderation.application caps. Units: X1+X2 combined (1) → caps + rest (1) → closing (1). Est. 3.

### C5.2 — Community Social/Messenger (33 rows: community 14, root 19)
Causes: 7 Identity User/School models; 14 community+identity[+school]; 2 community+school; 1 community caps; rest identity fixture/A2 owner schema. Doubles/contracts: IdentityWorld-community (membership/consent), school membership reader double, sockit/chatom adapters (U1–U2). Units: X2-community (1) → U1–U3 features (3) → caps/rest (1) → closing (1). Est. 6.

### C6.1 — (8 rows: public 3, root 5)
Causes: 3 School/User models; 4 cross-service public/community/moderation/platform scenarios (→ D-wave scenario suite, re-point with reason); 1 enrollment requests. Units: X2 (1) → re-point + rest (1) → closing (1). Est. 3.

### C6.2 — 0 pending rows; features only (per existing plan).
23. A unit that changes module tests/Support or cross-module test imports gates with `--only=<svcs> --suites`: plain --only skips the narrowed application suites (C4.1 --full #3). static-arch ModuleTestDependencyTest enforces the require closure for test namespaces.
24. No consumer port may stay CapabilityUnavailable on a closed iteration: `contracts check` (and the gate docs fast path when status.json changes) compares against architecture/ledger/closed-iteration-debt.json, which may only shrink. Gate negatives also run contracts-negatives (CI does) when tools/ or contracts/ change.

## Closed-iteration debt outside open items (owner decision 2026-10-15)
- moderation.* (17: commerce 2, identity 5, notifications 3, platform 7) → C5.1 tail unit.
- school.* non-commerce (identity 9, files 6, notifications 3, platform 1) and government.* (files 2, identity 3, notifications 3, platform 3): providers are B-wave (not delivered in wave C) → D2.1, reason "consumer item closed (C1/C2); provider delivered in B; cross-service delivery".
- Not covered by the decision, proposed same rule (B-wave provider → D2.1), confirm before re-pointing: academy.* (12), commerce.* consumer (identity 18, notifications 3, platform 9), files.platform.* (9), identity.authorization.* (3), notifications.* (academy 1, identity 8, platform 14).
25. Migrations must roll back: the gate db step (and CI DB clean install) runs C10 migrate:reset + re-migrate for services whose schema inputs changed (all on --full or a global change); a down() that drops a removed FK is a red gate.
26. TenantSqlGuard checklist: school-carrier queries use conjunctive WHEREs only, each with a qualified `"table"."school_id" = ?`; no or/union/with, no SQL literals (bind them), no Eloquent save() on carrier rows (scoped query updates). Filter the rest in PHP. static-arch TenantAmbiguousSqlTest flags orWhere*/orHaving*/union*/withExpression* in module src (baseline may only shrink).
27. Local portability: use `python3` (no `python` alias) and host `tools/vendor/bin/pint <files>` when supported. The safe-dirs hook can misread Docker `--rm` as filesystem removal; use canonical test/gate wrappers for containers, never disable the hook. Use apply_patch for text containing shell-like flags.
28. Durable AI tests cover the paid StartAgentRun success path, not only admission: the SQL payment CHECK must accept an opaque Commerce reservation. Carrier reloads retain a qualified school predicate (no unscoped fresh/refresh). Commit/IO tests use transaction-free RefreshDatabase on the run-owned disposable DB; rollback refuses discarding live reservation references.
29. Extending a consumer port also updates its Unavailable adapter, `ports.by_operation` contract index in hybrid-progress and app consumes in the same edit; run contracts check before tests. Settlement success requires done + the expected reservation id/state. Persist operation/action before IO and test a crash after owner confirmation; recovery only repeats local finalization.
30. A selected capture prevents cancellation/failure until local result finalization, including the window after durable capture confirmation. Test that window before resuming the worker; task completion/output/metering/inbox terminal state commit atomically.
31. Retry budgets and claim tokens commit before IO; status-first settlement retries preserve operation/action/amount and back off. Ignore old replies after another attempt owns the row. Compensation fences a late task link and locks execution -> task -> intent; uncertain provider work is operator-needed, never automatically released/replayed. Bound local post-capture finalization failures too.

32. TenantBypassTest forbids module whereRaw even when runtime TenantSqlGuard accepts the SQL. Retry queues use non-null due timestamps and an explicit retry-enabled flag so selection stays conjunctive with regular builder predicates; do not add allowlist exceptions.

33. Test files share helpers through dedicated support files, never require another *Test.php. Before testing a state-machine entry, inspect both the entry and its creation/transition capability paths; InteractiveWorld supplies Content library facts without foreign models. Ledger scripts decode/validate the complete JSON before writing and update the latest row while preserving historical records; new moved test rows include actual runner counts before the ledger preflight.

34. Cleanup (doctor prune --projects, builder cache, old logs) starts only after gate/test processes terminate. doctor refuses prune while an Edufy gate/test/probe/db argv is live; never prune concurrently with foreground suites.

35. Durable-run fault tests distinguish SQL rollback from a lost acknowledgment after commit. Fault hooks are one-shot, assert they fired and restore the connection dispatcher in finally. A terminal published/released inbox retires local retry markers without spending attempts or repeating Commerce/LLM; reconcile also clears markers left by older workers. Closing is a separate final unit after pending-row migration/debt, never implied by completing the crash-test batch.

36. A newly active HTTP operation needs both its WireKernel handler and an application route. Owner tests match every active operation against the router (non-empty set). `implemented_in` names the iteration (e.g. C4.2), not a unit suffix. Test credential changes must precede the first request in that test: a route may retain its controller/kernel instance across requests.

37. Before claiming real-package/provider acceptance, verify the actual repository/API/driver and required sandbox inputs. A registered fake or scripted provider is local evidence only. Record the exact unavailable source/error and ask for the missing external input early while continuing independent authorized work.

38. Event assertions filter the shared outbox by event name (local audit has its own facts); audit reads use the owner probe with a qualified tenant predicate. Rollback catch blocks never swallow assertion failures. Tests that commit use per-case clean run-owned resources. Revocation-driven media lowering must work when the external adapter is unavailable.

39. Preflight /workspace existence and writability early. If native permissions/sudo prevent creation and security.safe-dirs rejects container preparation, stop that preparation, preserve the hook, request the exact missing directory from the owner, and continue independent units. Use apply_patch for documentation mentioning shell-like flags (rule27).

40. Retiring a consumed operation updates its app consumes, current hybrid per-link contract lists, by_operation disposition, consumer-port metadata and closed-debt entry together. A1 source ledgers remain historical; broad old interface mappings cannot keep unused operations alive.

41. A Domain model trait depends on an owning module Contract for application orchestration. The Application implements it and the provider binds it; never add a Deptrac baseline pair for the new dependency. Remove obsolete baseline pairs when a port/callback is retired.

42. An explicit compat baseline must contain _shared directly; inspect compared_operations > 0 before claiming N/N-1 PASS. A missing-path exit0/nothing-to-compare is no compatibility evidence. Activated owner response arrays have typed items (positions strings, opaque IDs UUIDs), never inherited draft items:{}.

43. Before relying on a legacy draft-derived request schema, inspect opaque ID constraints. If a consumed reference is only type:string, validate its UUID in the adapter before IO; a scripted owner success cannot establish valid identity. Test invalid references and fresh withdrawal separately from owner outage.

44. Capability preflight traces both OwnerAdmission::require and native ServiceCatalog::requireCapability. A zero list is not proof against an untraced admission syntax; inspect the entry/provider chain. CI jobs that never started (e.g. account billing refusal, steps=[]) are external blockers, never failed business assertions or a reason to weaken workflow checks. A new static-arch rule also declares its file/tool/manifest inputs in ci-negatives positive-control copy; missing inputs must fail visibly.

45. Default fixture fields constrained UNIQUE within an owner/tenant use UUIDs or a guaranteed sequence, never a small random label pool. Fix the owning factory for every caller; repeat the failed scenario after the fix, not until randomness happens to pass.

46. A global manifest entry is not proof a capability is readable in a caller service catalog. Do not enable/distribute a foreign availability flag to repair a migrated consumer: its adapter must obtain current owner facts and fail closed on outage. Remove obsolete guards/declarations once the actual owner protocol replaces them, and test a missing owner separately from answered absence.

47. A single ledger insertion also gets a changed-line-count preflight. Preserve untouched JSON bytes: a raw value column includes the property name and is not indentation. Append a validated property at the original object closing line rather than reserializing a large index; assert the complete expected semantic document before writing.

48. An authorized D-wave forward disposition is blocked work with its exact owner decision and target; it is not an api implementation in a D iteration. Keep the B/C implementation validator. Select the exact approved operation IDs and preserve already working local snapshot/adapters outside that set.

49. Wire schemas retain the no-PHP/backslash check. Numeric patterns use [0-9] and [.] character classes rather than backslash escapes; validate schemas before running a use-case test. Do not weaken the guard for a pattern spelling.

50. Durable AI models without an automatic tenant scope (AiRunIntent/AiRunExecution) need an explicit qualified school_id predicate in test assertions as well as implementation queries. A count/existence assertion is still a tenant-protected read; never disable TenantSqlGuard to inspect it.
51. Negative fixtures that rewrite a source sentinel must assert a nonzero exact mutation count; a legitimate source-state change must never turn the fault injection into a silent no-op. Inject the forbidden state explicitly and retain the expected diagnostic.

52. Tests that commit real rows without an enclosing rollback must invalidate RefreshDatabaseState::$migrated at teardown, so the next case rebuilds its run-owned database even when it uses ordinary RefreshDatabase. Never clean up by bypassing live-intent rollback constraints.
53. When replacing legacy cross-owner schema assertions, inspect current owning migrations, keep local FK/self-reference checks with deterministic ordering, and assert external IDs remain opaque. Owner settings-seeding behavior belongs to owner tests; consumer snapshot tests cannot certify owner persistence.
54. When retiring a foreign SQL query or raw tenant bypass, shrink its exact baseline entries in the same unit and run static-arch before the service gate. Baselines must describe remaining source findings; do not enlarge them or weaken exact-match checks.
55. Owner migration round-trip tests run in both the narrowed application closure and whole-service integration. Remove/restore an optional same-service dependent FK only when its local carrier actually exists; always execute the owning migration round trip. Do not require an unrelated module to make a schema test green.

56. Every probe promotion records actual per-file JUnit runner counts from the canonical service wrapper. Source declaration counts and console PASS headers are not runner evidence, especially with datasets. Missing/empty/skipped/error/risky facts must not promote a row.

57. Probe section rewriting must handle the final top-level section and escaped quote/bracket text. Validate exact whole-document semantic equality before writing, and retain a regression on the final section. A serializer/preflight failure is not a test result; preserve the original ledger and run no promotion.

58. After moving settings to a local policy snapshot, preserve owning-module invariants that depend on enum ordering. Generic numeric-floor checks do not enforce AI autonomy enum floors; resolve hard-floor agent metadata before using an effective autonomy, with tests for every fixed confirmation floor.

59. Feature cases using a custom real-commit database trait must explicitly bind ServiceTestCase, so the harness does not also inject transactional RefreshDatabase. Preflight every public facade branch used by the file (confirm/reject/status are separate paths), not only the main runner.
60. Protected proposal effects authorize the initiator before idempotent terminal returns. Rejection must remain possible for that initiator after consent withdrawal; accepting a proposal still rechecks current consent/capture. Keep negative other-actor/repeat cases before enabling the owning capability.
61. Owner-local audit/outbox assertions use the service local carriers and normal tenant-scoped models or the owning port. Never relax the raw school-carrier guard or import Platform ORM to inspect lifecycle evidence.

62. Before starting a test command, fail the execution step if any required preflight report has an OFF native owner capability or no indexed use-case method. Printing the OFF list is not a stop. After scoped activation regenerate catalogs and validate fresh reports; explicitly bind the existing owner doubles for adapter facts. Disabled admission and native object/subject mismatch must refuse before provider IO, with behavior-level fault tests on run-owned resources.

63. Metadata/schema-negative tests must select the actual current owner schema and assert nonempty discovery before checking absence of forbidden columns. A hard-coded public schema can produce a vacuous pass in apps-per-service. Keep whereRaw out of module code/tests and filter catalog values through builder predicates or local pure checks.

64. A canonical deferred-only/skeleton companion module contributes zero executed files to probe, not a business PASS and not a failure of another module. Match service/suite/zero counts/expected exit before ignoring it; contradictory or missing execution facts must refuse. Tool static rules use the minimal runner expectation surface (explicit catch/assert for exceptions). Read saved run markers before replaying a log.

65. Owner-local invariant test scans name their nonempty fixture contexts and include populated positive plus injected negative facts. They must not depend on a foreign global lifecycle traversal, and a scoped test does not establish Platform-wide discovery/delivery. Preserve the separate blocked cross-service disposition.

66. Execution record counts come from saved JSON/log facts, including preflight method counts; do not retype them from memory. When correcting an accounting typo, preserve the actual test/gate evidence and use a documentation gate without repeating unchanged service suites.

67. Paged generators may repeat integer keys on each page. Normalize values before key-preserving collection/chunk operations, or guarantee globally unique keys; a two-page aggregate must prove that earlier rows are not overwritten. Financial reports consume all pages before returning, retain unknown attribution for unmatched/other-type references, and never read another school to resolve a task.

68. Pure cross-service source audits belong to the workspace runner. Parse metadata and native attributes without autoloading foreign business code; require nonempty declarations/production sources, retain an alias negative and separate runtime/physical acceptance. Static inputs must exist in the CI-negative positive copy.
69. Before ledger relocation, resolve and validate the latest section/index for every source file; historical rows can carry a different iteration. Validate all targets before any write and preserve historical rows. A preparation command with nonzero exit stops dependent gate/commit orchestration; a missing output artifact is not permission to continue.

70. Missing real providers stay unavailable: concrete fixture implementations must reject production use even when invoked directly. A facade selects/rejects its fake voice driver before consent/provider IO. Retain local fixture positives and direct/facade production negatives; a refusal test never establishes real provider or sandbox acceptance.

71. Local outbox enqueue never sets a business delivery/parent-notified marker. Only a confirmed owner receipt can acknowledge delivery; preserve that pending acceptance while splitting local persistence tests. Commit crisis state before optional generation and keep it independent from consent/generator success.
72. Inspect technical carrier migrations/optional columns before querying them; a generic carrier is not automatically a school carrier. Match actual event type/reference fields and preserve logical scope through transport separately. Missing transport scope must never be silently interpreted as platform.

73. A cross-tenant technical queue persists explicit producer origin independently of payload and worker context. Audit/K2 direct writers must preserve it too. Missing/unsupported origins stay retained; replay never infers platform. Test a real append binding and the runtime integration receiver; a fixture handler proves transport only. New additive column grants must tolerate the pre-migration schema and remain column-scoped.
74. Register each new native test in the ledger before the fast ledger check. Before probe promotion assert the exact pending target exists, and after it assert the target is moved with nonzero canonical runner counts; an empty probe call is zero evidence. Dependent ledger-edit/probe commands run in a checked subprocess that stops on the first failure.
75. Real-commit service tests use Edufy\Testing\CommittedDatabase on the marked disposable run database. Do not use DatabaseMigrations teardown to roll back migrations over committed unpublished business events, and do not weaken production rollback guards for fixture cleanup. Migration-specific tests may exercise down() explicitly on an appropriate empty fixture.

76. Owner decisions 2026-10-16: full-gate worktree location is host-configurable (the old /workspace path was Grok-specific); retain all isolation/copy/live-run/result requirements. Legacy no-intent credit discrepancies are audit/operator only, while automatic recovery uses durable reserve/capture/release. Future mirror CI and owner-deferred principal remain explicitly unverified/open; neither is acceptance.

78. Collect Git filenames with NUL-delimited output (`git diff --name-only -z` / `git ls-files -z`) and decode literal paths before staging. Validate each path exists or is a tracked deletion. Never parse quoted non-ASCII path display as a filename. A staging-only serialization fix reuses unchanged green preflight evidence; it does not rerun service tests or count a gate that never started.

77. Legacy null-school integration publications require explicit platform provenance before a handler or ACK. Enforce this at the fenced SQL read for N-1 receiver safety. Keep old producer APIs, reject contradictory new scope, never upgrade provenance on a duplicate, and verify real retained quarantine plus known-school compatibility.

79. Retirement of the last consumed contract changes its current API link to removed; an empty contract list is not an API disposition. Persisted no-mutation assertions compare two hydrated SQL snapshots, never factory attributes against database defaults/casts. Run dependent preflight commands with checked subprocesses or explicit fail-fast shell mode.

80. A stale timer is not proof of provider failure. Sweep locks execution -> task -> intent and retains unknown work without freeing its active subject slot or publishing failure. Test the public lifecycle action to reach its writer; direct FSM entry has a separate runner guard. Revisit already migrated timer-success assertions when fixing the owning lifecycle contract.

81. Test helpers have their own imports; an import in a required support file does not resolve a new constructor/enum name here. Before the runner, check changed-test executable class references with AST NameResolver plus service Composer classmap/PSR metadata and owning source/test declarations. A missing import must fail an injected negative. This is source analysis only: never load an app on an older host PHP; canonical tests still run through tools/bin/test on their service runtime. Session helper is optional evidence, not a canonical runner or a fresh-clone dependency.

Cancellation readiness: shared terminal guard, scoped63/63/493assertions; own reader flag activated after OFF preflight, no test under OFF. Preflight command used nonexistent tools/bin/static-arch and stopped before gate; corrected to existing tools/tests/static-arch/run.php after enumerating tools. Green suites were not repeated for this command-path failure.

Cancellation readiness gate g0908132707413 PASS: AI6/6/unit12/application+integration323/323,13deferred,DB skipped.

Cancellation readiness implementation c62835fcffc7b1d495d762161679c3caecb2e0aa; mirror SHA verified.

82. Before committing a JSON ledger, compare changed-line counts against its base; preserve original bytes with a targeted insertion and assert complete semantic equality. Do not serialize a large ledger with a guessed indentation.

TOOLS historical test discovery: receipt-schema all-service gate g0914312733059 stopped at Commerce, Billing130passed/3errors in each application/integration from the already-replaced foreign AI Inv78 source. Runner only deferred pending/blocked and erroneously executed replaced_by/obsolete history. Native AI replacement5/5 preserved. Partition now reports historical exclusions separately with zero passed credit; empty disposition refuses. Two actual workspace regression cases,29rules green. Receipt schema work temporarily stashed by exact own paths; unrelated deletion preserved. No service source was edited during gate.

83. Migration disposition must drive execution discovery: replaced_by and obsolete sources remain historical and contribute zero executed/pass counts, separately from pending deferrals. Verify the canonical owner summary exclusion and actual replacement runner facts; green ledger validation alone does not prove source selection.

Historical discovery gate g0921422774423 PASS: Commerce9suites/8passed/1no-tests/0failed; Billing130/130 and Marketplace80/80 in both contours. DB skipped. Pending24 unchanged.

Historical discovery implementation 862e3cc07d0c61acb4e68d6efe5e6998453bb527; mirror SHA verified.

Transport sender identity unit in verification: canonical RED g0925202797201 DB67passed/1failed, actual ai_runtime accepted a foreign notifications producer through13-argument append. Current code binds sender/event prefix/consumer aliases to owning runtime LOGIN from canonical module/service metadata, stores immutable publisher_role, and quarantines unproven legacy publication before receiver/ACK. All5/12/13 ABIs retained; schema receipt work stays in scoped stash. No dev database/provider or owner principal propagation changed.

84. A new technical SQL relation needs an explicit owning manifest entry in the same unit. Preserve strict V1/V5/V6 checks and private table grants; a correct runtime guard alone cannot certify complete schema ownership.

Sender identity gate g0931242837260 PASS, DB70/70/static29/0failed/errors; tests C13-C15 prove real LOGIN denials, ABI compatibility, legacy hold and no provenance upgrade. No service source changes or closing full. Pending24 unchanged. Receipt-schema stash remains to restore.

Sender identity implementation f05c6d56d7e4a56350587811f378d538cd3d90b1; mirror SHA verified.

Receipt schema restored by exact eight own source/config paths from scoped stash; ledger row merged structurally, original discovery fix and all later records preserved. Same bounded uuid_list source and canonical unit8/8/15assertions as before; new sender binding is now proven DB70/70. Resuming all15 serial gate for schema; initial g0914312733059 remains failed, not PASS.

Native crisis receipt schema gate g0935272860974 PASS:15services/110contours/96passed/10no-tests/4skeleton/0failed, DB70/70,contracts221/48,compat221/47/breaking0,static29. Native schema unit8/8,Notificationsunit12/application+integration20/20; AI323/323,pending24. Neither empty contours nor schema tests are business delivery PASS; native effect and AI consumer remain next.

Crisis receipt schema implementation a4dd2a9fd4097e07a44795156f192fc964e5a540; mirror SHA verified.

Native crisis inbox owner in verification: canonical target12/12,99assertions,0failed/errors/skipped; actual notifications_runtime fenced receiver, deferred custody then atomic native inbox/receipt/confirmation. Current Identity facts, all-parent contacts, no generation/money/external-driver dependency. Stable notify.route_event preserved for pinned recipients. First run11passed/1failed only from JSONB object key order; semantic object comparison fixed, parent lists still exact ordered proof. Preflight1/12/2 methods, three own flags activated after OFF reports; foreign shared Identity flag left OFF. Tool traces native ServiceCatalog calls (Admission helper only indexed for AI); native four-part capability names avoid collision with wire operation IDs in Clients. Closed debt and four current consumer metadata links updated with adapter. Source publisher is an explicit test fixture; no live owner acceptance. AI receipt consumer not implemented yet.

85. JSONB object keys have no order. Compare decoded object contents semantically while retaining exact ordered-list and typed ID assertions; never weaken parent proof or remove fields to match PostgreSQL serialization.

Native crisis inbox owner gate g1003312968667 PASS:Notifications6/6/unit12/application+integration32/32,0failed/errors/skipped,9deferred; schema unchanged DB skipped,static29. Next: generic carrier-intent down() currently drops saved custody/dedup state; protect it with a real migration negative, then AI receipt/source binding. Pending24 unchanged; no closing/full or live acceptance.

Native crisis inbox implementation 7ee34793180b0d1eaa10671f078aa64e2fa48a6a; mirror SHA verified.

Generic carrier intent schema rollback guard in verification: canonical RED1passed/5failed (old down() discarded all5 saved states); GREEN6/6,32assertions from installed synchronized package migration. Empty carrier actually down/up, retained rows and fence columns verified unchanged before any DDL. Generic technical guard only, no business state in chassis. First README patch used an unverified heading and was rejected before mutation; actual source refreshed and exact heading used. Pending24 unchanged; AI receipt application remains next.

Carrier rollback follow-up: first service/schema gate g1015153011161 passed6/6 andDB70, but source review found a check/drop race. New actual second-connection insertion after the empty-check snapshot committed and was discarded (focused RED0passed/1failed, l39e846694f). Fence migration now locks inbox/intents/outbox in a transaction before the check and DDL. Canonical scoped GREEN7/7,35assertions,lcbdda77980; physical ingress blocked with exact55P03, empty round trip still works. Rerunning affected service/schema checks due this new correctness input; old gate is not final evidence for changed source.

86. Empty checks before destructive schema DDL must fence concurrent ingress in the same transaction. Test a second connection inserting after the check snapshot; only an exact lock refusal is evidence. Retain existing state checks, empty round trip and actual pre-DDL data conservation.

Carrier intent rollback final gate g1031363055845 PASS:Notifications6/6/unit12/application+integration39/39,0failed/errors/skipped,9deferred; DB70/70/static29. Target7/7/35assertions, includes physical second-connection ingress fence. Pending24 unchanged, no closing full. Next AI receipt source binding and application.

Carrier intent rollback implementation a42b7563973d1eb6c0bb4c30bdcd62b65a2c5292; mirror SHA verified.

AI crisis receipt component checkpoint: canonical scoped25/25,129assertions
(receiver14, binding migration7, existing fork/order4),0failed/errors/skipped.
New own receipt handler flag activated only after OFF preflight; source6 and
detector1 indexed methods already ON, no foreign tables. AI now binds exact
school/source at detection; fenced receipt validates source/crisis/student/school,
sets receipt reference and AI observation time once. Legacy raw timestamps do not
certify delivery. Additive own schema backfills only unambiguous explicit outbox
origin and refuses rollback over used references. No foreign owner IO in receiver.
First scoped run9passed/15errors/1failed: school policy fixture missing and raw
SQL timestamp string normalization. Seeded exact school snapshot and compared
same timestamp instants; subsequent25/25. Registry formatting/ledger preparation
assertion stopped before mutation; actual compact handler anchor then used,
whole-document semantic equality checked. An accidental non-fail-fast shell ran
ledger before new rows were registered (2missing); subsequent checked sequence
registered both actual runner facts and passed554files/0violations. Static29green.
Pending24 unchanged; service/schema gate next, no closing full or live acceptance.

AI crisis receipt final gate g1056543127898 PASS:AI6/6/unit12,
application+integration344/344,1504assertions per contour,13deferred;
DB44/44 (selected AI schema plus generic controls),static29rules,
contracts221/48,compat221/48/breaking0. Earlier all-service DB70 is separate.
Preflight Deptrac refused the new Application→Infrastructure admission dependency;
native ServiceCatalog replaced it, fresh2method/ON report passed and final suites
verify changed source. Initial compat used unsupported --base spelling (zero
comparison); corrected --base-dir with _shared, actual221operations before gate.
No baseline/architecture gate weakened. Pending24; no closing full or live acceptance.

AI crisis receipt implementation b85ac8792630722b77bd2a278389c7222d7413b7; ordinary mirror push and exact remote SHA verified. Owner requested stopping after this completed component checkpoint and preparing grok/CONTINUE.md; no next functional unit begun.


87. Crisis reads authorize from a minimal id/student/source projection before loading transcript/private fields. Current actor membership/stakeholders decide access; actorRole is audit context only. Exact school scope must match the request. Durable sensitive-read audit precedes the full read; test audit failure and revoke after a successful read.

C4.2 crisis object access: gate g1122223445283 PASS,AI6/6/unit12/application+integration348/348,13deferred,DB skipped. Canonical target5/5/62assertions,l94339cc110; root CrisisReadAudit -> executed native target. Pending23(ai13/root4/commerce5/school1). Native policy activated after OFF preflight; foreign flags unchanged. Metadata-only authorization and durable audit-before-full-read proven. Component doubles are not live Identity/School delivery. First fixtures failed source XOR, then real audit rejected an outer transaction; factual refs and CommittedDatabase repaired the harness. Preparation alias/hook refusals recorded; python3 + checked shell + host Pint + apply_patch used. No closing full/review acceptance.


88. Real owner fixture apps need their own guarded storage, selected runtime credentials, synced vendor and full native bootstrap. Symfony Process merges the environment: unset in a supplied array does not remove a parent variable; explicitly clear narrowed provider-list overrides. Verify both application and integration contours. Mandatory inapp preference constraints remain active in all fixtures.

# C4.2 — native crisis contour через реальные owner apps, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

Исходный CrisisContour перенесён на реальные отдельные Identity/School/Notifications runtime apps. AI local outbox -> actual relay -> Notifications durable intent -> current Identity/School HTTP facts -> committed inbox всех двух legal parents -> actual Notifications outbox/relay -> AI first receipt. Никакого TransportPublicationFixture или прямого listener call. Доказаны missing-consent/failed optional task independence, disabled external preferences, bounded transcript, duplicate/revoke/recovery, current object permission и durable read audit. Root INV27 теперь проверяет настоящий receipt вместо устаревшего enqueue-as-delivery. Read-audit unit 1d534ef7 ранее запушена, remote SHA проверен.

Gate g1143303540957 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 352 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 352 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- identity/Identity/unit: 0 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- identity/Identity/application: 83 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- identity/Identity/integration: 83 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- notifications/Notifications/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- notifications/Notifications/application: 39 passed, 0 failed, 0 errors, 0 skipped, 9 deferred.
- notifications/Notifications/integration: 39 passed, 0 failed, 0 errors, 0 skipped, 9 deferred.
- school/Timetable/unit: 0 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Timetable/application: 15 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Timetable/integration: 52 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Journal/unit: 10 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Journal/application: 144 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.
- school/Journal/integration: 144 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.
- school/Analytics/unit: 6 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Analytics/application: 34 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Analytics/integration: 34 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/unit: 7 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/application: 31 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/integration: 31 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/unit: 11 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/application: 141 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/integration: 212 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Native own session scope and asynchronous CloseSession repair in separate units; remaining21pending, then authorized wave C to C6.2 review package. D не начинать.
Предел: Live proof относится к одноразовой PostgreSQL, actual runtime LOGINs и локальным HTTP testing credentials; не production deployment или нагрузочный SLA. Moderation->AI user/deferred principal остаётся owner-deferred; original root prescreen/fork obligations не объявлены выполненными. Real LLM/voice/Commerce sandbox и SocKit по-прежнему отсутствуют. Closing full и exact-head green CI не подтверждены.
Results: grok/results/C4.2-native-crisis-contour.json.


89. Even inside one native service, an owned subject must be resolved from its actual model before money/work admission. A client supplied school/student/correlation is not owning evidence. Test the public runner refusal before reserve as well as the direct scope resolver; keep actor authority as a separate obligation.

# C4.2 — проверка owning session перед run admission, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

ResolveSubjectScope больше не принимает AI-owned ai_session как opaque foreign subject. Разрешает actual tenant-scoped AiSession, проверяет school/student и optional external-session correlation, выводит отсутствующий student из собственной записи. Публичный StartAgentRun отклоняет mismatch до Commerce reserve и создания task/intent. Кризисный live-контур 60f67443 запушен, remote SHA проверен.

Gate g1152153593254 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 358 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 358 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Stable run operation/request binding, durable session initiator/closure and finalize-once after known settlement/current consent, then remaining pending C4.2.
Предел: Это проверка owning subject, не доказательство actor authority или async closure. Durable initiating-actor custody, stable operation id и finalize-once ещё предстоят. Owner-deferred principal и отсутствующие real providers не изменены. Closing full не запускался.
Results: grok/results/C4.2-native-session-scope.json.


90. Durable run identity binds the full native admission body and survives both terminal tasks and lost caller commit ACK. An omitted key cannot adopt identified active work. Private SQL functions need exact ownership entries too; keep V1 strict. Migration helper functions must tolerate migrate:fresh preserving routines. Physical SQL negatives may use the guarded run PDO to reach the DB constraint while leaving application guards unchanged.

# C4.2 — durable run operation и immutable request binding, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

AgentRunRequest принимает optional native operationId и canonical immutable body fingerprint. Task хранит unique operation/hash pair, SQL не позволяет rebind; used binding блокирует rollback. Paid intent сохраняет тот же operation и fingerprint до reserve. Replays находят queued/terminal task; unknown reserve и lost admission commit ACK продолжают ту же работу. Interleaved callers сходятся на одной task/execution/intent; unkeyed request не присваивает identified active task. Legacy callers сохраняют nullable behavior. Function/trigger зарегистрированы у AiCore, без новых foreign grants или публичного API. Предыдущая native session scope единица6ee4d7a3 запушена, remote SHA проверен.

Gate g1212263686527 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 375 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 375 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Current consent authorization before local profile locks, then durable session initiator/closure and finalize-once after known settlement. Remaining21pending C4.2, no wave D.
Предел: Commerce/LLM в paid component tests остаются явными doubles; interleaved admission не заявляется как параллельный multi-connection load test. Physical unique/rebind checks выполнены под actual ai_runtime. Это prerequisite, не готовое async закрытие сессии. Initiating actor/closure custody и finalize-once ещё не реализованы. Owner-deferred principal, отсутствующие providers, closing full и green mirror CI не изменены.
Results: grok/results/C4.2-native-run-operation.json.


91. Current owner authorization must precede local SQL locks. A prepared context value is not authority: reauthorize each write, bind the exact subject/scope, and retire in-memory operation authorization in finally. Nested local writes can share only the active exact operation. Remove stale transitive Deptrac baseline entries after changing a model trait; verify normalized Pest filters with actual file counts.

# C4.2 — current profile facts до локального SQL-lock, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

PersonalArtifactWriter читает текущие consent/erasure facts до локального lock, затем выполняет одну atomic AI write operation. Вложенные model/repository writes используют только exact student/school текущего callback; authorization удаляется в finally и не сохраняется между операциями. PreparedKnowledgeRun содержит context correlation, не grant; content preparation вне SQL и scope закреплён. Public profile write отказывает при чужой внешней транзакции до owner IO. Убрано silent missing-scope -> platform fallback. Четыре затронутые fixture files переведены на CommittedDatabase; их исходные business assertions сохранены. Предыдущая run operation единица1556aed2 запушена, remote SHA проверен.

Gate g1227503816411 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 380 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 380 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Durable local session initiator/closure request; worker admission/finalize-once with known settlement/current consent. Repair remaining task settlement owner reads separately; continue remaining21pending to C6.2 review package.
Предел: Current consent/erasure facts являются explicit component doubles. Это не Platform global lifecycle acceptance, не cross-service atomic revocation и не actor authentication. Task payload settlement consent path пока отдельно содержит remote reads под локальной транзакцией; этот unit закрывает profile/model writes и не утверждает глобальный no-IO-under-lock PASS. Async session closure ещё не готово; pending21, owner-deferred principal и отсутствующие providers не изменены. Closing full не запускался.
Results: grok/results/C4.2-profile-authorization-before-lock.json.


92. FSM policy receives the actual actor separately from payload; persist it at creation and compare before idempotent returns. Durable close records local facts before worker IO. Immutable custody must protect recovery/rollback and fix cost at committed end time. Parse capabilities --enable as JSON plus CLI status, then verify fresh post-enable paths; dependent shell work must use set-e.

# C4.2 — локальный durable session close и инициатор, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

StartSession сохраняет initiator из trusted FSM argument. Public close/abort и FSM policies проверяют saved actor до active/idempotent terminal effects; payload actor не authority. Console expiry использует null actor. Close больше не вызывает генерацию, Commerce, output или profile под FSM lock: один operation/snapshot/end time атомарно со status. Fixed end time сохраняет media cost при recovery. Неизвестный legacy actor или unbound task остаются operator work. SQL защищает immutable actor/closure/request/task custody, unresolved deletion и used-schema rollback; новый actor проходит K1 без foreign FK. Предыдущая профильная единица a082c073 опубликована и SHA проверен.

Gate g1244253981058 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 387 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 387 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Repair task result consent/erasure reads under settlement locks, then durable session worker admission/finalize-once. Continue21pending and C4.3/C5.2/C6.1/C6.2; no D/self-acceptance.
Предел: Это локальная object/initiator binding, не end-user authentication и не deferred School/Content/Moderation principal protocol. Worker admission/finalization ещё не реализованы; исторические SessionLifecycle/SessionBilling и остальные21pending не закрыты. No global lifecycle or provider sandbox acceptance; closing full not_run.
Results: grok/results/C4.2-durable-session-close-intent.json.


93. Confirm money separately from personal output authorization. Read current owner facts outside settlement locks, then carry only the active exact student/school operation into local finalization. Keep confirmed capture through consent refusal and bounded local recovery; never manufacture release/recapture. Derive DB scope/count from actual db.log, not a preceding gate.

# C4.2 — current personal output facts до settlement locks, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

AiTaskRunWriter пишет personal lesson_summary/recommendations output через exact current PersonalArtifactWriter operation. SettleRunExecution авторизует локальную финализацию после capture вне SQL locks и повторно проверяет весь settlement state под lock. Unknown/rejected/current revoke не запускают owner IO под SQL. Confirmed capture сохраняется при отказе записи; bounded local recovery не release/recapture. Backoff/operator rows не получают новый grant. Удалён ставший лишним Deptrac exception. Предыдущий session custody commit3cd14f01 опубликован, SHA проверен. Исправлена запись предыдущего DB scope: фактический g1244253981058 all-owner schema70/70, а не44/44.

Gate g1251314015395 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 389 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 389 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Implement native durable session worker admission and once-only finalization, preserve original lifecycle/billing assertions with real worker steps; continue pending21 and C4.3/C5.2/C6.1/C6.2. No D/self-acceptance.
Предел: Owner consent/erasure/Commerce/provider facts в этих tests — explicit component doubles. Не заявляется live wire или real LLM sandbox acceptance. Current grant — observed operation fact, не atomic co-commit/revocation с другим owner. Global Platform lifecycle remains unavailable by owner decision. Durable session worker/finalization и21pending ещё не закрыты; closing full not_run.
Results: grok/results/C4.2-personal-settlement-before-lock.json.


94. Durable session closure must save one immutable request before reserve, bind actor/student/school/task/body, and finalize local effects with a marker after known settlement. A unique lease claim fences stale workers even when failed-attempt counters are reused. Lost commit ACK must observe the committed marker. Preserve system attribution for expiry separately from initiating-user correlation. Read exact tenant SQL rules before choosing query syntax; bounded conjunctive queries need no raw/or exceptions. Ledger edits must target unique full objects and assert complete semantic equality.

# C4.2 — durable async session closure — checkpoint по просьбе владельца, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

Native ai:sessions:process <schoolId> сохраняет immutable request/estimate до reserve, восстанавливает один task по стабильному operation ID, fences stale claims уникальным claim UUID и ограничивает failed attempts. LLM остаётся в отдельном ai:runs:work. Finalizer требует exact actor/student/school/session/task/body, known published completion и current paid grant/personal consent вне SQL. Prepared content/profile facts вне locks; local profile, safety/audit/crisis outbox и marker атомарны once, включая lost commit ACK. Pending close отдаёт пустой output; finalized read перепроверяет consent и safety. Expiry close event — system, saved user остаётся run correlation. Перенесены исходные SessionLifecycle6 и SessionBilling1 на настоящие committed worker steps; foreign ORM заменён explicit port facts. Pending21→19. Предыдущий a2c3f6de опубликован и SHA проверен. Владелец теперь явно попросил закончить текущую часть и дать промпт новой сессии; это checkpoint, не закрытие C4.2/C6.2.

Gate g1316465581 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 409 passed, 0 failed, 0 errors, 0 skipped, 10 deferred.
- ai/AiCore/integration: 409 passed, 0 failed, 0 errors, 0 skipped, 10 deferred.

Pending C4.2=19: {'ai': 10, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Новая сессия: first repair StartSession media/consent/content reads before FSM transaction with current native facts and caller-transaction refusal; inspect exact affected tests before edits. Затем remaining19pending, including real owner paid contour and exact deferred-principal/global-lifecycle dispositions, C4.3/C5.2/C6.1/C6.2 review package. Не повторять уже завершённые crisis/native run/profile/settlement/session units. D и self-acceptance запрещены.
Предел: Это native AI component proof; не live Commerce/Identity/Content acceptance и не real provider sandbox. Existing fake production denial сохранён. Saved initiator — owning object correlation/control, не end-user authentication и не выбранный cross-owner principal protocol. School/Content/Moderation→AI principal остаётся deferred by owner, dependent commands closed. StartSession::createFromTransition всё ещё выбирает media mode через current owner ports под FSM SQL; следующий отдельный repair не начат. Нельзя заявлять глобальный no-owner-IO-under-lock PASS. Global Platform lifecycle/erasure traversal по решению владельца недоступен до D2.1; component doubles не закрывают его. C4.2 in_progress,19pending; C4.3/C5.2/C6.1/C6.2 и review package не завершены, closing full not_run, D не начата. Exact-head green CI не подтверждён; last known mirror Actions billing refusal не проверялся повторно.
Results: grok/results/C4.2-native-session-closure-worker.json.


## Static review C repair checkpoint — 2026-10-16

F01/F13/F14/F17 verified by g162716137733 (15 owner suites, isolation15, DB70). F02/F04/F10/F12/F18 remain partial; all18 dispositions and exact evidence/limits are in results/review-C-static-remediation-2026-10-16.json. C4.2 pending19 unchanged. Next F04 generic result authorization/binding; do not mistake current Government-only K2 repair for the shared kernel fix. No C6.2 or wave D acceptance.

F04 generic replay follow-up: package wire20/881 and owner Files6/88, Moderation7/72 verified; gate g164735239378 all15/isolation15/DB70 PASS. Canonical actor binding/current result permission precedes replay, no repeat effect, denied attempts retain original outcome. F05 durable atomic registry is next, beginning with Commerce local-only effects.

F05 Commerce atomic registry: guarded SQL callback adapter + bil_wire_commands, runtime7/59 including actual kill/parallel workers; gate g172742397870 all15/DB70 PASS. F05 remains partial for other mutable owners; never put owner IO under registry lock. Independent A01 helper name leakage recorded for next session per owner.

## Static review F06 — completed 2026-10-16

School/report manual signal + authenticated E1 + current Identity/School staff native inbox. Uses existing notify.route_event key, separate category from AI parents. Only accepted report row is seeded in actual contour; complaint actor admission has separate FSM component coverage. Gate g181816580582 all15/isolation15/DB70 PASS; scoped10 cases/76assertions. Next small F05 Notifications/Platform local handlers. A01 remains deferred.

## Static review F05 — Notifications/Platform completed 2026-10-16

Current local-only wire commands use PostgreSQL receipt/effect transactions; runtime restart/conflict/rollback/lost-ACK probes6/69assertions passed. Existing lifecycle5/25 and full Platform102/581 retained. Gate g185647758589 all15/isolation15/DB70 PASS. Remaining F05 mutable Files/Moderation/School require IO preparation. Session stops here per owner. Next session ONLY F08a, rules in review-C-static-execution-rules.md.
