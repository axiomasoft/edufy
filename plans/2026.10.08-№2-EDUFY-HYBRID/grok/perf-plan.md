# Gate/test performance plan (2026-10-15, C4.1)

## Measurements (storage/hybrid/*/gate-*.log, 38 runs; box: 8 CPU, 15 GiB, Docker 26.1 **vfs** on overlay root)

| Step | before (--only, avg) | cause | after |
|---|---|---|---|
| db (clean install) | 697 s (n=11) | 15× `composer install` ≈ 45 s each (rm vendor/edufy + mirror + optimized autoload on vfs); migrations+catalog only ~16 s | rsync sync ≈ 0.4 s/app → est. ~30 s (to confirm on the next schema unit); skipped without schema change vs pushed |
| negatives | 207 s (n=20) | ran on every --only because tools/ changed anywhere in the iteration | only for tools/CI changes since pushed ref (154 s when it runs) |
| isolation-<svc> | 55 s | install_app 44 s + phpstan ~8 s | 5 s |
| locks | 50 s | lock-branch-independence probe because a composer.lock changed in the iteration | 4 s (probe only for changes since pushed) |
| container start | 4–5 s per `compose run` (vfs copies the 641 MB image) | ~10 calls/run | one tools container per run (`docker exec`) |
| static-arch/contracts/pint/deptrac/ledger | 13/8/6/5/3 s | — | 10/1/4/1/0 s |

Unit gate `--only=commerce`: 1024–1040 s (C4.1 U1a–U4) → **177 s** with tools changes (negatives) and an
estimated **~30 s** for a code-only unit, **~60 s** with a schema change (db). Composer cold install measured 44.5 s,
no-op install 23 s, dump-autoload 5.7 s, container start 5.5 s.

## Ranked plan (saving / effort / risk / weakens checks?)

1. **DONE bf551895** vendor rsync instead of composer reinstall for --only/local (export-ignore + archive.exclude aware;
   lock sha marker; package composer.json change → real install). ~600 s/schema unit, ~40 s per install_app. Low risk:
   byte-identity verified against fresh mirrors of all 15 apps (0 diffs). No weakening: --full keeps fresh installs.
2. **DONE 36cb8060** one tools container per gate run (`EDUFY_GATE_REUSE_TOOLS=0` to disable): ~5 s × ~10 calls. Low.
   Lock probe vs pushed ref for --only: ~45 s. No weakening (--full/base runs unchanged).
3. **DONE 8978fd9c** negatives on --only only for tools/CI changes since pushed ref: ~200 s on most units. --full always.
4. **DONE 23f0c8b6** db trigger: catalog changes only via data-ownership.json (capabilities.json no longer triggers).
5. Postgres template/snapshot for --only — **not worth it**: migrations are ~16 s of the db step; PG already on tmpfs
   (fsync is a no-op on tmpfs; `fsync=off` would save <2 s). Not implemented.
6. Pest `--dirty`/coverage selection — **not applicable**: --only runs no suites (isolation only); local runs are
   already filtered by `tools/bin/test <service> [filter]`. Pest 5.3.1 + paratest installed: `--parallel` for --full
   suites (suites-school 250 s, content 445 s) needs per-process DB (TEST_TOKEN databases) — est. −40 % of --full suites,
   medium effort/risk (shared-schema tests, pcntl concurrency tests). Proposed for C5 tooling, not done.
7. Negatives internal parallelism (two phpstan school runs, deptrac copies) — ~70 s when tools change; medium effort,
   touches the test-of-tests; deferred.
8. Docker storage driver vfs → fuse-overlayfs (package available 1.14, /dev/fuse present; /var/lib/docker is on an
   overlay root so overlay2 is not possible): faster container start and less disk. **Not safe here**: restarting the
   shared dockerd kills other agents' containers and requires re-pulling/rebuilding all images. Needs owner window.
9. Parallel per-service gate steps (--full isolation/suites): ~2× on 8 CPU, but "never two gate/suites in parallel"
   rule and 15 GiB RAM; only after (6). Not done.

## Unit lookahead (C4.1–C6.2)
- With a code-only unit gate ≈ 30 s and schema unit ≈ 60 s, units no longer need to be merged to amortize the gate;
  keep one concern per unit. Records + detached --full stay a separate last unit.
- Skeleton/consumer services (C4.2 AiCore, C4.3 content, C6.2 admin): use `Edufy\Wire\Testing\ContractDouble`
  (success/reject/unavailable/timeout/stale/duplicate) as the shared test double for commerce/owner clients instead of
  per-module fakes; first unit of each iteration adds the double fixture together with the first client usage.
- C4.3 U5 (Library honest skeleton status) is records-only → merge into U6.
- C6.2 U2/U3 split by owner (identity/school vs commerce/content) rather than "batch 1/2", so a unit touches one
  owner contract set.

## Docker storage driver switch — stopped before restart (2026-10-15 07:05)
Baseline: vfs, 6 images, `compose run` start 3.8–4.2 s; C4.1-U5 `gate --only=commerce` 26 s (code-only estimate held).
Blocker: the shared dockerd also runs `vaulter-mysql-local` (mysql:8.4, created 06:31, **no volumes/bind mounts** —
its data lives in the vfs writable layer). Restarting dockerd on another driver stops it and hides its data; pruning
/var/lib/docker/vfs would delete it. Owner rule "never touch dev DB" → switch not performed. Options: owner dumps or
moves that DB to a named volume first (volumes survive a driver change), or confirms it is disposable; then:
daemon.json `{"storage-driver":"fuse-overlayfs"}` (apt fuse-overlayfs 1.14; overlay2 on the overlay root is not
supported), restart dockerd, hello-world, rebuild edufy/base + edufy/tools:local, re-pull pgvector, prune vfs.

## Docker storage driver switched to fuse-overlayfs (2026-10-15 07:30, owner-approved)
- overlay2 tested first: kernel refuses an overlay upperdir on the overlay root → fuse-overlayfs 1.14 (apt, conffile kept).
- `/etc/docker/daemon.json`: `{"storage-driver":"fuse-overlayfs","group":"box"}` (dockerd is started as `sudo dockerd`,
  no systemd; the socket group keeps the box user's access). hello-world OK; edufy/tools:local rebuilt (188 s),
  pgvector re-pulled; edufy/base is built on demand by tools/bin/image.
- Container start (`compose run … true`): 3.8–4.2 s → 0.5–0.65 s. `gate --only=commerce`: 26–28 s → 25 s (already
  amortized by the shared tools container; larger effect on --full/suites with many `compose run`).
- Disk: /var/lib/docker/vfs (30 GB) removed after the new driver worked: 58 % → 33 % used (81 GB free); the new
  driver holds 2.7 GB. vaulter-mysql-local (disposable per owner) was recreated by its owner on the new driver.
- Rollback: daemon.json `{"storage-driver":"vfs","group":"box"}`, restart dockerd, rebuild images.

## Optimization review log (one line per unit)
- C4.1-U6b: pint failure found only at gate → automated: `tools/bin/test` pint fail-fast (done 89aa86d8).
- C4.1-U6c: capability chain discovered per test run → `capabilities path` follows state-machine closures (done 89aa86d8).
- C4.1-U7: K1 stub copied per service; 3 iterations to get transaction-safe → shared tools/testing double + `k1-real` group (done 88ba309c); next: worker bootstrap helper shared (copied 2×).
- C4.1-U8 probe: closing attempted before counting pending rows → Step 0 pre-flight made mandatory; next: `tools/bin/ledger probe <ID>` to flip/run/restore automatically (manual tm.py loop today).
- C4.1-U8a: capability ids → Class::method mapping scripted ad hoc (/tmp) → next: `capabilities enable-from-log <file>` subcommand.
- C4.1-U8a: per-file PASS/FAIL extracted by hand from the probe log → next: probe tool prints green/red files and flips green ones itself. Gate 26 s.
- tools unit (probe + enable-from-log): first probe run found AuthorVerificationTest green but still pending since U5 (missed by hand-reading logs) → automation pays off immediately; 33 s per probe.
- C4.1-U8b-1: probe reported "0 red, all not-run" when pint stopped the run → probe now fails loudly with the log tail (fixed); enable-from-log needs 2 passes (chains surface one layer per run) → next: loop enable+probe until no new cap.
- C4.1-U8b-2: commit missed ledger+manifest (path-limited git add); caught by hand before push, amend + regate → gate now fails on unstaged record files, probe --apply stages the ledger. Gate 32 s.
- C4.1-U8b-3: 3 probe passes per unit just to discover path/import breakage of copied worker boot (base_path→apps/<svc>, Tests\Support namespace) → next: shared ServiceWorker::boot in packages/testing + a lint that flags base_path("modules/…") in module tests.
- C4.1-U8b-4: a module-relative path off by one level made GrantsTest pass vacuously (risky, 0 assertions) — probe reported it "not-run", caught → next: probe/test treat risky tests as red with the test name.
- tools unit (no vacuous pass): verified with a deliberate zero-assertion test → Billing "failed 1, exit=1"; risk: other services may have latent risky tests — surfaced by the U8d --full.
- tools unit (02acf5b0 + guard): gate negatives killed at 1800 s under load ~190/8 cores (foreign runs) and an old explicit base 92fe0639 pulled 249 paths into the diff → overload guard (wait ≤5 min, exit 75), per-case 120 s watchdog in negatives, routine uses the default base (last pushed head).
- tools unit (ServiceWorker::boot): 6 copied boots → one packages/testing class; commerce/platform/identity/school local tests green (195 s); packages/ change widens the gate to all impacted services.
- C4.1-U8c: capabilities tool skipped classes declared as the 2nd+ class in one file (LiveSessionErasureHandler) → tool now indexes every declaration; enable-from-log needed 2 passes again (erase→tombstone port) → next: probe --enable-loop.
- C4.1-U8c-2: pre-flight missed 3 root tests/ rows pending:C4.1 (probe filtered modules/<svc>) — found only at closing → probe now lists pending:<ID> rows outside modules/<svc>; also BillingPerimeterModelList src used base_path(modules/…) (fixed, package-relative).
- C4.1-U8d: closing records + recount by script (rule 20) in one unit; detached --full started.
- C4.2-X1-ai: 1 load-fatal file aborted the whole AiCore run (probe now isolates it); carrier tables vanished for later tests after a DatabaseMigrations rollback threw (ServiceTestCase resets the flag in finally); --full #1 died on missing tools/vendor in the fresh worktree (gate installs it first). 150+13 seeder failures → 0.
- --full #2 (g1038093859068) failed at negatives: .private symlink unreadable inside containers → gate refuses outside symlink; worktree gets a copy.
- C4.2 drift-check: static-arch PolicyDefaultsDriftTest compares *Policy::DEFAULTS with the platform catalog (verified by a deliberate 10→11 change: FAIL); README fullgate = copy .private.
- 2026-10-15 C4.2-X2-ai: SchoolRef/UserRef doubles replaced 84 foreign factory calls in one scripted pass; School/User causes 101→5; 2 capability passes; gate --only=ai 19 s.
- 2026-10-15 C4.2-X2b: --full #3 found a cross-module test dependency invisible to --only; static-arch rule + rule 23 (--suites) moves that find from the 40-min --full to the unit gate (~4 min).
- 2026-10-15 C4.2-X2c: closed-iteration port check costs ~0.1 s (regex over Unavailable/*.php); contracts-negatives (~9 s) added to gate negatives closes a CI-only blind spot.
- 2026-10-15 C4.2-X3-ai: InteractiveWorld (membership/consent/topics) + CommerceEntitlements doubles replace identity/contingent/content factories in 7 files; isAgentEnabled cause 20→0; gate --only=ai --suites 27 s.
- 2026-10-15 C4.2-U1: run-intent tests skip the per-test transaction (connectionsToTransact=[]) instead of DatabaseMigrations: 6 tests in ~0.2 s vs a full migrate/rollback per test.
- 2026-10-15 C4.2-U2: contract-double client test uses an impatient client (0.4 s) for the timeout case instead of waiting for the default sensitive timeout; suite ~4 s.
- 2026-10-15 C4.2-DB: C10 adds ~40 s to the db step for all 14 services (reset + re-migrate + digest), only when schema inputs change; replaces per-test DatabaseMigrations workarounds.
- 2026-10-15 C4.2-U2b: reconcile filters operator_needed rows in PHP (≤100 ids per school) because TenantSqlGuard rejects OR/literal SQL; one extra column, no extra query.
- 2026-10-15 C4.2-U3: reserve happens before the task transaction (one wire call, no DB lock held across IO); static-arch +1 AST rule (~1 s of the 25 s run).
- 2026-10-15 C4.2-PORTS: no runtime cost (adapters throw before IO); +4 tests <0.1 s.
- 2026-10-15 C4.2-T: the "13-min ai gate" was not the gate. Step mtimes in storage/hybrid/gate/g*/: g1149354153469 37 s, g1207044164578 3 min 53 s (negatives 190 s, triggered by tools/ change), g1253547393 43 s. The 13 min was the agent's wait: AwaitShell with no shell_id is a plain sleep of block_until_ms (780 s), so the `pattern` never applied. Fix: run the gate in the foreground (block_until_ms ≥ expected) or pass the shell id. Waste was about 4 × 12 min ≈ 48 min on 2026-10-15. Also: capabilities enable stages its record file (probe already did). Still open: tm.py status/missing-row validation.

- 2026-10-15 C4.2-U3-dispatch: first sync required composer install; the paid success path exposed the legacy payment CHECK. Transaction-free RefreshDatabase on the run-owned DB reduces 15 cases from ~3 s to 0.6 s; rules 27–28 cover portability, scoped reloads and paid success regression. Gate ~167 s (db 130 s, suites 9 s). Next automate capabilities path traversal for assigned state-machine create (writer::create currently needs its own path call).

- 2026-10-15 C4.2-U4: extending the Unavailable port without its lookup index caused an early contracts failure; rule 29 makes port/index/consumes one edit. Lost-reply tests stay local; ContractDouble timeouts use 0.4 s. Final gate db 16 s, suites 11 s; repeated once after a review found the post-confirmation cancellation race (rule 30). Next automate generation of contract index entries when a consumer method is added.

- 2026-10-15 C4.2-U5: focused cases stay <3 s despite retry/backoff scenarios (virtual clock); manual work was keeping claim fencing and execution/task/intent lock order consistent. First gate failed at the stricter TenantBypassTest (whereRaw); non-null due timestamps + a retry-enabled flag remove nullable raw predicates (rule 32). Rule 31 records the retry invariant. Final gate db 17 s, suites 14 s; 72 service tests in 4.3 s. Next automate a guard for retry counters written after remote IO and cover stale-claim interleavings in a reusable harness.

- 2026-10-15 C4.2-U6: shared helper imported a pending test and lacked the Content library double; extracted support-only fixtures and traversed the creation callback (rule 33). Scratch ledger JSON validation and runner-count preflight prevented bad records. Premature doctor --projects killed foreground suites (137); added a live-process refusal, verified exit 75 against the rerun, and rule 34. Final gate negatives 52 s / suites 12 s, DB skipped; automate shared cleanup/run locking next.

- 2026-10-15 C4.2-U7a: one-shot SQL/outer-commit listeners exercise durable cuts without production fault hooks (49 RunIntent cases in ~3.6 s). The new post-commit capture test found a terminal retry marker that never retired; state-based classification + old-marker convergence fix it (rule 35). Final ai94/94 in 6.7 s, gate suites15 s, DB skipped; keep closing separate until the 57 pending rows are migrated instead of paying for premature full gates.

## Downtime log (sessions, interruptions, wasted gate minutes)
| date | session (UTC) | units | interruption | failed-gate min | idle-wait min | note |
|---|---|---|---|---|---|---|
| 2026-10-15 | ~11:20–12:00 | DB, U2b | none | 0 | ~12 | wait sleep after the gate |
| 2026-10-15 | 12:03–~12:50 | U3, PORTS (staged) | cut ~47 min | ~1 (ledger: missing row) | ~36 | 3 blind 13-min waits |
| 2026-10-15 | 12:53–~13:25 | PORTS | none (voluntary end) | ~1 (ledger: bad status) | ~26 | 2 blind waits |
| 2026-10-15 | 13:07–13:10 | T (partial) | stopped by owner | 0 | 0 | handed to local agent |

- C4.2-B2a (2026-10-16): local consent reads 5/5; gate g002804630893 PASS (negatives 50s, suites 49s). Missing routes caught by real HTTP; active-operation router coverage now guards future bindings. JSON registries edited by section to avoid unrelated formatting churn; remaining B2 work stays explicit.

- C4.2-B2b1 (2026-10-16): local8/8; gate g003729679776 PASS (suites17s;no negatives since contracts unchanged). Configured binding test caught missing import despite seven green consumer cases; keep a production-binding assertion per new adapter. External source/provider probes exposed missing inputs before their acceptance step.

- C4.2-B2b2 (2026-10-16): g004815714827 PASS (negatives53s,AI20s,Identity50s); local2+6 green. Real-commit fixtures need per-case reset; audit outbox facts require name-scoped assertions. Downgrade guard uncovered a privacy failure under avatar outage and now has a regression case.

- C4.2-B2c-age (2026-10-16): local6/6 first run;g005724752614 PASS(suites21s). Full-gate path preflight found missing /workspace; preparation was hook-rejected, owner input requested(rule39). A shell documentation edit containing the flag was also rejected; use apply_patch as rule27 requires. No hook bypass.

- C4.2 DEBT-ai B2c-unused: 32b89207, gate g011055788657 PASS; No artificial wire command was built for an unused consumer API; existing suites verify compatibility of the narrowed internal read port.

- C4.2 DEBT-ai B2c-history: 04cd07b2, gate g012940847867 PASS; The pure local transaction no longer depends on a remote callable. Existing policy/doubles isolate owner facts; direct repository tests expose mutation/rollback and revocation failures without wire error masking.

- C4.2 DEBT-ai B2c-member-school: 537992d7, gate g014031889249 PASS; Expose existing School facts without foreign SQL or duplicating membership rules; keep producer, facade, and consumer checks scoped to their owners.

- C4.2 DEBT-ai B2c-member-identity: e4be34b4, gate g014639922086 PASS; One existing Identity facade preserves consumer contracts while School owns membership SQL. Narrow response types prevent malformed position/class/id facts from becoming authority.

- C4.2 DEBT-ai B2c-member-ai: b4b019fd, gate g015245956968 PASS; Narrow the consumer to its two actual reads instead of carrying unused staff-directory APIs. Existing owner double exercises the current provider without foreign fixtures.

- C4.2 TOOLS native capability preflight: 97f8f3d2, gate g015728984416 PASS; Detect the native admission syntax before use-case tests; do not discover a disabled owner chain one failed runtime invocation at a time.

- C4.2 DEBT-ai B2c-privacy-school: ce1b4ea4, gate g0206071038446 PASS; Publish existing School role/permission semantics; avoid reconstructing grants in Identity or AI and keep actor authentication separate from read-only role facts.

- C4.2 DEBT-ai B2c-privacy-identity: 0cb68212, gate g0212291072025 PASS; Reuse the native authorizer and consumer-owned School adapter. Shared School connection construction preserves existing membership reads; do not implement missing platform moderation product or infer a grant from unavailability.

- C4.2 DEBT-ai B2c-privacy-ai: 81c13a64, gate g0217021097954 PASS; Reuse configured Identity client and expose only current role facts. Keep denial, absent provider and malformed output distinct without importing Identity ORM or implementing new authorization policy.

- C4.2 DEBT-ai B2c-crisis-school: 448f40ac, gate g0230291137374 PASS; Use the existing School reader and existing Identity parent adapter; verify subject enrollment at the owner boundary before exposing cross-owner relationship facts. No LLM dependency or duplicated recipient policy.

- C4.2 DEBT-ai B2c-crisis-identity: 9500cb4e, gate g0237531173773 PASS; Preserve the existing Identity API through the actual School owner instead of moving School ORM or recipient rules into Identity. New local port is indexed with its exact owner schema and named fallback.

- C4.2 DEBT-ai B2c-crisis-ai: 62504f16, gate g0244481205258 PASS; Complete the consumer boundary using current owner facts and existing doubles, without foreign ORM, duplicated recipient policy or an LLM dependency.

- C4.2 DEBT-ai B3: 20364df8, gate g0250491224320 PASS; Use the owner's explicit B3 disposition and keep missing delivery visible. Exact-operation selection avoids changing the implemented local settings snapshot or declaring D work delivered.

- C4.2 DEBT-school-commerce producer: 9bbf9b18, gate g0304421263202 PASS; A sequence frontier gives the existing consumer a complete bounded read while new entries arrive. Keep financial predicates in Commerce and the burn-rate calculation in owning School Analytics.

- C4.2 DEBT-school-commerce: 6d4efc28, gate g0313191299388 PASS; An iterable local consumer port avoids materializing the entire ledger and leaves burn-rate business logic in Analytics. The inherited unused ledger/checkpoint surface is removed instead of building transports without callers.

- C4.2 DEBT-ai entitlement: 60159556, gate g0325031356593 PASS; Inspecting the actual admission chain exposed the missing entitlement binding before legacy test promotion; reuse Commerce configured endpoint and owner double.

- C4.2 U7b schemas: 5c6a370d, gate g0335271422189 PASS; One native-schema root cause across two owning services; bounded probes isolate promotions and preserve all other pending rows. Existing owner doubles supply consent/erasure facts; no foreign seeders or ORM.

- C4.2 TOOLS probe actual counts: da5f6570, gate g0340361452345 PASS; Reuse the JUnit file facts already parsed by tools/bin/test; local wrapper writes canonical summaries. Probe stops rather than estimating dataset discovery from source or display headers.

- C4.2 TOOLS probe final section: 9d0d8561, gate g0349271489990 PASS; Serialize only balanced requested JSON values instead of inferring the final section end from newlines. Exact whole-document equality protects every untouched field; regression includes escaped quotes/brackets and actual ledger shape.

- C4.2 U7b registry settings: 73db592f, gate g0353271517732 PASS; One policy/registry migration cause covers the old Platform seeder/audit assumptions and the root registry test. Native definition hard floor protects AI behavior when the generic numeric policy carrier cannot compare enum ranks. Probe now records actual datasets.

- C4.2 U7b root parser architecture: 59fc0719, gate g0357321534900 PASS; Root harness removal is handled by runtime placement: pure workspace source audits need no foreign service application; parser contract assertions stay on the AI owner. Original source copies are retained as ledger history.

- C4.2 U7b voice fixture: f15df153, gate g0403131564883 PASS; Shared owner facts move into the AI test package once; both Voice files use that path. The untouched Dictation behavior remains explicitly pending instead of treating a fixture update as a paid or cross-owner behavior pass.

- C4.2 U7b durable lifecycle: 7eebf0b9, gate g0426331639172 PASS; Reuse one real-commit database fixture across existing49 intent and migrated lifecycle cases. Keep HTTP admission and worker execution separate statements, and preserve the original free-agent scope instead of fabricating Commerce ledger facts.

- C4.2 U7b dictation: 59618109, gate g0438251679497 PASS; Reuse the existing committed lifecycle fixture/worker and owner facts. No financial ledger double or new product-owner command is invented; free-draft rejection verifies local intent absence and foreign routes stay refused.

- C4.2 U7b consent ceiling: 70199314, gate g0447041708009 PASS; Reuse existing committed carrier fixture and a single-result typed owner fact store. Avoid copying Content publication/clip ordering into a double. Scan current owned schema once and filter column names locally, preserving tenant/raw-query guards.

- C4.2 U7b Content selection: c3d97903, gate g0455461736275 PASS; Verify selection once on the owner, then retain only consumer media behavior in AI. Reuse native factories with opaque external ids; no selection algorithm in doubles.

- C4.2 U7b media ladder: f4631862, gate g0458201748162 PASS; Preserve each behavior at its owner: one native Content ordering case plus nine AI media-control cases. Existing fact-only InteractiveWorld avoids foreign fixtures and copied algorithms.

- C4.2 TOOLS probe empty companion: f0c533a9, gate g0502141765194 PASS; Read canonical statuses before demanding per-file facts; only exact empty states with zero counts and expected exit are ignored. Real executed cases still require JUnit per-file evidence; no empty business PASS.

- C4.2 U7b provider identification: b150a717, gate g0504271783847 PASS; Move the pure Content registry validation unchanged and run it on its existing implementation. Reuse repaired canonical runner accounting, with no test-double implementation of the producer rules.

- C4.2 U7b interactive invariant contexts: daea125b, gate g0508181805102 PASS; Give local test predicates explicit fixture school IDs rather than using a remote global registry. Required nonempty list and other-school controls prevent silent empty traversal; no new Platform double or production traversal implementation.

- C4.2 U7b Socratic invariant: dbe46a81, gate g0511121821034 PASS; Update only the obsolete source-call spelling to current dependency resolution; preserve positive guard behavior and original injected conditional-bypass negative. Existing durable lifecycle and provider coverage are not replaced by this source audit.

- C4.2 U7b Socratic accounting: corrected preflight methods 5 → actual3 from saved JSON; test247/assertions996 and gate g0511121821034 unchanged. Use structured fact extraction (rule66), docs gate only.

- C4.2 DEBT-ai unused Commerce surface: d5215331, gate g0515171838064 PASS; Remove unused copied capability surface instead of implementing unused remote money APIs. Reuse exact AST method spans and narrow current link lists/consumer metadata together; preserve all remaining actual callsites.

- C4.2 DEBT-ai credit spend report: 7a14c363, gate g0528121889690 PASS; Reuse existing Commerce immutable pages without a new owner API. Stream and batch own task lookups instead of loading the whole ledger; verify multi-page totals before promotion. Schema shapes unchanged, so no redundant compatibility run.

- C4.2 U7b isolation perimeter: 22af4212, gate g0535511923639 PASS; Put cross-owner source assertions in the workspace runner, read declarations as AST metadata and include Domain/Sessions. Keep Government runtime discovery separately blocked. Update latest ledger positions and preserve source history.

- C4.2 U7b production provider boundary: 1d726c42, gate g0543031958375 PASS; One environment fence in the owning AI module protects three fixture implementations, with direct-call and facade negative controls. Run scoped regression red/green, then one service gate; preserve the existing local test doubles without inventing a provider.

- C4.2 U7b cross-border policy: 3a394778, gate g0547051976807 PASS; Reuse existing owner fact store and native dossier rows; activate only the one missing owner report flag. Keep frozen policy/working-day assertions intact and label the recording fixture separately from real external delivery.

- C4.2 principal propagation preflight: source inspection found missing nested-owner/deferred credential flow before HTTP implementation; recorded exact inputs and owner question. Native migration continues; no unsafe auth shortcut or speculative protocol built.

- C4.2 U7b native lifecycle declarations: cf786bfa, gate g0555562008286 PASS; Read real per-service declarations directly, preserving existing five model checks and adding primary/session/VLM coverage. Remove unnecessary agent/partition seeding and foreign Platform business autoload; do not replace blocked traversal with a test implementation.

- C4.2 U7b crisis local truth: c2071d21, gate g0612162061478 PASS; Separate truthful local persistence from actual delivery. Reuse committed-run test isolation and existing Identity owner fact world; inspect technical carrier fields before queries. No business logic or fake notification driver added to packages.

- C4.2 U7b shared carrier origin: aec8bf38, gate g0653452195308 PASS; Fix the shared technical origin once; preserve existing ABI and tenant SQL guard, cover all three production carrier writers and every affected service serially. No domain behavior in packages and no fake business delivery PASS.

- C4.2 U7b legacy publication scope: cc66b4bc, gate g0715062292092 PASS; Enforce retained origin quarantine in integration.lockdelivery, protecting N-1 receivers without a new metadata RPC or changed return shape. Preserve narrow grants, old producer signatures and immutable provenance on duplicate append.

- C4.2 checkpoint/config cbe304c5: host full-gate config validated, g0724302353804 PASS; docs-only change reused unchanged service evidence. Owner requested handoff after transport cc66b4bc/g0715062292092 (all15,DB67/67). Archived23 completed own runs with SHA/index,25.5→26.7GiB; no cleanup during tests. Source-backed continuation and short head replace historical scrolling. Legacy audit implementation remains next; no new functional unit started.

- C4.2 legacy credit audit/operator, gate g0756302439124 PASS: reused existing bounded Commerce activity reader and native durable markers. Initial empty contract-list finding fixed by retiring the link; persisted-state assertions reload both snapshots. Keep preflight subprocesses checked so a failed command cannot silently continue into tests.

- Legacy audit records: f7fe4108, gate g0756302439124 PASS. Staging already-indexed deletions a second time caused pathspec128; stage only the unstaged NUL-delimited diff plus explicit new files. Reused unchanged service evidence.

- C4.2 legacy paid task retirement, gate g0803382474728 PASS: reuse RunPaymentGuard and native durable tests; retire unused inverse scan rather than invent a remote join. First scoped regression caught missing enum import before gate; verify names used by added cases and run those cases before suites.

- C4.2 stale execution quarantine, gate g0812422517779 PASS: one owning SQL transition retains unknown outcomes; reuse existing payment recovery. Probe exposed two previously migrated timer-success assumptions plus a test entering before the runner guard; update all owning callers/expectations together and verify the public cancel path. No new provider or duplicated settlement algorithm.

- C4.2 native paying context, gate g0819152543511 PASS: align the owning detector with the already migrated schema; use transactional DDL for an injected negative and restore it in finally. Relocate duplicate AI-only checks rather than loading AI into Commerce. Native probe5/5,AI311/311; no repeated owner money test or new protocol.

- C4.2 native person aggregate, gate g0824242565345 PASS: use current opaque owner references and existing Identity/erasure fact doubles; two populated school origins and an unrelated subject make aggregate isolation meaningful. Preflight correctly stopped at the OFF local reader before any test; activate one verified owner capability, then probe3/3 and relocate duplicate root assertions.

- C4.2 current entitlement audit, gate g0836562604496 PASS: reuse the existing Commerce reader and explicit fact double; remove the unused local-grant implementation rather than enable its OFF fallback flag. A populated positive, withdrawal/regrant, outage and two-school controls prove the detector. Audit migration is separate from paid disclosure guards.

- C4.2 paid disclosure guard, gate g0851592658670 PASS: one current-entitlement reader after capture proof, shared with attestation; preserve private output and avoid repeated money effects. Repeated missing test import now has an AST/classmap preflight with an injected negative; read metadata only on the older host, keeping PHP8.5 app execution in the canonical wrapper. Scoped57/57 before service gate.

Cancellation readiness: shared terminal guard, scoped63/63/493assertions; own reader flag activated after OFF preflight, no test under OFF. Preflight command used nonexistent tools/bin/static-arch and stopped before gate; corrected to existing tools/tests/static-arch/run.php after enumerating tools. Green suites were not repeated for this command-path failure.

Cancellation readiness gate g0908132707413 PASS: AI6/6/unit12/application+integration323/323,13deferred,DB skipped.

TOOLS historical test discovery: receipt-schema all-service gate g0914312733059 stopped at Commerce, Billing130passed/3errors in each application/integration from the already-replaced foreign AI Inv78 source. Runner only deferred pending/blocked and erroneously executed replaced_by/obsolete history. Native AI replacement5/5 preserved. Partition now reports historical exclusions separately with zero passed credit; empty disposition refuses. Two actual workspace regression cases,29rules green. Receipt schema work temporarily stashed by exact own paths; unrelated deletion preserved. No service source was edited during gate.

Historical discovery gate g0921422774423 PASS: Commerce9suites/8passed/1no-tests/0failed; Billing130/130 and Marketplace80/80 in both contours. DB skipped. Pending24 unchanged.

Transport sender identity unit in verification: canonical RED g0925202797201 DB67passed/1failed, actual ai_runtime accepted a foreign notifications producer through13-argument append. Current code binds sender/event prefix/consumer aliases to owning runtime LOGIN from canonical module/service metadata, stores immutable publisher_role, and quarantines unproven legacy publication before receiver/ACK. All5/12/13 ABIs retained; schema receipt work stays in scoped stash. No dev database/provider or owner principal propagation changed.

Sender identity gate g0931242837260 PASS, DB70/70/static29/0failed/errors; tests C13-C15 prove real LOGIN denials, ABI compatibility, legacy hold and no provenance upgrade. No service source changes or closing full. Pending24 unchanged. Receipt-schema stash remains to restore.

Receipt schema restored by exact eight own source/config paths from scoped stash; ledger row merged structurally, original discovery fix and all later records preserved. Same bounded uuid_list source and canonical unit8/8/15assertions as before; new sender binding is now proven DB70/70. Resuming all15 serial gate for schema; initial g0914312733059 remains failed, not PASS.

Native crisis receipt schema gate g0935272860974 PASS:15services/110contours/96passed/10no-tests/4skeleton/0failed, DB70/70,contracts221/48,compat221/47/breaking0,static29. Native schema unit8/8,Notificationsunit12/application+integration20/20; AI323/323,pending24. Neither empty contours nor schema tests are business delivery PASS; native effect and AI consumer remain next.

Native crisis inbox owner in verification: canonical target12/12,99assertions,0failed/errors/skipped; actual notifications_runtime fenced receiver, deferred custody then atomic native inbox/receipt/confirmation. Current Identity facts, all-parent contacts, no generation/money/external-driver dependency. Stable notify.route_event preserved for pinned recipients. First run11passed/1failed only from JSONB object key order; semantic object comparison fixed, parent lists still exact ordered proof. Preflight1/12/2 methods, three own flags activated after OFF reports; foreign shared Identity flag left OFF. Tool traces native ServiceCatalog calls (Admission helper only indexed for AI); native four-part capability names avoid collision with wire operation IDs in Clients. Closed debt and four current consumer metadata links updated with adapter. Source publisher is an explicit test fixture; no live owner acceptance. AI receipt consumer not implemented yet.

Native crisis inbox owner gate g1003312968667 PASS:Notifications6/6/unit12/application+integration32/32,0failed/errors/skipped,9deferred; schema unchanged DB skipped,static29. Next: generic carrier-intent down() currently drops saved custody/dedup state; protect it with a real migration negative, then AI receipt/source binding. Pending24 unchanged; no closing/full or live acceptance.

Generic carrier intent schema rollback guard in verification: canonical RED1passed/5failed (old down() discarded all5 saved states); GREEN6/6,32assertions from installed synchronized package migration. Empty carrier actually down/up, retained rows and fence columns verified unchanged before any DDL. Generic technical guard only, no business state in chassis. First README patch used an unverified heading and was rejected before mutation; actual source refreshed and exact heading used. Pending24 unchanged; AI receipt application remains next.

Carrier rollback follow-up: first service/schema gate g1015153011161 passed6/6 andDB70, but source review found a check/drop race. New actual second-connection insertion after the empty-check snapshot committed and was discarded (focused RED0passed/1failed, l39e846694f). Fence migration now locks inbox/intents/outbox in a transaction before the check and DDL. Canonical scoped GREEN7/7,35assertions,lcbdda77980; physical ingress blocked with exact55P03, empty round trip still works. Rerunning affected service/schema checks due this new correctness input; old gate is not final evidence for changed source.

Carrier intent rollback final gate g1031363055845 PASS:Notifications6/6/unit12/application+integration39/39,0failed/errors/skipped,9deferred; DB70/70/static29. Target7/7/35assertions, includes physical second-connection ingress fence. Pending24 unchanged, no closing full. Next AI receipt source binding and application.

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
Checkpoint doctor disk24.4GiB; no cleanup/prune during live checks. Skill catalog path omitted skills/; rg located the actual session-handoff skill, plan handoff destination retained.

- 2026-10-16 C4.2 crisis object access: target5/5/62; gate g1122223445283,negatives53s,suites86s. Real committed audit adds per-case migration cost but proves refusal before private read. Fixture source XOR and transactional audit mismatch caught locally; reuse CommittedDatabase for durable access cases.

- 2026-10-16 C4.2 native-crisis-contour: Scoped native contour4/4/55assertions in6.4s; first four-owner gate exposed narrowed-provider inheritance missed by integration. Explicit empty environment override fixed it; AI suites99s. Canonical local wrapper now syncs all declared fixture owners. No source edits during gates, no cleanup of live resources.

- 2026-10-16 C4.2 native-session-scope: Six owning scope cases passed first run,14assertions in0.45s. No capability activation or new schema needed; full AI suites validate unchanged live crisis fixtures too. New ledger row inserted byte-preserving with complete semantic equality.

- 2026-10-16 C4.2 native-run-operation: Native admission68/68/484assertions in11.67s; physical migration6/6/20 in0.85s. Final gate AI94s/DB19s. V1 classification caught before push; explicit function ownership repaired without validator changes. No source edits during gates or parallel suites.

- 2026-10-16 C4.2 profile-authorization-before-lock: RED1/1 exposed foreign owner IO at transactionLevel1. Final scoped29/29/161assertions in5.74s; committed fixtures support real rollback and current reads outside transactions. Stale baseline entries caught before gate; corrected without rerunning unchanged suites. No source edits during gate.

- 2026-10-16 C4.2 durable-session-close-intent: Scoped7/7/70assertions in1.24s; source frozen during gate. AI387/387,unit12; db44/44. No duplicate green suites for docs.

- 2026-10-16 C4.2 personal-settlement-before-lock: RED1failed then whole RunIntent70/70/511 in13.78s; gate AI389/389,unit12,negative harnessPASS,Deptrac0; DB skipped no schema change. Source frozen during gate.

- 2026-10-16 C4.2 native-session-closure-worker: Canonical probes preserved actual lifecycle6 and billing1 counts. New worker13/141 plus console selector1/9; final expiry actor6/48. Initial gate409/409 then source-level actor correction justified final gate repeat; no unchanged-suite repeat for docs. Source frozen during each gate.

- 2026-10-16 static-review repairs: scoped probes caught fixture scope/transaction assumptions before the broad gate. Final impact-selected g162716137733 all15 services PASS; negatives54s, AI135s, Commerce42s, School80s, DB24s. Shared local runner change correctly selected ALL; source frozen during gate. Removed stale closed-iteration exceptions and made the negative fixture own its status rather than relaxing checks. Disk26.6→26.3GiB; no parallel suites.

- 2026-10-16 F04 generic replay: package20/20 in0.86s plus owner scoped Files6/Moderation7 before broad gate. Corrected stale Commerce command fixtures and adapted testing-only serialized binding without dropping assertions. Final g164735239378 all15 PASS; AI137s/Commerce44s/School82s/DB24s. Source frozen; no concurrent suites, no full acceptance claim.

- 2026-10-16 F05 Commerce registry: runtime7/59 in1.51s after replacing raw PDO with guarded callbacks; no allowlist expansion. Actual kill-after-commit and3workers prove retained once-only debit. Initial stuck test exposed A01 helper reconnect defect, deferred; dedicated admin DDL removed the reconnect cycle. Controller cache reset now makes restart probes real. Workspace regeneration targeted Commerce only. Final g172742397870 all15/DB70 PASS; doctor prune25.5→25.5GiB.

2026-10-16 F06: native4owners2/27 + local8/49; normal gate g181816580582 PASS all15/DB70. Undeclared UUID dependency caused CDA failure; fixed module+generated app manifests and refreshed only its path metadata. Lock branch/no-git checks took534s; source event must register both producer and consumer schemas before the first relay probe. Fixtures now respect staff state constraints and mandatory preference floor. No tooling optimization or exception added.

2026-10-16 F05 local SQL owners: scoped3/39 +3/30, legacy5/25; isolated credential groups validated by full Platform102 tests/581assertions. Ran both isolation/CDA before single final normal gate g185647758589, PASS all15/DB70. Legacy role password conflict recorded as A02, existing isolated_tests reused. Owner requested one bounded part per next session; prompt/rules saved, no next unit started.
