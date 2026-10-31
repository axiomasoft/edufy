# C0 reconciliation — candidate and evidence inventory

Date: 2026-10-31. Item: P8.1/C0, executor.1. Source checkout:
`/home/vostrikov/projects/edufy`. Scope: this report only.

**C0 reconciliation is complete; qualification and conductor acceptance are
pending.** The current binding covers the observed candidate and navigation.
Missing runtime/CI results remain missing. This report does not declare
TARGET_REACHED, release readiness, a new F1 resumption or permission for C1–C3.

## Preserved stop and current binding

The first attempt stopped correctly under “If candidate or inputs changed since
readiness, stop for scoped contract/readiness refresh.” Its report was 16,041
bytes, SHA256 `3aad78f61a8ae85c33330fae90ce6240c24c3016cc519da499eb62e44f31463d`.
A byte-identical pre-edit copy is retained at
`/tmp/edufy-p81-c0-prior-3aad78f6.md`; the substantive reconciliation below is
continued in place. The historical positive review and its superseding binding
were obtained using only allowed plan read API verbs:

```text
python3 .swissknifeman/launcher.py planner get PLAN2 knowledge/p8-c0-readiness-review
python3 .swissknifeman/launcher.py planner get PLAN2 knowledge/p8-c0-binding-20261031
```

Both queries returned exit 0. The historical review's API revision remains
`sha256:7f36d5eeec5bf2ede638d5655bdabfa732ddee2cd169b530e2f64e92f5461179`.
The review expressly binds its observations to HEAD
`099cd96a3579b17b1cf6eab65e2a46c87bcf130d`, uncommitted stage-1 tooling,
and START-HERE SHA256
`6b1ae1372205e82043e955582de37911c4c3293ada205c484ce5f2520095c653`.
It remains historical and does not itself establish native launch admission.

The current binding's API revision is
`sha256:625ba59412ffc1220177e8aa0305e5d78328e9e3f9ecc5ccb61c77aba596ae09`.
It explicitly supersedes candidate-specific observations in the old review for
C0 only. Current HEAD is `d29e8d060982892c7d2e08a0e06fbc40a77c4ce4`, tree
`61112b1b8b062cf363bc4640a2c8fef8e9da537c`, and START-HERE SHA256 is
`492468a8d5a07f42c30461cf88d7f5606860a5f332e6fb909e4f0af5ca84a2ce`.
All match the supplied refreshed binding. Intervening history is:

| Commit | Observed change | Consequence for the old snapshot |
|---|---|---|
| `21a9044a9008521448bfa4c506e412f963b8e915` | Improve validation tooling and record stage-one results; 37 files | Previously uncommitted tooling/reports are now committed. The old dirty inventory and candidate description are obsolete. |
| `7cdab400a39783606ed378e7a7b1b5833deafd3e` | One START-HERE journal row records scoped closure resumption | Navigation bytes and the recorded execution state differ from readiness. |
| `d29e8d060982892c7d2e08a0e06fbc40a77c4ce4` | Two START-HERE lines record the actual P8.1 stop and same-run binding refresh | Resolves the introduction/journal inconsistency; this is the refreshed C0 snapshot. |

The former `scope` escalation is historical: its exact candidate/input gap is
covered by the newly delivered binding and current execution-input. No further
candidate/input drift was observed. This executor did not query certificate or
run state, reopen work, change counters, issue claims or perform recovery.
Native admission remains the conductor's responsibility; the binding review
alone is not a readiness certificate. Future material drift still triggers the
same stop. Only this report is writable. No historical phase or benchmark was
replayed, and no plan source, generated plan view or plan state was read from
the filesystem or amended.

## Candidate, ownership and separate comparison bases

| Observation | Value / limit |
|---|---|
| Branch | `feat/target-architecture` |
| HEAD | `d29e8d060982892c7d2e08a0e06fbc40a77c4ce4` |
| HEAD tree | `61112b1b8b062cf363bc4640a2c8fef8e9da537c` |
| Tracked working diff before this report | Empty (`git diff --stat`; status contained only `??`) |
| Pre-existing untracked paths at reconciliation | 1,071 files under `audits/2026-10-30-validation-performance/evidence/`, plus this existing C0 report; the bounded V2 continuation also observes the foreign blocked `final-audit.md` note described below |
| Dirty ownership | Pre-existing stage-1 evidence; preserved and excluded from this write set. Individual provenance/commit eligibility of every raw file is not certified. |
| Cached working-branch origin ref | `099cd96a3579b17b1cf6eab65e2a46c87bcf130d`; local branch ahead by three commits |
| Original AC4/AC7 compat baseline | `09e7cfea567bc5d35ad74f3237442ff6ece225be`; resolved independently with `git rev-parse '09e7cfea^{commit}'` |
| Separate local-main observation | `678b803a8cf2eebd10709cd9b1166cf142626a3f` |
| Local-main tree | `1306ca84f1a95f4b2729aab0f071c8f00603781a` |
| Cached `origin/main` | `14e08c3ddbd626de2fb4b4a5abc6ff0ddaa1a3c6` |

The original compat baseline and main are different inputs. For this C0 inventory,
the frozen local-main comparison is the literal SHA `678b803a…`, separate from
the original AC4/AC7 base `09e7cfea…`; neither is represented by a mutable name in
this report's evidence. Local main is one commit ahead of cached origin/main:
its `wip` commit changes `.gitignore`, `.serena/project.yml` and `CLAUDE.md`, not
contracts. The merge base of main and candidate is `14e08c3d…`. These facts do
not prove remote freshness or select C2's eventual main. The coordinator must
resolve the intended main and freeze it with the final post-C1 candidate.
Only the bounded operation-ID comparisons below ran; schema compatibility did
not. No fetch, remote query, commit, push or branch mutation was performed.

The 1,071 foreign raw files have the same inventory identity as the binding:
SHA256 `668e93c8ac4742a9b7db585137141bf1952d904da3503afe0eec116118bf5509`
of compact, key-sorted UTF-8 JSON mapping repository paths to content SHA256s.
Their bytes were preserved; hashing is not individual qualification or authority
to commit them. This report is the sole owned dirty path. The original stopped
report is preserved separately as noted above.

## Required inputs and stage-1 applicability

The complete closure carrier and AC matrix were provided in the execution-input.
Their precedence preserves accepted outcomes and safety guards while keeping C0
report-only. No plan source files, generated views or plan state were read from
the filesystem. Optional plan reads used only native `get`.

All eight required repository files exist and their SHA256 values match the
execution-input: AGENTS, START-HERE, Test_Strategy, implementation-results,
followup-results, followup-review, source-identity and the regression baseline.
The four stage-1 original files retain these identities:

| Path under `audits/2026-10-30-validation-performance/` | SHA256 |
|---|---|
| `implementation-results.md` | `b9eba9a836db3baa7c6449d8de6713d97ed0724e7e436beead29136dbbcadd2e` |
| `followup-results.md` | `33a793ec23ea512c7b88156b771c294c8de3c7d094d83e4da953b14c8da11530` |
| `followup-review.md` | `483231e15769a28b5c85ba8ea01e6f022ff886afe665713cc36e943a763560ca` |
| `evidence/source-identity.json` | `a8941e18c7e1e2c3d91a0583bca2d5010fde549ec91748c8b52e40981abb1b6d` |

Of the identity manifest's 36 non-plan entries, 35 match and START-HERE differs.
No non-plan entry is missing. The original recorded candidate digest remains
`7f961ea6d33d9991b60980fe56559787f593b6530675952cb3406406128c9866`;
it was not regenerated or asserted to identify current HEAD.

The two navigation discrepancies are separate:

* **START-HERE:** stage-1 identity records
  `b74c92a21bafe62d8d5fd0000ca95f731b549be78248c43cd79d3029a0968757`;
  readiness observed `6b1ae137…`; the stopped attempt observed `86c96e1b…`.
  The current hash is `492468a8…`, after incident hash `86c96e1b…`.
  The committed diff records stage-1 completion/native orchestration guidance,
  the resumption row and then the actual binding-refresh stop. Current lines 15
  and 206 consistently record P8.1 stopped pending same-run refresh. The stage-1
  journal row preserves its historical F1 stop; it is not the current stage-2
  disposition. No further navigation repair is proposed. These navigation
  changes supply no runtime evidence, and this executor did not mark F1 resumed.
* **plans/ACTIVE.md:** stage-1 identity records
  `e1070653b067d6d447fc2b1f164837ccae152f538d55e02a242bd05d9af2d6af`;
  the supplied frozen carrier records
  `71a87a130c14a81b26599ead9eed03e8f6c8883a4b164b2ce835cd816055555a`.
  That snapshot adds stage-1 completion/native closure preparation while
  retaining the historical F1 stop. These bytes explain the historical
  discrepancy; the live plan navigation was not independently read or hashed.
  Its live identity/navigation remains registrar-owned; the supplied binding
  explicitly says it is not an additional required C0 filesystem read. The
  frozen hash must not be relabelled a live hash.

Stage-1 scoped test/review outcomes remain accepted historical evidence for
their stated tooling workload. The reports explicitly exclude full gate,
release/images, complete grants/RLS and required CI. Their unchanged bytes and
matching tooling inputs support preservation, not a fresh runtime PASS. The
reports' statement that changes were uncommitted describes their original run;
commit `21a9044…` changes that packaging, not the original measurements.

## Environment and dependency limits

Read-only host version commands returned exit 0:

| Command / observation | Actual value |
|---|---|
| `php -v` | PHP 8.4.1, `/home/vostrikov/.config/herd-lite/bin/php` |
| `php8.4 -v` | PHP 8.4.27, `/usr/bin/php8.4` |
| `php8.5 -v` | PHP 8.5.12, `/usr/bin/php8.5` |
| Host UID:GID | `1000:1000` |
| Available filesystem space | 27,309,490,176 bytes (approximately 25.43 GiB) at observation |

No Docker/Compose calls, containers, DB connections, dependency install/update,
vendor mutation, benchmarks or product suites were attempted. Docker and network
are unavailable by execution authority. Host versions do not establish tools/app
runtime compatibility. Actual tools/PG image identities, container UID/GID/write
access and PostgreSQL version remain unverified for current closure. No rootless
UID/GID was copied from the historical FAST-LANE record.

All 13 current apps declare and lock PHP `~8.5.0`; tools requires `^8.4`.
App/tools manifests, locks and private-package pins have no committed changes
since `099cd96a…`. All app locks, autoload files and installed.json files exist.
The following offline comparison read only metadata: installed `version`, `dist`
and `autoload` against packages plus packages-dev, lock markers, and missing
locked packages. It did not load app autoloaders or run/sync vendors. Matching
metadata is not a full path-source checksum or runtime PASS.

| App | Lock marker | Installed metadata differs from lock | Missing locked packages |
|---|---|---|---|
| admin | matches | `vlucas/phpdotenv` dist | none |
| ai | differs | `edufy/ai-core`, `edufy/outbox`, `edufy/wire`, `vlucas/phpdotenv` dist | none |
| commerce | matches | none | none |
| community | differs | `edufy/messenger`, `edufy/outbox`, `edufy/social`, `edufy/wire`, `vlucas/phpdotenv` dist | none |
| content | differs | `edufy/content-studio`, `edufy/library`, `edufy/outbox`, `edufy/wire`, `vlucas/phpdotenv` dist | `edufy/tutoring` |
| files | differs | `edufy/outbox`, `edufy/wire`, `vlucas/phpdotenv` dist | none |
| government | differs | `edufy/government`, `vlucas/phpdotenv` dist | none |
| identity | matches | none | none |
| moderation | matches | `vlucas/phpdotenv` dist | none |
| notifications | differs | `edufy/notifications`, `vlucas/phpdotenv` dist | none |
| platform | matches | none | none |
| public | differs | `edufy/outbox`, `edufy/showcase`, `vlucas/phpdotenv` dist | `edufy/wire`, `opis/json-schema`, `opis/string`, `opis/uri` |
| school | differs | `edufy/analytics`, `edufy/clubs`, `edufy/school-org`, `vlucas/phpdotenv` dist | none |

Thus ten apps require explicit dependency preparation before qualification.
commerce/identity/platform metadata agrees with the locks, consistent with their
stage-1 setup; no blanket fresh-vendor claim follows. tools autoload exists;
tools installed metadata/extensions and all path-source mirrors still require
the canonical runner's freshness checks. The canonical preflight was inspected,
not called: `suite-preflight.php` would invoke Docker, while `testVendorSync`
can write mirrors/autoload state, outside reconciliation authority.

The 14 locks (13 apps plus tools) are bound by SHA256
`f30ca0abc3d8cfe4e8e3c9df1ad30a74802fa061ba0464835602eca64a2192c5`
of compact key-sorted JSON mapping each `apps/<service>/composer.lock` and
`tools/composer.lock` path to its SHA256. For example, tools is
`56de54e4c2a682c94154457aea3fe2031cb1d02097737515815ad65157449b60`.
This is an observation fingerprint, not a replacement dependency guard.
Environment preparation is pending with the heavy-check coordinator; no
dependency, installed bundle, lock, pin or image was changed here.

## Evidence inventory and outcome disposition

`storage/hybrid/gate/` is present with zero children. Root `artifacts/` and
`audits/target-architecture/final-audit.md` were absent at the earlier C0
observation. The bounded V2 continuation finds a pre-existing foreign blocked
final-audit note, not completed acceptance; its identity and limits are recorded
below. Gate19 raw was not
reconstructed from its recorded partial PASS. Historical proof/census/facts
JSONs and the two image build JSONs were parsed as described below. Accepted
stage-1 raw identities remain preserved; no missing stage-1 raw was reconstructed.

The following is an explicit missing-outcome inventory based on the supplied
carrier and AC matrix. Commands are required/future commands, not executions by
this worker. Historical counts/exits are attributed to those sources or the parsed
retained receipts below. No AC is newly verified: current applicability is
`requires evidence` / UNKNOWN unless explicitly described as historical. Missing
runtime evidence is a C2 qualification gap, not a reason to invent C1 repairs.

| Outcome | Command / raw source | Known result and candidate applicability / missing outcome |
|---|---|---|
| AC1 | `php8.4 tools/tests/target-architecture.php`; frozen FAST-LANE | Historical all-section PASS claim; current raw/exit/17-section result missing. |
| AC2 | `php8.4 tools/bin/workspace check`; `manifest --check`; gate19 stop record | Historical partial-gate PASS claim; gate19 raw absent. Generated `--write` logs do not prove current no-drift. Current command exits missing. |
| AC3 | `php8.4 tools/bin/contracts check`; `export --check`; historical `p46-intent-declarations-20261028/contracts-export.txt` | Carrier reports historical export errors 0, 12 OpenAPI/10 AsyncAPI; current check exits/drift and exact input binding missing. |
| AC4 | `php8.4 tools/bin/contracts compat --base-dir=<isolated contracts>` for original base and separately pinned main; `contracts/_cutover/adr-007.json` | Neither comparison run here. Both exits and complete removal/relocation evidence missing; bases above must not be conflated. |
| AC5 | `tools/bin/gate <frozen-main-sha> --full`; historical run `g1025534029683` | INTERRUPTED on suites-ai per carrier; no completed full exit 0. `storage/hybrid/gate/` is empty. |
| AC6 | `bash tools/tests/release-acceptance.sh`; `tools/tests/release-acceptance.json` per carrier | 8 contours/46 mapped scenarios are a structural inventory. Populated required-case runtime 8/8, counts and successful exit missing. |
| AC7 | `audits/target-architecture/baseline.json` versus final gate suites/cases | Baseline SHA `d43cb3507c47374f9499e05c90a7b34cb41c08f289ba7924297ad80be158794c`, commit `09e7cfea…`; final suites and old-case/replacement crosswalk missing. |
| AC8 | Full gate DB output, or guarded tools `bash tools/tests/db-clean-install.sh` if incomplete | Historical pgsql PASS claim has no available gate raw. Current clean-install exit, 12 owner schemas + integration, no cross-schema FK and K2 EXECUTE proof missing. |
| AC9 | Full gate `isolation-<service>` outputs | Historical 13-app isolation PASS claim; raw/current SHA binding and actual 13-app coverage missing. `--full` alone is insufficient. |
| AC10 | `php8.4 tools/bin/image build <service> --boot-probe=strict --tag=<service-specific-tag>` then `inventory`; `storage/hybrid/image/{identity,school}/build.json` | Two old files present; carrier attributes exit 0 to `b6c6e715…` / dirty variant. Five current school/content/identity/platform/notifications strict boot/inventory outcomes, separate tags/digests and exits missing. |
| AC11 | Oracle sections `foundation-docs,contours,passports` | Artifacts/historical structural claims only; current raw/exit and accurate documentation claims missing. Structure cannot establish runtime 8/8. |
| AC12 | Oracle `ops-supply-chain` plus actual operational/CI evidence | Carrier describes job/code definitions; current raw/exit and execution evidence missing. |
| AC13 | `tools/bin/context-pack Journal --task=final --out=<isolated-output>` | Current exit and candidate-bound module.json/service.json/contracts.json/dependencies.json/context.md/tests.txt missing. |
| Required CI | GitHub `Tests` at accepted candidate SHA, including composer-audit, secret-scan, dependency-review, target-architecture and ci-gate | UNKNOWN. Network read-only inspection unavailable under this worker's authority. No current CI run/exit/job conclusion/raw was fetched. Historical run `39799787382` at `388898bd` in the carrier is secondary evidence on a different SHA. |

The original baseline has 15 service entries and aggregates **suite verdicts**:
103 passed, 1 failed, 10 no-tests, 4 skeleton, 0 skipped. Government integration
owner-boundary records 3 failures. These counts are not test/assertion counts
and must remain visible in AC7. academy→school and learning→content mappings,
retired wire cases and replacements need semantic comparison with final cases;
no aggregate comparison or historical failure has been silently closed here.

## Catalog, cutover and regression crosswalk

The current catalog was recounted from `contracts/*/http/v1/operations.json`:

| Owner | Operations |
|---|---:|
| ai | 8 |
| commerce | 9 |
| community | 1 |
| content | 3 |
| files | 10 |
| government | 9 |
| identity | 12 |
| moderation | 13 |
| notifications | 2 |
| platform | 15 |
| public | 2 |
| school | 13 |
| **Total** | **97** |

The carrier's 86 + 11 = 97 explains additions to the original **target list**,
not the delta from the old 223-operation runtime catalog. Preserve all eleven:
`platform.settings.snapshot_v2`; `school.tenants.read`;
`government.tenants.read`; `platform.lifecycle_school_directory.read`;
`moderation.sanctions.snapshot`, `.changes`, `.platform_snapshot`,
`.platform_changes`; `platform.policy_intents.acquire`, `.read`; and
`school.tenants.census`. Their introducing commits/purposes remain in the
supplied closure-evidence section. Do not delete them to match 86.

The current cutover has 168 operation records and five event moves. All 168
retired operation IDs are absent; every non-null replacement names a current
operation. A bounded Git-blob ID comparison found, independently for each base:

| Pinned comparison base | Base operations | Removed IDs | Added IDs | Removed without a cutover record |
|---|---:|---:|---:|---:|
| Original `09e7cfea567bc5d35ad74f3237442ff6ece225be` | 223 | 162 | 36 | 0 |
| C0 local main `678b803a8cf2eebd10709cd9b1166cf142626a3f` | 223 | 162 | 36 | 0 |

Six current retired records concern IDs not in either base; they are not
fictional removals inferred from 223 − 97. Five event records move the existing
`clubs.*` event schemas from academy to school with recorded reasons. ID
membership/existence checks do not establish schema compatibility, consumer
migration, event payload compatibility or correctness of every reason. AC4 still
needs the real compat command against each separately exported base, with its
raw output and cutover review. No contract/generated output was changed.

For AC7, preserve the baseline's per-service suite verdicts separately from
individual case counts. Final candidate results are missing in every row:

| Baseline service | passed / failed / no-tests / skeleton / skipped | Current destination and comparison obligation |
|---|---|---|
| academy | 6 / 0 / 0 / 0 / 0 | Clubs moved to school; map Clubs cases, do not require a removed academy app |
| admin | 3 / 0 / 0 / 0 / 0 | admin boot/component/container |
| ai | 6 / 0 / 0 / 0 / 0 | AiCore in ai; retired billing clients require replacement mapping |
| commerce | 8 / 0 / 1 / 0 / 0 | Billing/Marketplace; retain Billing unit no-tests separately |
| community | 7 / 0 / 2 / 0 / 0 | Social/Messenger; retain Messenger application/integration no-tests |
| content | 6 / 0 / 0 / 3 / 0 | ContentStudio/Library; preserve three Library skeleton verdicts |
| files | 7 / 0 / 1 / 0 / 0 | Files; compare owner-only and owner-boundary separately |
| government | 7 / 1 / 0 / 0 / 0 | Government; historical integration owner-boundary had 3 failures |
| identity | 5 / 0 / 1 / 0 / 0 | Identity; retain unit no-tests |
| learning | 5 / 0 / 0 / 1 / 0 | Tutoring moved to content; preserve its skeleton disposition |
| moderation | 5 / 0 / 1 / 0 / 0 | Moderation; retired School commands need event-consumer replacements |
| notifications | 8 / 0 / 0 / 0 / 0 | Notifications; compare cases after catalog/category changes |
| platform | 8 / 0 / 0 / 0 / 0 | Platform; version/intent cases and corrected fixture isolation |
| public | 3 / 0 / 3 / 0 / 0 | Showcase; preserve original three no-tests verdicts |
| school | 19 / 0 / 1 / 0 / 0 | Five original school modules plus incoming Clubs; avoid double-counting academy |

Concrete case leads already retained in real receipts include Billing
`Inv06_46_SingleConsumePerRunTest`, `Inv41_ConsumeInCompletionTransactionTest`
and `LedgerConsumeAtomicityTest` → `PaidSettlementInvariantTest` + AiCore
`RunIntentTest`; `Inv48_BalanceGateTest` → `PaidSettlementInvariantTest` +
`ReserveConcurrencyTest`; `Inv78_PayingContextTest` → AiCore
`Inv46_48_CreditGateContractTest`. These are receipt `excluded/replaced_by`
declarations, not a finding that replacements all ran. The carrier also maps
retired sanction commands to Contingent sanction-event consumers and School
government-fact mirrors to `school.facts.read` / local facts. C2/C3 must finish
the old-case → executed current selector → reason crosswalk using final suite
files and the ledger. The aggregate passed comparison alone cannot close AC7.

The parsed p410 in-process proof (2 tests/50 assertions), p411 fake-driver
facts replay (24/113) and school census regression (2/9) each retain status
`passed`, runner/terminal exit 0 and zero failed/errors/skipped. Their paths are
`audits/target-architecture/p410-wire-proof-20261028/proof.json`,
`audits/target-architecture/p411-facts-20261028/replay-result.json`, and
`audits/target-architecture/p46-school-census-20261028/census-regression-tests.json`.
Their input digests are respectively `b5e00223113982c44dd028c745e6bb6be90f8c8ec16d10fd1b54f1ca9397fc21`,
`d923d0d159220877dab698eb61d0cc938303f6132c8fc134d29f63bcdbdd5a3a` and
`7fbc81f232c8a623888fdaeb8295bca4772c784c7aa6dda8a82eb7706ecf0a6d`.
All have `trace.revision=null`. No matching current scoped-input digest was
established here. The p410 executed file is
`modules/commerce/Billing/tests/Feature/Reservations/PreparedAiReservationWireTest.php`;
p411 executes School Analytics `HistoricalSchoolFactsReplayTest`, not a full
Government release; census executes SchoolOrg `TenantCensusWireTest`.
The p410 receipt explicitly defers `CreditGateTest` under
`pending:ai.owner-runtime-acceptance`. Historical PASS is preserved, but none
qualifies an entire owner/release candidate or fills a missing current outcome.

The two parsed image reports retain exit 0 at
`b6c6e715def4ac6eec780d89cb28334552722dcd` and its `-dirty` variant, tags
`edufy-review-cx/identity:local` and `edufy/school:afix`. Their differing old
lock hashes and absence of five current strict inventory results preclude AC10
reuse as current qualification.

An allowed targeted `planner get PLAN2 P4.5` read (exit 0, API revision
`sha256:7991cc91236e93768e982909f7fb984b528374d533f500177340f4d52ae3ed2a`)
preserves its registered result: original V6 RED, repair6 V6 not run, 19 Content
deferred non-PASS cases, exhaustive G-DET and full release runner pending P7.3.
Its historical V1–V4 were registered exit 0; none were rerun. This is a specific
unresolved outcome inventory, not permission to replay P4.5. Current mapped
selectors alone do not prove V6 or exhaustive G-DET. The coordinator must map
those original scenarios to candidate execution/replacement or an explicit
owner/trigger disposition before C3; no static PASS closes them.

## CI availability and applicable workflow

Read-only local inspection of `.github/workflows/tests.yml` confirms `Tests`
and `ci-gate.needs`: impact, workspace, isolation, db-clean-install, test-contours,
contracts, service-suites, quality, ci-negatives, composer-audit, secret-scan,
dependency-review and target-architecture. The audit matrix covers 13 apps plus
tools. The dependency-review action itself runs on pull_request; a push-only
job success does not prove that action executed. Inspect the event and actual
required steps when accepting CI.

The workflow pushes trigger on main / `*.x`; pull requests have docs/plans/Markdown
ignores. A branch push or documentation-only change does not guarantee a new
Tests run. Source definitions prove neither a run nor its success. No trigger,
remote, required job or check was changed.

Network is unavailable by authority, so current CI is UNKNOWN / pending
read-only inspection. The carrier's run `39799787382` at `388898bd` is secondary
evidence on another SHA. Observed remotes are origin `axiomasoft/edufy`, mirror
`edufier/edufy`, ci-mirror `codle/edufy`; none by itself establishes the rule's
`cordbox/edufy-mirror` checkpoint identity. The coordinator must identify the
authoritative repository/run and exact accepted head SHA (distinguishing a PR
merge SHA), inspect required job/step conclusions and retain raw evidence.
Do read-only CI discovery first. A new mirror/CI checkpoint remains prohibited
until the genuinely completed green local all/full run has verified exits,
counts and receipt; old harness/precommit PASS cannot substitute for it.

## Exact C1 disposition and pending preparation

**Confirmed product repair proposals: none. Exact product source/test/generated
write set: empty.** C0 did not execute runtime suites and did not demonstrate a
new domain defect. Missing evidence and stale ignored vendors are not grounds
to invent product edits, restore legacy APIs or rerun W0–W8.

The two historical documentation proposals were checked against current bytes:
`docs/03_Dev/ADR/ADR-007_service_cells_target_architecture.md:250` and
`docs/03_Dev/design/20_TARGET_ARCHITECTURE.md:55` already distinguish implemented
artifacts/structure from unconfirmed runtime/release acceptance, interrupted
gate19 and missing CI. Their hashes are respectively
`62074a1bc7cdb6af687e6e97004d72ddbbbca72219baf8ad7caa6d8388d815e0` and
`237cfd84cf7326a7c34d22fcbf43684fbbd282ff3183a96ea615a49f2b6223a1`.
The old START-HERE inconsistency was resolved by `d29e8d0…`. Do not redispatch
these already completed documentation changes as C1 fixes.

The concrete remaining preparation is:

| Owner / category | Exact affected paths or evidence | Next action and required outcome |
|---|---|---|
| Heavy-check coordinator / dependency environment | Ignored `apps/{admin,ai,community,content,files,government,moderation,notifications,public,school}/vendor/`; their existing composer.lock files are read-only inputs | Explicit install from existing locks in the established tools environment, without update/pins or bypasses; then canonical marker/metadata/path-mirror freshness and selected-app dependency preflight. Do not simply overwrite markers. Preserve original vendors for rollback under the established setup policy. No tracked product repair is proposed. |
| Coordinator / C1 handoff | Future `audits/target-architecture/closure-c1.md` only, under its own contract | Record evidence-backed no-product-fix disposition or amend scope/readiness for a specifically reproduced defect. A report-only writer cannot edit products. C1 corrections retain independent read-only review; this C0 has no dynamic review. |
| Coordinator / immutable inputs | Original base `09e7cfea…`, C0 main `678b803a…`, cached origin/main `14e08c3d…`, eventual candidate | Resolve main/source identity read-only and freeze candidate/main after C1; export two distinct contract-base directories. Run actual compat once per required distinct base, retaining exits/output. |
| C2 coordinator / runtime environment | Actual tools/app PHP, tools/PG image IDs/digests, PG version, Docker UID/GID and writable run roots | Verify before checks; use only canonical guarded run-owned disposable PostgreSQL. No dev/prod DB or `.env` target; module `_test` and dedicated clean-install naming remain distinct as specified by Test_Strategy. |
| C2 coordinator / missing qualification | AC table above; final gate impact/isolation/suites/DB outputs, release results, five separately tagged images and context pack | Execute only missing mandatory outcomes at the final checkpoint; inspect actual 13-app coverage, 8 populated contours and full AC8 criteria. Reuse matching raw results; do not assemble partial runs into AC5 PASS. New RED returns to a bounded, exact C1 repair and affected consumer checks. |
| C2/C3 / unresolved historical safety | P4.5 V6 RED, repair6 V6 NOT_RUN, G-DET deferred, 19 Content deferred cases, receipt replacements | Establish scenario/replacement mapping and actual evidence or explicit permissible disposition. No blanket pending→moved change or inferred PASS. |
| Coordinator / CI evidence | Candidate-matching Tests run and required job/step raw outputs in the authoritative repository | Read-only discovery is pending due network authority. Only after genuine local all-green may a new CI checkpoint be requested. |

The dependency setup command shape already used by this repository's workflow
is `COMPOSER_MIRROR_PATH_REPOS=1 composer -d apps/<service> install --prefer-dist
--no-interaction --no-progress`, executed by the coordinator in the established
tools environment for each explicitly listed app. It is a future setup action,
not a command run here or a replacement for canonical freshness checks. If
packages cannot be obtained under that authority, retain the exact environment
refusal; do not alter installed bundles, pins or external projects.

W9 and package integrations remain a separate program. FOUNDATION P5.5 / SocKit
and paused HYBRID keep their own obligations. The allowed
`knowledge/target-architecture#deferred` API read preserves triggers for staging
ops/restore/load/OTel, production provenance/signing, Vaulter capability tickets,
package readiness and the first real client. Their owner remains the owning
follow-on delivery/release, not this executor; these are explicit deferred
capabilities, not waived mandatory TARGET-ARCH ACs. No stage 3, merge, deployment,
upstream repair, benchmark repetition or tooling optimization was started.

## Bounded manual V2 continuation — 2026-10-31

> The following records the earlier executor observation. Its temporary evidence
> paths and the availability of the foreign final-audit note are historical.
> Present availability is stated in the current handoff observation below.

This is the single requested MANUAL_PENDING V2 continuation. The completed
reconciliation above is retained; the earlier candidate/readiness mismatch is
historical. Native `planner get PLAN2 P8.1` returned exit 0, item revision
`sha256:e676d500c2890dac6fcff6b6bc003f1434b88535540d86b5e26914bd77441f85`.
It supplies the existing procedure below; acceptance and authority were not
changed. The actual source C0 report before this continuation was 32,172 bytes,
SHA256 `dc6837557ba2ae4a0e75e01e84b1b667896601d1f0bcf1b99473da8fda16bb4c`;
its byte-preserved scratch copy is `/tmp/edufy-p81-v2-c0-before.md`.

Exact V2 procedure:

> Compare C0 report with each required input. Record HEAD, branch, dirty ownership, observed PHP/UID/GID and dependency state; pin original compat base and frozen main separately. For every AC1-AC13 record raw path, input/candidate identity, command, exit and applicability or explicit missing outcome. Inspect existing CI read-only. Source-identity differences for START-HERE.md and plans/ACTIVE.md must be explained separately. Enumerate each confirmed defect with exact product/test paths and module plus consumer commands; missing raw cannot become PASS.

**Observed manual verdict: pass.** This verdict means the C0 report meets that
reconciliation procedure. It does not qualify any missing runtime/CI outcome,
provide native admission, resume F1 or authorize C1–C3. The comparison was made
against the complete carrier and AC matrix supplied in this execution-input,
all eight required repository inputs, the current binding obtained through
allowed `get`, and the actual source report, with these observations:

| V2 requirement | Observation |
|---|---|
| Required inputs and candidate | All eight repository byte hashes match the execution-input. HEAD remains `d29e8d060982892c7d2e08a0e06fbc40a77c4ce4`, tree `61112b1b8b062cf363bc4640a2c8fef8e9da537c`, branch `feat/target-architecture`; tracked worktree/index diffs are empty. No candidate or required-input drift from the refreshed binding was found. |
| Dirty ownership | All 1,071 foreign stage-1 raw files retain inventory SHA256 `668e93c8ac4742a9b7db585137141bf1952d904da3503afe0eec116118bf5509`. The additional foreign final-audit note below is preserved. This report is the sole owned product path. |
| Environment and dependencies | Current version probes again observe host PHP 8.4.1, php8.4 8.4.27, php8.5 8.5.12 and UID:GID 1000:1000. The existing offline dependency table names ten apps needing preparation; neither that observation nor the three matching metadata sets is container/runtime qualification. Preparation and canonical freshness remain pending with the coordinator. |
| Separate bases | Original compat base resolves to `09e7cfea567bc5d35ad74f3237442ff6ece225be`; separately observed local main remains `678b803a8cf2eebd10709cd9b1166cf142626a3f`, cached origin/main `14e08c3ddbd626de2fb4b4a5abc6ff0ddaa1a3c6`. The report preserves both compat comparisons as unexecuted and leaves C2's final freeze to its coordinator. |
| AC1–AC13 | Every outcome above has its command/raw source and applicability limit or explicit missing outcome. Historical null revisions, interrupted gate19, no-tests/skeleton and Government failures remain visible. No missing command exit or candidate-bound raw result is inferred. |
| Existing CI | The local workflow inspection and foreign blocked note below were inspected read-only. No candidate-matching successful Tests run is available in these sources; network inspection remains pending under this authority. |
| Navigation identities | START-HERE's changed current bytes and committed navigation sequence are explained separately from the frozen ACTIVE snapshot. No frozen hash is asserted to identify live plan navigation; the live view remains registrar-owned. |
| Confirmed C1 defects | None are demonstrated. The exact confirmed product/test/generated repair write set remains empty, so no module/consumer repair commands are invented. The existing preparation table names the dependency setup and missing qualification work with owners and outcomes. |

One retained-evidence observation changed since the completed reconciliation:
`audits/target-architecture/final-audit.md` is now present as a **pre-existing
foreign blocked note**, SHA256
`6f2f9af0f687f8363b26e23a2ff0bf120f257e452124ae7df781a4deb9233b52`.
It describes the historical MANUAL_PENDING/equal-timestamp retry incident and
calls C0 partial; those are its recorded stop observations, not this manual
verdict or proof of current retry behavior. No native records or upstream code
were inspected or repaired to revisit that historical cause.

The same note reports a last-inspected
[Tests run 41055761742](https://github.com/axiomasoft/edufy/actions/runs/41055761742)
at `099cd96a`, failed before jobs started with a payments/spending-limit
annotation. This is attributed secondary evidence from the local note, not a
network verification in this continuation or an established current billing
state. Its SHA differs from the candidate. It supplies no successful required
job outcome and cannot qualify current CI. The earlier absence statement above
is now explicitly time-scoped; the foreign note was not edited or adopted as
completed C3 evidence.

## Verification and handoff limits

V2 was performed manually above and returned verdict `pass`; its exact procedure
and observed limits accompany the executor stage-report. V1 and V3 remain
conductor-owned command checks and were not run here. This Markdown-only change
adds no executable rule, checker, migration, API or schema; product tests and
generation are not applicable. Cheap proof consists of the documented
Git/hash/metadata/JSON reconciliation and direct Python whitespace/document
checks. The continuation proof is retained at `/tmp/edufy-p81-v2-proof.json`;
its command is `python3 /tmp/edufy-p81-v2-proof.py`. It checks required hashes,
candidate/base identities, unchanged foreign files and report formatting; it
does not execute V1, V3 or any runtime/CI acceptance suite.
No Docker/Compose call, container, network request, runtime test, heavy suite,
plan lifecycle command, commit or push occurred. Read/Grep/Glob file tools were
not exposed; narrow Python standard-library reads supplied file access, allowed
native `get` supplied plan material, and `apply_patch` supplied product editing.

The deliverable is this C0 report, with status `done_pending_checks`: report
acceptance V1/V3 belongs to the conductor, with the observed manual V2 verdict
provided for consumption. Runtime/CI qualification, dependency
setup, C1/C2 admission and C3's separate read-only auditor remain pending with
the named owners above. This report preserves all missing/UNKNOWN/INTERRUPTED/
historical RED states and does not mark F1 resumed or the architecture closed.

## Current V2 handoff observation — 2026-10-31

The exact V2 procedure quoted above was directly performed for this executor
handoff, against the actual source report and every required input. This
continues the same bounded assignment; no historical execution, native retry
incident or benchmark was replayed. Before this edit the source report was
38,298 bytes, SHA256
`443a457020e4b07bc006fd9383b100f15bbfbd4d85c55c7bd180cf344765b2cc`.
Its pre-edit bytes are retained in this executor's temporary evidence directory.
Allowed `planner get PLAN2 P8.1` returned exit 0 and API revision
`sha256:a9b43aa1b4081d7a42bb53bcc83ca77ab60d4af92f3579bec8f29b12345f1cf4`;
the V2 procedure is unchanged.

The eight required repository hashes, HEAD/tree/branch, original compat base,
separately pinned local main and cached origin/main all match the identities
above and the refreshed binding. The 1,071 foreign raw files retain inventory
SHA256 `668e93c8ac4742a9b7db585137141bf1952d904da3503afe0eec116118bf5509`.
The stage-1 manifest still has 35 matching non-plan entries and only the
separately explained START-HERE difference. Frozen ACTIVE remains a separate
historical identity; its live view was not read from the filesystem.

Fresh host version probes returned exit 0 with PHP 8.4.1, php8.4 8.4.27,
php8.5 8.5.12 and UID:GID 1000:1000. Read-only installed version/dist/autoload,
missing-package and lock-marker comparisons reproduce the dependency table
above, including ten apps needing preparation. The 14-lock fingerprint remains
`f30ca0abc3d8cfe4e8e3c9df1ad30a74802fa061ba0464835602eca64a2192c5`.
No dependency preparation, canonical vendor sync or runtime qualification ran.
The baseline retains 103 passed suite verdicts, 1 failed, 10 no-tests and 4
skeleton; those are historical suite verdicts, not current test counts.

Every AC1–AC13 retains its command/raw source and applicability limit or explicit
missing outcome. The gate directory still has zero children. The current local
workflow was inspected read-only and retains the required jobs, conditional PR
dependency-review action and trigger limitations described above. However,
`audits/target-architecture/final-audit.md` is **absent in this checkout**. Its
earlier presence/hash and failed CI run/billing attribution remain only the
earlier report's secondary observations; the underlying note is unavailable
here and was not recreated. No file was removed by this executor. Neither that
attribution nor the workflow definition supplies candidate-bound CI success;
network discovery remains pending. This availability difference does not
change any required input or qualify a missing outcome.

**Manual V2 verdict: pass — complete reconciliation with explicitly missing
qualification evidence.** No confirmed product defect or exact C1 repair write
set has emerged; no module/consumer repair command is invented. This verdict
does not certify readiness, resume F1, admit C1–C3 or close TARGET-ARCH.
V1 and V3 were not executed and remain conductor-owned. Direct Python document,
input-identity and foreign-preservation checks provide the cheap proof, retained
with the current observations at `/tmp/edufy-p81-v2-handoff-a1ctj7om.json`.
The handoff status remains `done_pending_checks`; only this report was edited.
