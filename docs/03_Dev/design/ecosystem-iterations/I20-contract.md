# I20 prerequisite — documentary staging and Government source authority

Date: 2026-11-06. Design reconciliation only, for existing ECOSYSTEM-EVOLUTION.
Execution: `edufy-eco-v2-I20-contract@d82e356c3fe0 executor.1`.
Inspected checkout HEAD: `8a2a4b9d201984c44c9152f258ad1bb231684cfd`.
Sole output: this document. No application, schema, grant, plan or ledger is changed.
**H01/H03 implementation and runtime qualification remain OPEN.** This document grants
no production completeness, historical closure, policy approval or new execution authority.

## 1. Retained obligations and evidence levels

[I19 H01/H03](I19.md) identifies the retained predicates below. The full original
numbered needs and readiness criteria remain the parent DoD; these rows isolate the
confirmed gaps rather than replace those predicates with a smaller acceptance test.
[Current remaining](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md)
and [delivery contract](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md)
keep Government reporting distinct from the internal T.2 attendance report.

| Retained predicate / original IDs, as mapped by I19 | Preserved outcome | Confirmed residual addressed here |
|---|---|---|
| H01 — Документарная заявка и допуск проверяющего; F08-rest, F12-government | Real documentary submit/resubmit and reviewer approval, current actor/object/version authority, revision/verdict reset, replay/unknown/rollback custody | Applicant trusted ingress and Files staging admission, committed-object visibility, exact old/new versions, retention and recovery contract. Reuse implemented reviewer admission/approval. |
| H03 — Достоверный школьный источник государственных отчётов; F09, C1.2-reconcile, C2.2-reconcile | Owner aggregates, proven historical roster and dataset completeness, durable bounded rebuild, fixed cuts/catch-up/reconcile and atomic publication; incomplete export denied and current Files/Government disclosure authority | Actual School capture registrations/epoch/baseline/closure, source sessions and pins, independent Government authority cursor, producer-bound reconciliation and annual publication custody. |

The [permanent follow-up](../../Product_Followup_Brief.md) supplies current problem and
readiness statements. I19 reports an earlier comparison against original HYBRID sources
and fifteen source hashes. This execution did **not** independently read those original
plan sources or reverify that historical comparison: they are outside the named plan reads
and no plan read API is exposed. Full original §1/§3 predicates with current source hashes
remain coordinator input M0 before any claim of complete parent qualification. No historical
PASS or FAIL is reclassified here.

Evidence labels used throughout:

- **Observed source:** behavior visible in the inspected owning implementation/tests;
  source inspection is not a successful execution of those tests.
- **Accepted design:** an existing recorded owner decision; its runtime obligations
  remain separate. This prerequisite does not ask for that decision again.
- **Proposal:** a bounded contract recommendation or uninstalled design surface;
  it supplies no route, grant, policy or runtime proof.
- **Missing input:** an exact owner artifact or approval needed by dependent work.
  Recording it completes this reconciliation; it does not unblock its implementation.

The [I20 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I20.md)
describes implementation and an `I20.md` design destination. This execution-input explicitly
selects a design-only prerequisite and `I20-contract.md`; neither the implementation scope
nor the other output path is adopted. No I20 implementation registration follows from this file.

## 2. Decisions already adopted; limits that still apply

| Existing authority | Reuse without renewed approval | What it does not supply |
|---|---|---|
| [Reviewer D1/A](../../Government_Reviewer_Admission_Design.md), accepted 2026-10-17, recorded accepted-version SHA-256 `a112ee311e1ae6273579ef99ad6ce4224d7f6db19d0140ed90b54f4ea3cbfd57`, Git `5010520a` | Identity session-authenticated interactive relay; distinct government/files credentials for one canonical reviewer; exact-version prepare before locks; fresh current rights under local effect fences | Applicant ingress/staging, document-moderator authority, automatic background credential renewal or atomic cross-service revocation |
| [Source coverage D1–D6](../../Government_Source_Coverage_Design.md), accepted 2026-10-17, recorded accepted-version SHA-256 `8123bb4959be3b083c6cf3ed056d687110a85eedd10e58ab09dfbedefbb7a81e`, Git `00c6e291` | School-owned continuous capture and committed cursor; additive v2 sessions/event; complete only with coverage/closure/GIA; H/J cut vector and reconciliation; annual staging/manifest/head; current export receipt/suppression preflight | Actual migrations, writers, wire registration, concrete closure/authority workflow, real baseline/history, load/freshness/retention budgets or conflicting-official-row amendment |
| [Current authority decisions](../../Owner_Actor_Authority_Questions.md) and Q05 in the Files catalog | Service authentication, canonical identity, object/action permission, processing consent and custody remain distinct; scanner is retired | Actor IDs, service bearers, K2 EXECUTE, retention hold, ParentLink consent or Teacher/Homeroom roles cannot manufacture document/report authority |
| [AiCore context](../../../../modules/ai/AiCore/CONTEXT.md), [state/effect contract](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md), [teacher journey](../22_TEXT_TEACHER_JOURNEY.md) | Actual domain owner performs and reconciles effects; BFF authenticates/adapts; AI confirmation is only proposal confirmation | Government submission, school approval, report disclosure or new business mechanisms in BFF/chassis |

Accepted-version hashes above are historical decision identifiers, **not** the hashes of
today's documents. Section 9 binds inspected current bytes separately. Government's two-second
production reviewer observation window, credential/receipt expiry checks and 200 ms lock
wait bound remain; testing overrides do not expand production authority. A revocation after
the final owner response retains the adopted observation race. Neither lane promises a
distributed transaction or revocation of bytes already disclosed.

## 3. Observed owner implementation and custody

| Owner / inspected definitions | Observed source | Remaining boundary |
|---|---|---|
| Government [MinistryVettingProcess](../../../../modules/government/Government/src/Contracts/MinistryVettingProcess.php), [handler](../../../../modules/government/Government/src/Application/Vetting/MinistryVettingProcessHandler.php): submit, submitAction, transitionAction, replaceBasis; [policy](../../../../modules/government/Government/src/Domain/Fsm/Policies/MinistryVettingPolicy.php) | Public local submit/fire accept actor ID and payload, no applicant credential carrier. Creation permits self or existing qualified ministry membership; applicant resubmit requires the candidate. Documentary submit and resubmit with either old or new file call legacy replacement. Resubmit increments owner basis_revision and clears request/case, prescreen completion and reviewer verification fields. | Local policy is not authenticated applicant ingress. Preserve its creation/resubmit distinction; reviewer administrator permission cannot stand in for applicant admission. |
| Government [HttpFilesReplaceAttachments::replace](../../../../modules/government/Government/src/Infrastructure/Clients/Files/HttpFilesReplaceAttachments.php) | Refuses HTTP when transactionLevel is nonzero. FSM documentary replacement therefore fails closed; moving it outside the transaction alone would lose binding/rollback guarantees. | Staging requires a real pre-lock owner protocol and local final binding, not a guard bypass or unqualified replacement callback. |
| Identity [RelayReviewerApproval::execute](../../../../modules/identity/Identity/src/Application/ReviewerRelay/RelayReviewerApproval.php); Government [ReviewerAdmission](../../../../modules/government/Government/src/Application/Vetting/ReviewerAdmission.php), [ReviewerPreparation](../../../../modules/government/Government/src/Application/Vetting/ReviewerPreparation.php) | Session-backed reviewer relay, ephemeral G/F, nonsecret bounded references, no automatic retry. Immutable S/P, full owner snapshot, singleton exact file version and input hash persist before Files IO. Unknown recovery is status-first; refresh/current-prescreen and locked revalidation precede approval. Approved result access reauthorizes current reviewer and retained binding. | Implemented reviewer path stays intact. Earlier passport paragraphs about absent reviewer routes/501 are historical and superseded by its locked-approval section. Broader parent custody recovery is still open. |
| Government [K2Binding::commit](../../../../modules/government/Government/src/Infrastructure/Files/K2Binding.php); [VisibilityWireHandlers::vettingPrepare](../../../../modules/government/Government/src/Presentation/Internal/VisibilityWireHandlers.php) | Local transaction calls existing files.commit_binding_v1 and records Government receipt. Files-only prepare callback permits current noncandidate reviewer for committed documentary in_review with completed stored prescreen; returns basis_revision. | No applicant staging/download grant, no permission for an uncommitted future object, no general Files SQL access. K2 approval use does not prove staging removal/replacement compatibility. |
| Files [PrepareAttachments](../../../../modules/files/Files/src/Application/Prepare/PrepareAttachments.php), [PreparedStatus](../../../../modules/files/Files/src/Application/Prepare/PreparedStatus.php); [Files operations](../../../../contracts/files/http/v1/operations.json) | Exact ordered immutable versions/revision retained; prepare expires after fifteen minutes. Status checks current actor/object authority before the same caller/P execution fence and observes absent/in_progress/prepared/consumed/expired without preparing or consuming. Catalog contains prepare/status and legacy attachment operations. | Existing status purpose is attachments.prepare for reviewer ministry_staff_verification; it cannot silently serve a new applicant purpose. A retained receipt is custody, not current disclosure permission. |
| [Government operations](../../../../contracts/government/http/v1/operations.json) | Reviewer approve/approval_status declared; no applicant documentary submit/resubmit operation in this catalog. Draft catalog labels alone prove neither absence nor runtime availability. | New applicant wire/Identity carrier and exact allowlists must be owner-specified; this file installs none. |
| Analytics [provider](../../../../modules/school/Analytics/src/AnalyticsServiceProvider.php), [SchoolFactsHandlers::read](../../../../modules/school/Analytics/src/Presentation/Internal/SchoolFactsHandlers.php); [v1 request](../../../../contracts/school/http/v1/facts.read.request.schema.json), [School operations](../../../../contracts/school/http/v1/operations.json) | Actual school.facts.read binding dispatches daily_dashboard, academic_year, contingent_counts and report_counts. Form-specific v1 schema is bounded and rejects extra properties. | Accepted v2 source-session family is not installed; do not append snapshot/session fields to frozen v1 or treat earlier handler names as the current registration. |
| Analytics [feed](../../../../modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsFeedReader.php), [reader](../../../../modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsReader.php); Journal [GIA counts](../../../../modules/school/Journal/src/Infrastructure/Government/SchoolAttestationCountsReader.php) | Daily absent projection is missing, present is partial; contingent/report remain partial. Academic-year metadata may be complete without certifying annual data. Counts use retained dated enrollment/employment/structure/documents and Journal GIA. Facts revision excludes observation timestamps; generation/as_of are time-derived. | Combined retained/live reads are not a pinned historical source cut. No aggregate or timestamp supplies absent history, closure, complete denominator or zero. |
| Contingent [observe](../../../../modules/school/Contingent/src/Infrastructure/Reporting/ContingentSourceCheckpoints.php); Journal [observe](../../../../modules/school/Journal/src/Infrastructure/Reporting/JournalSourceCheckpoints.php) | Bounded observations persist partial. Contingent names verified_opening_baseline_missing, authoritative_change_frontier_missing and, when present, undated_employment. Journal names authoritative_daily_closure_missing. | Observed row counts/revisions do not promote feeds, publish facts or implement Government capture. [I02](I02.md) is an internal attendance-source design, not H03 qualification. |
| SchoolOrg [census](../../../../modules/school/SchoolOrg/src/Presentation/Internal/TenantCensusHandlers.php), [migration](../../../../modules/school/SchoolOrg/database/migrations/2026_10_28_030000_create_org_school_census_generation.php); [context](../../../../modules/school/SchoolOrg/CONTEXT.md) | Current census is Platform-only machine-authorized, generation-bound and rollback-sensitive. org_schools mutation rotates a UUID; retained report context/inventories remain partial with unavailable report admission. | Census is neither Government grant, historical roster nor multi-dataset committed cursor. Do not add a cyclic SchoolOrg require on Journal or direct SchoolOrg SQL to Journal; owners expose local Contracts in the allowed direction. |
| Government [SchoolFactInputs](../../../../modules/government/Government/src/Application/SchoolFacts/SchoolFactInputs.php), [SchoolSourceCoverage](../../../../modules/government/Government/src/Application/SchoolFacts/SchoolSourceCoverage.php), [DeliveredGovernmentSchoolFacts](../../../../modules/government/Government/src/Infrastructure/SchoolFacts/DeliveredGovernmentSchoolFacts.php) | Validated whole envelopes retained per school/form/period; ordering uses generation then computed_at. Consumer requires complete source proofs bound to exact school/form/period/facts_revision, otherwise unavailable. | A defensive proof validator is not its School producer. Existing v1 ordering is not the proposed committed source cursor. |
| Government [jurisdiction change](../../../../modules/government/Government/src/Domain/Ministry/Actions/ChangeSchoolJurisdiction.php), [daily worker](../../../../modules/government/Government/docs/daily-stats-worker.md), [annual worker](../../../../modules/government/Government/docs/annual-contingent-worker.md); [context](../../../../modules/government/Government/CONTEXT.md) | Dated jurisdiction mutation/event are local transactional effects. Workers retain durable intent, lease/fence/checkpoint; daily has publication head/lineage, annual preserves first official school/date values/submission time. Annual membership is Government local scope, not global School roster. | Workers explicitly exclude source HWM/catch-up/reconcile. Annual whole-result manifest/head and global Government authority cursor remain unimplemented. Preserve workers and official custody. |

[Analytics context](../../../../modules/school/Analytics/CONTEXT.md) confirms partial history
and suppression before exposure. No School raw student/staff versions are delivered to Government;
the existing source reader's implementation is not permission to add foreign ORM/SQL access.

## 4. H01 dependent contract — applicant staging, proposal only

M1–M3 below must be supplied before implementing or positively qualifying this lane. The
recommendation is a narrow Identity-owned interactive applicant entry using current session
admission, separate ephemeral audiences and Government object policy, following the existing
relay's security pattern. **That applicant choice is proposed, not adopted D1/A.** Identity and
Government must name its actual carrier, operation/schema, allowed creation-on-behalf behavior,
freshness and current authorization response. No endpoint name, credential minting by actor ID,
cookie forwarding or reviewer grant is invented here.

Logical identity notation below is not a public schema or a claim of existing tables:

| Owner | Minimum immutable binding / custody required for a staging attempt |
|---|---|
| Government | Caller and stable applicant decision key A; canonical actor/subject/ministry; submit or resubmit; existing verification ID if any; exact committed old basis and basis_revision; proposed basis/reference/position/expiry and ordered new immutable version IDs; intended next revision; input hash; one persisted Files key P_stage; phase/error/receipt and final local outcome |
| Files | Authenticated caller, current canonical actor, owner-approved staging purpose/object/scope/revision; exact ordered version IDs and accepted version numbers/hashes; prepare key/input hash, expiry/status, consumed binding and old/new attachment custody |
| Identity | Current session/principal and ephemeral audience credentials; bounded nonsecret operation references only. No credentials in Government/Files intents, hashes, audit/outbox, jobs, session references, URLs or logs. |

The current singleton basis remains singleton; removal is an explicitly bound empty new set,
not an omitted field. For resubmit retain observed revision r and intended revision r+1; for
submit retain explicit object absence and reserved identity. **Government/Files must specify
how these map to the staging object's revision and K2 expected revision.** The reviewer's
in_review callback and existing approval K2 receipt are not evidence for that mapping.

Required sequence once those inputs exist:

1. Authenticate trusted ingress, online canonical identity and current creation/applicant
   object/action permission before sensitive reads or Files IO. Client intent is not owner
   observation. Denied/unavailable authority performs no new prepare, mutation or disclosure.
2. Commit a short Government-local reservation/intent before remote IO, binding A/P_stage and
   old/new snapshots. Government and Files must first approve the committed staging-object
   visibility model (M2). It must not expose proposed bytes or create applicant membership.
   An uncommitted final verification cannot be referenced by a remote callback.
3. Outside every SQL transaction/lock, use the actual Files staging protocol with the same
   P_stage, exact versions and owner-derived revision. New purpose/callback grants must be
   explicit; no fallback to legacy replacement, class-name target or government/null scope.
4. After Files prepare/status, discard old observations and refresh canonical identities,
   current applicant rights and Government basis/state. Recheck exact old/new set, intended
   revision, receipt/hash/expiry and policy under bounded local locks. No Identity, Files,
   Moderation, Platform or Notifications HTTP runs in that local effect transaction.
5. Apply only the approved local binding mechanism and Government FSM/audit/outbox/outcome
   atomically. If the existing K2 cannot express that staging transition, stop at M2 rather
   than expanding SQL rights. Submit creates the intended verification once; resubmit advances
   revision once and resets prior request_id/case_id/prescreen/reviewer verification. No old
   allow/hold/approval can survive as authority for the new basis.
6. A timeout/crash preserves A/P_stage/input/old-new custody. Query a current-authorized,
   producer-fenced staging status first. Absent permits only an exact-key retry after its
   authoritative fence; in_progress stays unknown, not cancelled. Prepared must match hash,
   versions/revision and expiry. Unexpected consumed without local outcome is reconciliation
   conflict. Expired/conflicting/abandoned stages retain evidence; no silent fresh key, orphan
   delete, new upload, rebind or automatic renewal hides an unknown effect.
7. An authorized terminal status returns the same local outcome without repeating prepare,
   binding, audit or outbox. Changed input/actor/object cannot adopt A/P_stage. A new explicit
   attempt follows reconciliation and current admission. Retention/erasure/hold and recovery
   responsibility for unused, pending and used versions must come from M3; no new legal TTL
   is inferred from reviewer prepare's fifteen minutes or intent's thirty-day minimum.

Current hold remains unavailable for approval/disclosure until a real current completed
Moderation outcome for its exact request/case/basis exists. Human moderation ingress/policy
is the separate H02 dependency, not work authorized by this prerequisite. The accepted
reviewer path is reused only after the applicant path has committed a reviewable basis.

## 5. H03 dependent contract — accepted design, runtime still missing

This section instantiates the responsibilities of accepted source D1–D6; proposed names
refer to that design, not installed operations. Concrete owner inputs M4–M9 still gate runtime.

| Owner | Source / proof / effect responsibility |
|---|---|
| SchoolOrg | Historical registry/existence/timezone/closure/tombstones and academic structure/calendar versions; capture epoch/registration manifest and shared School committed cursor through its local reporting port; verified historical roster, including departed/archived schools |
| Contingent | Enrollment/class episodes, employment/category dates and education documents; own capture registrations/baselines/versions, gaps and closure/correction witnesses |
| Journal | Attendance, marks and GIA inputs; own capture registrations/versions and authoritative closure workflow, including correction/reopen/revocation. Neither scheduler nor SchoolOrg SQL closes Journal data. |
| Analytics | Suppressed owner-derived aggregate calculation, source materialization sessions/cuts/pages/pins/receipts and School wire facade. It neither writes producer facts nor upgrades missing owner coverage. |
| Government | Independent dated jurisdiction/authority epoch/cursor and current access; durable generation selection, H/J cuts, work items/reconciliation/publication and official annual custody |
| Identity / Files | Identity supplies actual current principal protocol, not object grants. Files owns immutable delivery/version/status custody; export uses current Government authority and source receipt preflight. |

### 5.1. Capture and completeness

The manifest must enumerate `school_registry`, `academic_structure`, `enrollment`, `staff`,
`journal_daily`, `attestation_documents` (Journal GIA and Contingent education documents),
and `coverage_closure`, with owning tables/writers, required fields/formulas, registration
version/hash, valid intervals, witness/revocation authority and migration/import provenance.
Actual registrations must cover INSERT/UPDATE/DELETE, bulk/cascade and tombstones, including
non-ORM writers. Runtime cannot disable capture, truncate history or silently bypass a writer.

Accepted counter order is School reporting counter → owning rows → local audit/outbox.
The transaction assigns cursor/ordinal and stores source versions, invalidation and outbox
atomically; rollback cancels all of them. HWM is the last fully committed prefix, not sequence
allocation, timestamp, max(updated_at), delivered event number or census UUID. Two independent
writers must prove that an unresolved earlier writer cannot be overtaken. Capture gaps/import
bypasses break the epoch; repair cannot certify its missing past by resetting a counter.

Before the first business write, a real fresh-install witness establishes capture epoch,
cursor 0, registered datasets and verified-empty Edufy registry. An import or retained snapshot
establishes only its attested boundary. Earlier periods remain `unknown_before`; a partial
first day remains partial. Annual completeness requires the whole applicable
`[academic_year_start, snapshot_date]`, including staff, structure, documents and GIA, not a
complete academic-year metadata lookup. No claim covers schools/events outside Edufy.

For exact school/form/period/algorithm at H, complete requires **all** mandatory dataset
baselines, continuous registered capture through H, complete roster/applicability, no unresolved
required dates/links/import gaps, and current owner closure witnesses for the period. Journal
must supply its real closure authority/workflow; elapsed time or a successful job is insufficient.
Correction revokes affected closure; repeat closure binds the corrected revision. Closure may
not invent pre-baseline history. [I02](I02.md) concepts do not supply these Government proofs.

`partial`, `missing`, `unknown`, positively proved `not_applicable`, suppression and revocation
remain distinct. Zero requires a complete applicable empty dataset and complete roster witness;
empty/error response is not that witness. Null rates remain null where the formula has no
observations. Content/dependency revision excludes fetch/observation timestamps; effective dates,
recorded cursor, coverage cutoff and computed_at have separate meanings.

### 5.2. Authority, sessions and publication

SchoolOrg supplies the complete historical roster at H, including unknown existence bounds
that cannot safely be excluded; archive/delete today does not erase an earlier school. Ordered
pages include terminal proof/count/root; verified empty has its own complete registry witness.
Platform lifecycle acknowledgement and current census cannot be substituted.

Government pins its separate local authority cut J and intersects dated jurisdiction per day
(annual: snapshot date). A jurisdiction school absent from registry is `roster_mismatch`, not
silently skipped; a school without jurisdiction needs an exclusion reason. Current access is
checked separately from that historical attribution. School never supplies ministry authority.
The consistency boundary is a vector `(SchoolEpoch,H; GovernmentEpoch,J)`, not a simultaneous
global wall-clock snapshot.

Accepted additive v2 family `school.government_reporting_source.open/status/page/seal/reconcile/release`
and the minimal advanced event remain uninstalled proposals in the current wire catalog.
Implement producer schemas/registration and consumer adapter together, preserving v1. School
authenticates the Government reporting process, purpose and session/selection; existing
Platform-only census capability is not its grant. Ministry users receive no global source
session or raw School rows. Session/page cursors and receipts are bindings, never bearer grants.

Required bounded lifecycle:

1. Government commits selection/window/form/algorithm/suppression versions, request key/hash,
   generation and base head. Same key/changed selection conflicts. Open commits H0 and history
   pin in a short School transaction; Government saves H0/J0 under its own fence. No network,
   roster scan or aggregate materialization runs under delivery/SQL locks.
2. Analytics worker persists bounded immutable initial cut/pages, count/root and checkpoint
   under a live lease/token. Government verifies scope/epoch/cut/selection/ordinal/page hash and
   terminal proof before locally committing page output plus checkpoint. No mixed live reads.
   Adopted page limits are 1..128 rows and 512 KiB; oversized rows fail explicitly.
3. Seal fixes one H1≥H0 and durable pin; retry the same key/status after lost reply. Scan every
   marker in `(H0,H1]`, including nonapplicable ones, through scan_through_cursor=H1. Catch up
   late-effective corrections, new schools with IDs before a saved page cursor, tombstones
   and coverage changes. Events only wake durable intents; missing/reordered events cannot
   define the scan frontier. Independent J0→J1 changes also trigger recalculation.
4. Reconcile final roster/aggregate/coverage counts and roots at H1/J1, exact applicable keys,
   exclusions, absence of gaps/orphans/pending work. School producer returns its bound immutable
   receipt for source aggregates before Government attribution; Government separately proves
   its derived output digest and authority manifest. A locally invented receipt is not proof.
5. Finalize in one short Government transaction only with live token/phase, base-head CAS,
   matching receipt/cuts/checkpoints and unchanged local authority cursor J1. J changed:
   preserve pinned School cut and perform a new bounded authority reconcile; no switch yet.
   Complete/head commit together. Writes after H1 create a next dirty intent, not a rewrite
   of the published cut. Release pins only after durable publication or explicit abort.

Receipt binding includes consumer/purpose, session/generation, source epoch, H0/H1, cut,
selection and registration hashes, roster/aggregate/coverage roots and counts. Stable content
hashes and ordered canonical stream roots are independent of page boundaries/observation time.
Same epoch/key/cursor+hash is duplicate; lower cursor is stale; equal cursor/different content
is conflict/quarantine. A new epoch requires a new explicit session/coverage boundary.

Daily reuses its immutable publication lineage and window/school-window replacement semantics;
deleted/excluded rows inside the replacement window cannot reappear by inheritance. Annual
uses accepted D5 staging-before-official and a new whole-result manifest/head: reconcile first,
then bounded fenced official inserts/membership, finally publish the complete manifest.
First school/date values and submission time remain immutable. Only a matching complete proven
official row can be reused. Conflicting content/form/proof is `official_basis_conflict`; no
overwrite, silent promotion or automatic amendment. M9 owns any future correction decision.

### 5.3. Recovery and disclosure

| Failure boundary | Required custody and next action |
|---|---|
| Open/seal/reconcile reply lost; session preparing | Keep generation/session/request key and phase; status and same-key retry obtain the same cut/receipt. No replacement moving cutoff. |
| School or Government worker killed before/after chunk commit; stale takeover | Before commit replay the same chunk; after commit continue from persisted checkpoint. Only live token writes output/checkpoint/error/finalize. Pins outlive worker leases/processes. |
| Source partial/unavailable, gap, epoch mismatch, digest conflict, lost pin | Keep prior head, intent/error and old custody. Block affected publication/export; quarantine conflicts. Lost history proof requires new explicitly admitted session/epoch as appropriate, not completion of the old one. |
| Late correction/coverage revocation | Persist invalidation/dirty scope, preserve published bytes/provenance. Recompute relevant published windows; official annual conflict waits for M9. |
| Annual kill after some official rows or changed authority | Keep those rows and their submission times, resume matching inserts under fence. No complete annual head until full reconcile; changed authority/conflicting row blocks pointer. |
| Lost release/storage pressure/erasure | Lost release retains pin; explicit idempotent release follows durable outcome. Backpressure new admission rather than delete pinned proof. Approved erasure that destroys proof revokes coverage and blocks dependent form. |
| Restore/code rollback | Validate coordinated epochs/counters, versions/outbox/inbox, session pins, checkpoints and heads before resume; keep decoders for pending work. Stop new admission first, reconcile unknowns; code rollback does not delete or undo used custody. |

Only suppressed minimal aggregates cross School→Government. Current Government principal,
jurisdiction/action rights must precede each protected read/download and be rechecked for a
long export. Adopted D6 adds online receipt-status preflight for all source dependencies and
current stricter suppression before export disclosure: denied/revoked/unknown/unavailable or
unsafe re-suppression means deny/rebuild. It is not implemented by this document. A local
projection may boot/read without School HTTP and show pinned as-of plus locally known
invalidation; that is not instantaneous remote revocation or permission for a new export.
Government status is not School report status, and a hold is not disclosure authorization.
No sensitive persistence precedes actual current authority and approved processing,
retention/erasure and subject-map policy. Existing financial custody/reconciliation is unaffected.

## 6. Missing inputs and approvals — dependent work stays gated

These are missing concrete artifacts, not requests to reapprove reviewer D1/A or source D1–D6.
An owner-approved fixture may exercise logic only when explicitly labeled synthetic; it
cannot supply any production principal, approved policy, historical closure or live producer.

| ID | Accountable owner | Exact return input / evidence needed | Blocked dependent step |
|---|---|---|---|
| M0 | Coordinator / Government acceptance owner | Full retained HYBRID §1/§3 need/readiness texts and source hashes through authorized plan context, plus actual I19 registration/check provenance | Full-parent reconciliation/closing verdict, not completion of this prerequisite document |
| M1 | Government + Identity | Agreed trusted applicant carrier, canonical current actor protocol, audiences/session/revoke/freshness semantics, operations/schemas and current creation-on-behalf versus candidate-only resubmit policy mapping; actual entrypoint allowed/denied/revoke receipts | Any documentary applicant positive path; no reuse of reviewer admission as applicant grant |
| M2 | Government + Files | Agreed committed staging-object identity/visibility, purpose/callback and current object authorization; exact old/new singleton/empty-set and r→r+1 mapping to prepared/K2 revision; atomic replacement/removal compatibility and fenced staging status/reconcile contract | Staging IO and final submit/resubmit binding; current approval callback/status are insufficient |
| M3 | Files + Government, with Identity/security/processing owners | Approved pending/unused/used document retention/hold/erasure and orphan handling; custody owner/keys for expiry, unknown/consumed conflict and restore; actual credentials/allowlists, HTTPS and ingress/APM redaction configuration | Sensitive stage persistence/disclosure, cleanup or production activation; no invented retention period |
| M4 | SchoolOrg + Contingent + Journal | Concrete complete capture manifest: tables and every writer/SQL path, registration/formula versions, shared counter lock discipline, actual migrations/privilege guards and committed epoch/baseline witnesses with provenance; gaps declared | Any capture-complete source claim; retained rows/census/observations are insufficient |
| M5 | SchoolOrg; Contingent and Journal for their datasets | Historical Edufy roster/existence/timezone/calendar/structure proof at a cut and own dataset baselines/frontiers; actual current school-scoped closure decision workflow/authority, required fields, correction/reopen/revoke and witness binding, including GIA | Period completeness and historical denominator; scheduler or current roles cannot fill this input |
| M6 | Analytics + Government, with SchoolOrg capture port | Actual v2 schemas/catalog/producer/consumer purpose capability, bounded materializer/pin/status/reconcile/release and minimal event implementation; real source/consumer receipts; independent Government epoch/cursor/history and publication fence | H/J cut, catch-up, source receipt and atomic whole-result publication qualification |
| M7 | School source owners + Analytics + Government operations | Measured serial counter load/lock budget, materialization/page/history volume, agreed freshness/backlog limits and admission/backpressure behavior for the chosen scope | Go-live capacity/freshness claim; accepted bounded page defaults are not measured SLA |
| M8 | School/ Government processing-policy owners + Identity + Files as applicable | Approved processing basis, subject mapping, history/pin/receipt/lineage retention and erasure/revocation policy, authority to close/access/export and stricter suppression rule/version; no guardian or report rights inferred from ParentLink/teacher roles | Sensitive retention and production report/disclosure admission; pin preservation is not legal approval |
| M9 | Government reporting/business owner | Approved amendment/correction semantics for conflicting already-official school/date rows, or explicit decision to leave the conflicting generation blocked; preserved original values/time and provenance | Conflict resolution only. D5 already authorizes the additive manifest/head and forbids automatic amendment. |
| M10 | Moderation + Identity (H02 dependency, outside this write scope) | Real human held-decision producer/current document-moderator authority and persisted exact request/case/basis outcome, with current status and audit evidence | End-to-end held→reviewable approval only; does not block documenting or separately qualifying non-held staging |

Do not guess a missing artifact or substitute a mock to close its gate. Once actual inputs
arrive, the coordinator admits a bounded owning implementation with explicit source revisions,
affected consumers and write authority; this document launches no next iteration or migration.

## 7. Executable dependent negative and recovery scenarios

**Specification, NOT_RUN.** Each row gives setup, action and observable assertions for future
owner tests. Runtime tests must live in their owning module and be registered in the active
ledger before discovery by the coordinator/authorized implementation. Current brief selectors
`DocumentaryReviewerAdmissionTest|AuthoritativeSchoolFactsTest` are not found in the inspected
Government/Analytics test paths; they are proposed names, not successful checks.
Use guarded PG16, real owner runtime LOGINs/HTTP boundaries and separate process/connections
where stated. Authority/policy/baseline fixtures must say synthetic and cannot qualify M1–M10.

| ID / affected owners and consumers | Setup → stimulus | Required assertions / recovery |
|---|---|---|
| N01 / Identity, Government, Files (M1–M3) | Use actual applicant ingress with self and separately existing qualified creation-on-behalf; submit one accepted immutable version, request changes, resubmit replacement and removal | One verification/effect per admitted decision; exact old/new set; revision increments once; all old request/case/prescreen/reviewer verification cleared; no ministry membership from staging. Fileless behavior unchanged. |
| N02 / same (M1) | Repeat N01 with forged actor/body, reviewer-only administrator, different accounts/audiences, foreign ministry/object, expired/revoked session or unavailable Identity; revoke during Files IO | Deny/unavailable before new IO/effect/disclosure; fresh final observation rejects revoke committed before its owner response. No reviewer-to-applicant grant; retain unknown custody. Post-final-response race documented. |
| N03 / Government, Files (M2) | With old revision r stage exact v1→v2, then change basis/revision, file version/hash, target/scope or input while reusing A/P_stage | Conflict/forbidden, unchanged original intent and final state, no rebind or stale verdict. Include empty→file, file→empty and file→different-file; no client latest-version resolution. |
| N04 / same (M2–M3) | Drop real prepare reply or SIGKILL after remote commit before Government checkpoint; race status with the actual producer execution fence; retry same key; separately return expired or unexpected consumed | Unknown survives. Busy remains in_progress/unknown; fenced absence permits only exact-key retry; prepared hash/expiry match. Consumed without matching local outcome requires reconcile. No new ID or automatic approval/cleanup. |
| N05 / same (M2) | Two real applicant processes compete for A and then two resubmits for one r; inject failure after binding/audit/outbox/outcome and drop successful final HTTP reply | One admitted P_stage/effect. Rollback restores local FSM, revision, binding and audit/outbox/outcome together under approved mechanism; remote prepare retained. Authorized status/replay returns committed result once. All remote IO observed at transactionLevel=0. |
| N06 / Government, Identity, Files, Moderation dependency | Preserve existing reviewer tests T01–T16; give new basis an old allow/hold/request/case or forged complete verdict | No old verdict authorizes approval. Current hold/incomplete/unavailable remains closed. Existing fresh reviewer approval/status path reused; human producer requires M10, completion fixture cannot prove it. |
| N07 / SchoolOrg, Contingent, Journal, Analytics→Government (A01) | Attest empty epoch 0 before writes, create school at midday, close next whole local day with every dataset; request previous day/first day/next day and annual starting before boundary | unknown_before / partial / complete only for fully witnessed applicable day. Annual incomplete/export denied; metadata complete, elapsed year and current rows cannot promote history. |
| N08 / source owners (A02, M4) | Two real School connections: T1 holds counter while changing enrollment; T2 changes staff; open during T1; rollback then repeat with commit. Also bulk/cascade/delete, GIA and non-ORM writer paths | No overtaking; committed prefix includes all or none of each transaction's versions/counter/marker/outbox. Every registered writer captured; runtime disable/TRUNCATE refused. Missing registration/gap prevents complete. |
| N09 / SchoolOrg, Analytics, Government (A03–A04) | Enumerate archived A, in-window B, post-window C, Government-only D; separately verified empty; create smaller-ID E after base page before seal | A/B retained, C excluded with proof, D roster_mismatch blocks switch; only witnessed empty yields zero. E included via catch-up despite old page cursor; census/Platform acknowledgement cannot replace historical roster. |
| N10 / Journal, Contingent, Analytics, Government (A05) | After initial cut change old-effective mark/enrollment/GIA, delete class/school and revoke closure; seal and scan | Complete marker scan, final replacements/tombstones and new coverage hash; no inherited resurrection. Partial/revoked blocks publication/export; old publication immutable. Post-H1 change gets next durable dirty intent. |
| N11 / SchoolOrg, Journal, Analytics (M5, A01/A05) | Populate retained rows but omit authoritative closure, baseline or one annual GIA witness; then obtain owner closure and apply a correction | Initially partial/unknown, no official export/zero denominator. Qualified closure enables only exact bound period; correction revokes it until owner reclosure. Teacher/body refs/scheduler cannot close it. |
| N12 / Analytics source sessions, Government (A07–A08) | Kill materializer before/after page+checkpoint commit; lose open/seal/reconcile/release reply; duplicate/reorder/drop wake event; present skipped/foreign cursor, wrong digest/version or lost pin | Same keys retain H0/H1/pages/roots; pins survive process death. Pull scan_through=H1 catches lost events. Gap/digest/version/scope mismatch quarantined/denied, no head switch; lost release only retains pin. Lost proof blocks old session. |
| N13 / Government (A04/A06/A09) | Two real report worker processes; kill before/after commit and last checkpoint, wait actual lease expiry, allow takeover then release stale worker; race finalize CAS and change J before finalize | One output/checkpoint; stale token cannot write even error/finalize. Persisted cut resumes. Readers pin whole old/new head only; J change prevents switch until new authority reconcile; outside-window lineage survives. |
| N14 / Government, Analytics (A10, M9) | Stage complete annual, kill after first official insert; replay identical complete row, separately conflicting/partial immutable row | Identical proven rows reused without changing first values/submission time; partial set never becomes complete annual head. Conflict retains custody and blocks; no overwrite/auto-amendment. Daily namespace independent. |
| N15 / School, Government, Identity, Files (A11–A12) | Transfer jurisdiction/revoke grant during export; revoke source receipt, make School unavailable, tighten suppression; foreign caller/session/school and reused connection | Current read/download authorization and receipt preflight deny/unavailable; unsafe suppression denies/rebuilds. No raw IDs/credentials in wire/logs. Tenant context restored; no foreign SQL privilege. Local as-of projection can boot without School, confers no export permission. |
| N16 / all custody owners (A12, M3/M8) | Restore coordinated backup with pending stage/session/generation; separately remove pin/epoch evidence or request erasure; roll code back with unresolved outcomes | Compatible custody resumes same keys/cuts; incompatible epochs/pins/heads block, never silently reset. Used/pending custody and old decoder retained. Proof-erasing action revokes completeness; no fabricated history or orphan destruction. |

These scenarios extend the accepted reviewer T01–T16 and source A01–A12 matrices for the
specific retained gaps; they do not replace either full matrix or source qualification.
Affected consumers are Government approval/status and daily/annual publication/export;
source owners are Identity/Files and SchoolOrg/Contingent/Journal/Analytics. AiCore/BFF and
internal attendance-report components have no behavior change in this prerequisite.

## 8. Existing test evidence and verification boundary

| Inspected evidence | What can be reused / what it cannot establish |
|---|---|
| [FilelessVettingStagingOwnerTest](../../../../modules/government/Government/tests/Feature/Vetting/FilelessVettingStagingOwnerTest.php) | Source includes fileless revision/reset/rollback/concurrency and documentary submit plus three resubmit directions failing closed on legacy transaction IO. It supplies no applicant HTTP admission. Not run here. |
| [ReviewerPreparationOwnerTest](../../../../modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php) | Source includes login/relay/prepare/K2, lost reply/status fence, current revocation, stale basis, expiry, lock contention and post-effect rollback/replay. Accepted-byte and completed-Moderation fixtures, and named replacement no-op for resubmit, do not prove applicant staging or human moderator ingress. Not run here. |
| [SourceCompletenessCheckpointTest](../../../../modules/school/Analytics/tests/Feature/Boundary/SourceCompletenessCheckpointTest.php), [GovernmentHistoricalFactsTest](../../../../modules/school/Analytics/tests/Feature/Boundary/GovernmentHistoricalFactsTest.php) | Source asserts observations neither publish nor promote missing/partial feeds; retained dated counts/closed annual period remain partial. No capture-complete producer proof. Not run here. |
| [TenantCensusWireTest](../../../../modules/school/SchoolOrg/tests/Feature/Boundary/TenantCensusWireTest.php) | Source includes current census mutation/rollback/pagination/authority/verified-empty cases. No historical Government source or grant. Not run here. |
| [Locked-approval historical index](../../../../storage/hybrid/f08c2-locked-documentary-approval/index.json) | Historical child PASS with parent OPEN: Government 159/3753, Identity 90/799, Files 32/487 tests/assertions; nine deferred Government legacy files and broader qualification excluded. Counts are not executions against this candidate. |
| [F09 historical acceptance](../../../../storage/hybrid/f09-source-consistency/acceptance.json) | Retains V2 fail. This prerequisite neither reruns nor repairs that historical runtime check; no new GREEN is inferred from documentation. |

Per [Test Strategy](../../Test_Strategy.md), this documentation-only change requires scoped
link/structure/source-binding and whitespace checks, not runtime suites. V1 is withheld and
belongs to the conductor; no suite/gate is substituted for it. No runtime test is created,
registered or executed and unchanged GREEN suites are not repeated. Future owning checks use
`tools/bin/suite <service> <Module> <unit|application|integration> --filter=<actual class>`;
multiple tuples use sequential `--batch`, guarded PG16 and run-owned resources. Discovery
must reject missing/no-tests. No acceptance is inferred from an example selector.

Manual V2 procedure for this candidate: compare §§1–3 with the inspected definitions and
accepted decision headers; trace H01 through §§4/6/N01–N06 and H03 through §§5/6/N07–N16;
confirm every absent input has an owner/return condition, and every scenario distinguishes
setup/stimulus/assertion/recovery from actual execution. Section 9 fixes current source bytes;
the executor report binds the resulting document SHA-256 and records V2's actual manual verdict.
That verdict concerns reconciliation only, not any NOT_RUN scenario or parent runtime outcome.
Independent AGY Argon 4 review, route admission, native receipts/registration and any commit
remain with the conductor/coordinator under the
[orchestration contract](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md).
No independent review or approval is claimed by this document.

## 9. Current source bindings for the reconciliation

Paths are repository-relative; SHA-256 binds inspected bytes, not production qualification.
Historical accepted-version hashes and historical test receipts retain their separate meaning.
Only the explicitly named legacy plan Markdown files were read through the existing symlink;
no native plan JSON/generated view was read or mutated, and no lifecycle command was run.

| Source path | Current SHA-256 |
|---|---|
| `docs/03_Dev/design/ecosystem-iterations/I19.md` | `266135e071510f14648c9071e8e309363e884b0a4555efa793f3ba7598501d18` |
| `docs/03_Dev/Government_Reviewer_Admission_Design.md` | `07f871c6b05f7713148caa73a8a0d5193cc5bd26727a8650baae5da64dec8ebf` |
| `docs/03_Dev/Government_Source_Coverage_Design.md` | `7f094674579ec7896342a8b97ac20c02ac9e23d7a284b80b4d00178dd391a163` |
| `docs/03_Dev/Product_Followup_Brief.md` | `ce0c320ae00b58d8478ce6a00e7488bf0532ce6668ff3cebfaeef7eae7e56c0f` |
| `docs/03_Dev/Owner_Actor_Authority_Questions.md` | `531555a507801ceab66f6f51ab7ab5ed56c11a3fc2aaea76d93dc3672b08df42` |
| `modules/government/Government/src/Contracts/MinistryVettingProcess.php` | `dec3a623e3c64e8628b1ad9eb452f832a3c9859b9535f7414958e8ca887c5932` |
| `modules/government/Government/src/Application/Vetting/MinistryVettingProcessHandler.php` | `f1fcf6816bb11061e9094f465a58ee85db91c4be516d8572644ae48eff793425` |
| `modules/government/Government/src/Domain/Fsm/Policies/MinistryVettingPolicy.php` | `d03ae780cb04e79137af3526a9eb3993c71f1bd48f3d4e7d30f78baff577630a` |
| `modules/government/Government/src/Infrastructure/Clients/Files/HttpFilesReplaceAttachments.php` | `9340b82d3c78f815f67ae35137fa3fe9e52290c25cf537bb2b3d5307455d1651` |
| `modules/identity/Identity/src/Application/ReviewerRelay/RelayReviewerApproval.php` | `ffbbfde5e852e762ce54dd31541209e43e0f3e0e62ee138bdf5e028b9dcba1ba` |
| `modules/government/Government/src/Application/Vetting/ReviewerAdmission.php` | `ff9bbd5c02ce7adddf67121c42931ed6bfdb9bfe9be033658436622cf8f57230` |
| `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php` | `f13a1e5e9d8b9b13b1b9fdda8716b39319574ddc2413cc87c3a8785747c502e0` |
| `modules/government/Government/src/Infrastructure/Files/K2Binding.php` | `83cd0016f41d6128a7f05b7fd83cd283ea37106ddd28f495e61d1a075d7b50e3` |
| `modules/government/Government/src/Presentation/Internal/VisibilityWireHandlers.php` | `aa86efddd35e5a5264d341dcef8fbf7064e8c903722745fc4840ceb62fafb6b8` |
| `modules/files/Files/src/Application/Prepare/PrepareAttachments.php` | `d2bd2be07c371597cf1465154ea0117d3902961def30feb99b42efeeaa8ddcfa` |
| `modules/files/Files/src/Application/Prepare/PreparedStatus.php` | `48ba86a3873e5de7caa107531fecaef7f3a92054737e7521f034016261a35f0b` |
| `contracts/government/http/v1/operations.json` | `9df462fe364ac774d616ca4a508d27848762cbf620194a0bfece8c4aa6ef711d` |
| `contracts/files/http/v1/operations.json` | `cdfc9b84f234f999fd671bec6add028bcc3f7408cd6e57fd5e5c8a76c9acc14e` |
| `contracts/school/http/v1/operations.json` | `8682eaa736a8c1570ec7cdd6e8da4c6644052dbb443d3762b7040a85c505f132` |
| `contracts/school/http/v1/facts.read.request.schema.json` | `fbf83ecd2dabc520e9292f3fd9454d9cb5bed03464b6e9a445aad047e7f2b790` |
| `modules/school/Analytics/src/AnalyticsServiceProvider.php` | `8ed95e5f5956aba488a65c054d787fc9b7e7829f445ad9777e3830dbb2c324a0` |
| `modules/school/Analytics/src/Presentation/Internal/SchoolFactsHandlers.php` | `1e12db3fde331729ad8d880f5436d86128ee16a95e38a5e3584e717bcffbd17a` |
| `modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsFeedReader.php` | `6db1227fc056ced2f232d252f398a7ac0b28c52ec95e936369374d06dc830938` |
| `modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsReader.php` | `37dc63a708653d4f3036f14658764b0fa747d2835645229cc747fcc630b358c2` |
| `modules/school/Journal/src/Infrastructure/Government/SchoolAttestationCountsReader.php` | `28490f3167461b4f1f803e03db38e3194e6fe7c490a2bed5046841d2f56ce848` |
| `modules/school/Contingent/src/Infrastructure/Reporting/ContingentSourceCheckpoints.php` | `8852bb636fedc44d61194f07b52ef8f2cb7b60c978eab3964c9b2d1508877f90` |
| `modules/school/Journal/src/Infrastructure/Reporting/JournalSourceCheckpoints.php` | `a28f891ebbb5a3b3441d96021d39977bb0a07989ad5b66f4dee058e7f1893876` |
| `modules/school/SchoolOrg/src/Presentation/Internal/TenantCensusHandlers.php` | `64b1cffb035a7aa9d4379e65a16709c7e2de467f75ef2c1566616a168c484e3c` |
| `modules/school/SchoolOrg/database/migrations/2026_10_28_030000_create_org_school_census_generation.php` | `ca97881e98a054509e3cd5ae10c82f8cd5bd7e51781c054475dea6167086597e` |
| `modules/government/Government/src/Application/SchoolFacts/SchoolFactInputs.php` | `036f107b0dcb8db17f5ec2748de74939bb440c9b2a56e5ed709a55b66b4bb88b` |
| `modules/government/Government/src/Application/SchoolFacts/SchoolSourceCoverage.php` | `d7fa05db76e8259d842083b996bf48b350f79df0ad8c6a0b6919683a53512121` |
| `modules/government/Government/src/Infrastructure/SchoolFacts/DeliveredGovernmentSchoolFacts.php` | `500ffd1d1eaf3bd4d1e5a3ab1829a8dde015f87298b183151fd372ac9a4001af` |
| `modules/government/Government/src/Domain/Ministry/Actions/ChangeSchoolJurisdiction.php` | `9794b0b56467c5672ecd4a770c3a71329131cd9dd0cb9b06e15e3501151dc4b7` |
| `modules/government/Government/docs/daily-stats-worker.md` | `180d7a983d4fc5394d97087b2835bc19d8249dd8f9f2f0ef120d317832ca7a43` |
| `modules/government/Government/docs/annual-contingent-worker.md` | `618719b3f3e7a6f92c33efff5fd0594b1d702fea566997da45b723462ad9ebc3` |
| `modules/government/Government/tests/Feature/Vetting/FilelessVettingStagingOwnerTest.php` | `baaecc6eb3ad7655cfb451af268d7f5a7eebd7bdee820b284a65afc7d65aafc1` |
| `modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php` | `6c2db6920367c7e3e473147f2d3ab1604158dd98af63c23767c65fc7152a44b2` |
| `modules/school/Analytics/tests/Feature/Boundary/SourceCompletenessCheckpointTest.php` | `c52c6d895d1508f503fbe01f83041c81b2ce48433a16519dc861a7680bec6137` |
| `modules/school/Analytics/tests/Feature/Boundary/GovernmentHistoricalFactsTest.php` | `fa09cf17ee22664852485b75168cb5ef17805d2ff688232efc4cba17b60f3e1e` |
| `modules/school/SchoolOrg/tests/Feature/Boundary/TenantCensusWireTest.php` | `dbd552eefe99d6177e6a8c4eed87a22d5f610097d70861323c39c9ff73993a7a` |
| `storage/hybrid/f08c2-locked-documentary-approval/index.json` | `1b4e36a2b4b290b7bc412ec1fbac1404feeb9713cb3a69f409b75ad63fffd4ef` |
| `storage/hybrid/f09-source-consistency/acceptance.json` | `d3cb5d7c6dc470ef14ba2cf668062ba7466da6edd4eab349ccccd9f9489fa2ad` |
