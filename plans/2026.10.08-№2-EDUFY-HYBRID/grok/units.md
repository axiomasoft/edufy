# Units (≤25 min each: one operation/contract + tests + `--only` gate + push)

## Pre-gate checklist (every unit)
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
11. Before slicing an item: count its `pending:<ID>` ledger rows and group them by shared failure cause (ledger note cause, or one probe run with the rows flipped locally); slice units by cause (one shared fixture/double fixes a whole group), not by file list. Pre-slice counts: see "Pre-slice by cause" below.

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
  - U8a Billing test support without foreign models: Ledger/Payments support.php use SchoolOrg School (52 errors) and AiCore AiAgentsSeeder (45) → opaque school id + agent catalog double; then Billing Ledger/Invariants batch.
  - U8b Billing webhooks/payments/reconciliation (processwebhookscommand console cap, platform data_lifecycle_registry port double, SetScopeLevelsSeeder → BillingPolicy) + concurrency workers (boot apps/commerce like AuthorPayoutConcurrency).
  - U8c Marketplace Acceptance/PlatformEconomyCompliance/Inv97/LifecycleRegistryCoverage (Identity User, Files File, ai_tasks FK reference, module paths relative to apps/commerce).
  - U8d records: results/C4.1.json, status → C4.2, ledger c4_1_units → c4_1, proposals, detached --full in /workspace/fullgate.

## C4.2 — AiCore durable paid execution
(Consumer tests use `Edufy\Wire\Testing\ContractDouble` for commerce; same for C4.3/C6.2 skeleton clients.)
- U1 remove Billing Application/Eloquent imports; intent table with operation_id + consent/data refs.
- U2 reserve via commerce client after local commit; timeout → status/reconcile.
- U3 durable dispatch; LLM outside HTTP/SQL locks; uncertain result persisted.
- U4 capture/release persisted transitions; result hidden until capture.
- U5 compensation/reconcile with retry + operator-needed.
- U6 AI proposals accepted by owners via commands (no Journal/Content writes); tutor fixtures + Inv60/SocraticGate tests.
- U7 crash/lost-reply tests, ledger, records, detached --full.

## C4.3 — ContentStudio/Library publish gates
- U1 Files/AI/commerce owner clients in content (remove foreign modules).
- U2 moderation request bound to hash/revision/policy; revision change invalidates approval.
- U3 publication local tx + audit/outbox; publish/withdraw facts versioned.
- U4 paid delivery after current entitlement.
- U5 embeddings owner schema (Library honest skeleton status moved to U6 records).
- U6 Library skeleton status + AI→commerce→content case (uncertain capture ≠ publication), KB invariants 61/62, records, detached --full.

## C5.2 — Community Social/Messenger + real packages
- U1 fetch axioma-studio/sockit, pin in private-packages.json + apps/community lock, together with SockitSocialDriver on its actual API (first usage); production forbids fake driver.
- U2 Chatom adapters; mandatory verdict before publish (revision-bound).
- U3 identity/membership/consent/files over contracts; realtime per profiles.
- U4 report/cascade/crisis through packages; AI outage keeps crisis routing.
- U5 image inventory/boot, records, detached --full.

## C6.1 — Showcase/public projection
- U1 publish-fact intake schema (minimum public fields, private field rejection).
- U2 revisions/tombstones; late older publish doesn't undo newer withdraw.
- U3 rebuild generation/checkpoints/catch-up, freshness/expiry.
- U4 authoritative owner validation for critical output; outage closes it.
- U5 independent public HTTP/storage/grants, records, detached --full.

## C6.2 — Admin BFF
- U1 modules/admin/Backoffice skeleton: audience/session/CSRF, zero business DB, with the first owner discover client (navigation) so its wire dependency has a usage.
- U2 commands via identity/school owner APIs (actor/reason/idempotency).
- U3 commands via commerce/content owner APIs + owner-down handling (no direct SQL).
- U4 image inventory (no foreign routes/models/providers), CapabilityUnavailable disposition sweep.
- U5 records, detached --full, Codex review package.

## Pre-slice by cause (ledger counts 2026-10-15, no fixes yet)
Cross-cutting first: `Platform\Database\Seeders\SetScopeLevelsSeeder`/`DatabaseSeeder` (platform settings seeding) blocks 52 rows (C4.2 36, C4.3 13, C5.1 3) → one shared platform-policy snapshot fixture per service (as BillingPolicy in C4.1); `SchoolOrg School` / `Identity User` models block ~25 rows (C4.2 2, C4.3 ≥5, C5.1 4, C5.2 7, C6.1 3) → opaque ids + owner doubles (IdentityWorld pattern).
- C4.2 (66): 36 platform seeders; 7 relocation-only (target AiCore tests / tutor fixtures EvalTutor/Inv60/SocraticGate); 2 ai.platform caps + School; ~21 cross-service notes (ai+moderation+notifications, identity fixture).
- C4.3 (46): 13 platform seeders; 6 relocation-only (ContentStudio tests); 5 Identity User; ~21 cross-service (content+identity[+school], content+platform); 1 PipelineSupport path.
- C5.1 (9): 3 platform seeders; 3 School; 1 Identity User; 1 identity fixture; 1 moderation.application caps.
- C5.2 (33): 7 Identity User/School models; 14 community+identity[+school]; 2 community+school; 1 community caps; rest identity fixture/A2 owner schema.
- C6.1 (8): 3 School/User models; 4 cross-service public/community/moderation/platform scenarios (D-wave candidates); 1 enrollment requests.
- C6.2: 0 rows.

