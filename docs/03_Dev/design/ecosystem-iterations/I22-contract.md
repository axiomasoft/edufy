# I22 prerequisite — school usage and money-account authority

Date: 2026-11-06. ECOSYSTEM-EVOLUTION, N1.5/B.1, retained H05/H06.
**Design/reconciliation only.** Source checkout HEAD:
`f286d7aa331a7f1423062e45a104076b9b3e7252`; clean worktree observed before this addition.
This prerequisite proposes the missing usage/read and authority contracts. It implements
no endpoint, producer, schema, financial permission, migration or runtime qualification.
H05 remains an implementation gap; H06 remains an external policy/producer gap.

## Scope, inputs and adopted decisions

The current [I22 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I22.md)
names an implementation and a design fallback `I22.md`. This execution-input explicitly
authorizes only **I22-contract.md**, as a design prerequisite. No alias, other deliverable,
plan state or implementation status is created. The parent
[remaining](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md) and
[delivery DoD](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md)
remain intact, including N1.5 recovery and separate B.2 qualification/cutover.

AGENTS.md, START-HERE.md, [Test Strategy](../../Test_Strategy.md), the current brief,
[orchestration ownership](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md),
and the AiCore, Analytics, Billing and Identity CONTEXT files were read. Native predecessor
register/check/reviewer receipts and an actual `confirmed_usage_account_predicate_gaps`
receipt were not supplied or independently verified. The comparisons below establish
source gaps, not native acceptance. Coordinator owns dependency/reviewer admission,
registration, plan/evidence updates and commits; this document cannot substitute for them.

| Adopted input | Consequence retained here |
|:--|:--|
| [Current School AI decision](../../Owner_Actor_Authority_Questions.md), corroborated by [Product Followup](../../Product_Followup_Brief.md) | School accounts for who used/spent what; Edufy billing is centralized. Direct school top-up is excluded. Historical D2/D3 school wallets, budget managers, tariffs, quotas and limits are not usage prerequisites. Payment arrangements remain undecided. |
| [I18 KEEP](I18.md) | Billing remains the sole money/credit/account/reservation/ledger writer. AiCore retains run intents and execution facts; Analytics owns permitted derivatives. MIGRATE remains none. A usage event neither spends nor grants entitlement. |
| [I19 H05/H06](I19.md#h05--school-ai-usage-and-cost-accounting) | Known execution usage before capture and after release must count once. Service-only success and matching school/account references do not establish legitimate holder authority. Reuse existing settlement/recovery rather than rebuild it. |
| [N0 state contract](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md), [text journey](../22_TEXT_TEACHER_JOURNEY.md) | Invocation usage, RuntimeBinding/epoch and outcome inbox are designs, not installed APIs. Current principal proof and school/object grants are separate. Private output stays behind its current disclosure/payment/consent checks. |

No school AI classification can be inferred from teacher/student role, zero estimate,
entitlement, service bearer or a client flag. The adopted usage-only direction does not
cancel, release, reprice or reclassify existing held/captured/expired financial obligations.

## Actual owners and source observations

These are static observations of the candidate's owner definitions, not newly run tests.

| Owner/source | Present behavior | Missing predicate / limit |
|:--|:--|:--|
| AiCore [AgentRunRequest::requestHash](../../../../modules/ai/AiCore/src/Contracts/AgentRunRequest.php), [StartAgentRun::run](../../../../modules/ai/AiCore/src/Application/Run/StartAgentRun.php) | Request identity binds immutable body, with nullable initiator/student. Current entitlement/consent precede admission; task/execution/link commit locally together. | No trusted school-metered classification field or complete usage producer. Body attribution is not proof of the originating principal. |
| AiCore [RunIntentGate::admit](../../../../modules/ai/AiCore/src/Application/Run/RunIntentGate.php) | Positive admitted estimates reserve `school:<school>`; retry retains the admitted amount even if the catalog becomes free. | Existing paid admission cannot be bypassed by changing an estimate or by this document. |
| AiCore [AiRunExecution](../../../../modules/ai/AiCore/src/Domain/Models/AiRunExecution.php), [base migration](../../../../modules/ai/AiCore/database/migrations/2026_10_15_150000_create_ai_run_executions_table.php), [ExecuteRunExecution::execute](../../../../modules/ai/AiCore/src/Application/Run/ExecuteRunExecution.php) | Durable school/task/execution identity; one provider attempt. Validated result/model/token counts/latency are stored privately before settlement. Uncertain calls are not blindly replayed; the original call can return a late known result. | Prompt/text are sensitive. The inspected execution has started_at and mutable created_at/updated_at, no immutable completion-time/usage-period witness. Invalid/lost results do not establish known usage. |
| AiCore [LlmResult](../../../../modules/ai/AiCore/src/Contracts/LlmResult.php), [SettleRunExecution::finish](../../../../modules/ai/AiCore/src/Application/Run/SettleRunExecution.php) | Result has text/model/tokensIn/tokensOut/latencyMs. Release retains the execution result; capture finalization copies metering/output to task. | No actual monetary provider price. Task metering misses known results not finalized through capture and must not be summed alongside execution metering. |
| AiCore [CreditSpendReport](../../../../modules/ai/AiCore/src/Application/Reconciliation/CreditSpendReport.php) | Sums confirmed Consume entries using exact credit arithmetic, school-local task/reservation attribution and unknown buckets; ambiguous reservation matches refuse. | Not an enumeration of executions. Its task_count counts attributed ledger entries, not an authoritative invocation denominator. Capture time is not execution time. |
| School Analytics [BillingSource](../../../../modules/school/Analytics/src/Application/Sources/BillingSource.php), [HttpCreditLedger](../../../../modules/school/Analytics/src/Infrastructure/Clients/Commerce/HttpCreditLedger.php) | Existing consumed/granted percentage is null without an account or positive denominator. Bounded pages validate account/school/window/sequence/frontier; a later failure aborts the calculation. | Credit burn rate is not usage, actual cost or execution coverage. Current day windows use inclusive end-of-day seconds, not the proposed usage interval below. |
| School Analytics [provider::commerceActivity](../../../../modules/school/Analytics/src/AnalyticsServiceProvider.php), [SchoolAnalyticsJob::writeSchoolDate](../../../../modules/school/Analytics/src/Application/Daily/SchoolAnalyticsJob.php) | Actual provider uses SCHOOL_COMMERCE_URL/CREDENTIAL, otherwise unavailable adapters. Sources are read before the local projection transaction. | CONTEXT and the adapter comment describe SCHOOL_BILLING_ENABLED/analytics.billing opt-in that is absent from this provider. That documentation is not installed activation/approval. No wiring is changed here. |
| Billing [ReservationHandlers::authorizeCommand](../../../../modules/commerce/Billing/src/Presentation/Internal/ReservationHandlers.php), [registerWire](../../../../modules/commerce/Billing/src/BillingServiceProvider.php) | Platform reservation commands; retained commands bind existing reservation to authenticated service caller. Durable `bil_wire_commands` supplies command custody. | Reserve returns service identity without proving human/holder financial permission. The registry is not a grant producer. |
| Billing [SchoolCreditReadHandlers](../../../../modules/commerce/Billing/src/Presentation/Internal/SchoolCreditReadHandlers.php), [ReadSchoolCreditActivity::entries](../../../../modules/commerce/Billing/src/Application/Ledger/ReadSchoolCreditActivity.php) | School/subject/account consistency; current account binding rechecked on every bounded ledger page. | A caller selecting a matching foreign school/account pair is not thereby authorized. Actor-specific read/replay permission is missing. |
| Billing [CreditAccountResolverImpl::resolve](../../../../modules/commerce/Billing/src/Infrastructure/Gate/CreditAccountResolverImpl.php), [ReserveCredits::reserve](../../../../modules/commerce/Billing/src/Application/Reservations/ReserveCredits.php) | Resolver uses first `value(id)` across supported school holder aliases; reserve locks up to two matches and rejects ambiguous school holders. Reserve locks capacity including unsettled expired holds. | No verified actual ambiguity inventory or accepted read-selection rule. A first match is not authority, uniqueness proof or a safe canonical-account policy. |
| Identity [ExchangeActorCredential](../../../../modules/identity/Identity/src/Application/Principals/ExchangeActorCredential.php), [ValidateActorCredential](../../../../modules/identity/Identity/src/Application/Principals/ValidateActorCredential.php), [School permission client](../../../../modules/identity/Identity/src/Infrastructure/Clients/School/HttpSchoolPermissionReader.php) | Ephemeral audience-bound principal/session/revision/expiry/revoke validation. Scoped issuance is limited to School source provenance; current granting-role facts come from School, with denial distinct from unavailable. | No financial holder/account/action grant. Stored delegated-AI validation invariants are not an exposed issuer. School roles are not usage-report or money permissions. |
| AiCore [HttpActorPrincipal::accountId](../../../../modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpActorPrincipal.php) | Current contextual principal consumer permits only `ai.runs.request/read/decide`. | It cannot authorize a new school/period usage read by reusing `ai.runs.read`. |

[AI v1 operations](../../../../contracts/ai/http/v1/operations.json) have no school/period usage
read. [Commerce v1 operations](../../../../contracts/commerce/http/v1/operations.json) declare
reservations reserve/capture/release/renew/status, entitlements.check, credit_accounts.resolve
and ledger.read; actual handlers above determine served scope, despite draft reservation
catalog examples using school scope. Account resolution is declared for Analytics; ledger
reads for Analytics/AiCore; AiCore consumes settlement, with Content also a declared reserve/
release consumer. Declarations alone do not qualify every consumer.

The existing [reserve schema](../../../../contracts/commerce/http/v1/reservations.reserve.request.schema.json)
accepts positive integer minor_units, `credit` or compatibility `XCR`, scale 10000 per credit.
The [ledger request](../../../../contracts/commerce/http/v1/ledger.read.request.schema.json)
uses account/from/to/after_seq/through_seq/limit/reference, capped at 500; the
[response](../../../../contracts/commerce/http/v1/ledger.read.response.schema.json) supplies
exact four-decimal entries, school_holder_id and pagination, not execution completeness.
Keep these protocols and their existing inclusive ledger time semantics unchanged.

## Proposed once-only usage fact and projection

Everything in this section is a dependent implementation contract, not a new accepted wire
schema or financial policy. AiCore owns its source and sole authoritative writer. School
Analytics consumes an authorized read and owns only its local derived projection; no foreign
SQL, shared transaction, BFF business mechanism or second ledger is introduced.

1. **Identity.** One logical legacy fact key is `(school_id, backend=legacy,
   execution_id)`, backed by the owning task/execution relationship, not text hash, ledger
   entry, settlement operation or observation time. Native operation/body refs remain
   immutable and nullable legacy refs remain unknown. Repeated delivery/recovery of that
   execution does not increment usage. Two intentional executions remain two facts even
   with identical text. A future package fact uses its authoritative Invocation ID; multiple
   Invocations/fallbacks in one Run are distinct calls. An admitted explicit origin mapping
   prevents counting a shadow legacy execution and package Invocation for the same call.
   Mapping/RuntimeBinding qualification is still missing; no historical Invocations are invented.
2. **Source.** Record validated known quantities when the private execution result commits,
   independently of capture/publication/teacher confirmation/release. Usage persistence and
   recoverable delivery intent must share the local source commit, or use an equivalently
   qualified recoverable owner journal; a fire-and-forget after-commit job is insufficient.
   The usage envelope contains no prompt, result text, learner content, credential or raw
   provider error. Recoverable identifiers stay owner-private unless the read policy permits them.
3. **Attribution.** Bind school, agent, nullable initiating canonical actor/student, source
   provenance and trusted immutable classification at admission. The producer must distinguish
   a proven non-personal/not-applicable student from a missing legacy student, and authenticate
   actor provenance rather than copying a body ID. Unknown/ambiguous person or agent stays in
   an explicit unknown bucket; never infer it from current teacher/roster, a reservation or a
   surviving task. Unproven school attribution cannot enter any school's aggregate and limits
   completeness unless the owner proves that work inapplicable to the selected school.
4. **Measures.** Preserve tokens_in/out as nonnegative counts, latency_ms as milliseconds
   and model ref when supplied by the validated source. Cache/audio/provider/deployment facts
   need their own actual producer and units; absence is unknown/not_applicable with basis,
   never an inferred zero. Record estimate with its original basis/version separately from
   observed usage, confirmed consumed credits and actual provider price/currency. No adopted
   tokens→credits→RUB conversion or rounding policy exists. Credit strings stay scale four;
   the compatible unit label must not change inside an existing command body.
5. **Revision/correction.** Initial fact has revision 1. An owner correction names the same
   logical key, next revision, predecessor/correction ref and replacement quantities/status;
   it does not emit a second additive fact. Same key/revision/same canonical bytes is a no-op;
   same key/revision/different bytes conflicts; stale revisions cannot overwrite newer ones.
   A missing predecessor leaves the derivative unresolved until an authorized source reread.
   Retraction is a retained revision/tombstone, not silent deletion or a money refund.
   Original school/classification/admission and financial binding are not rewritten by a
   correction. Reattribution proposals preserve provenance and require owning correction
   rules; they cannot transfer custody between schools/accounts.
6. **Consumer commit.** Analytics atomically records accepted source key/revision and its
   contribution/checkpoint in its own transaction, after remote reads. Replace the previous
   contribution when a correction changes a permitted bucket or period; do not add old+new.
   A crash cannot commit a marker without its contribution or vice versa. A multi-page read
   stages a generation; publish its pointer only after every page and coverage check succeeds.
   Resume the same snapshot if still valid and authorized; otherwise abandon staging and
   start a new snapshot without exposing a partial successful total. Used history survives
   rollback, and source gaps do not silently reset checkpoints.

For a frozen source frontier F, a metric subtotal is the sum of the latest non-retracted
revision at or below F for each distinct eligible fact key. Task totals and ledger Consume
are never additional usage operands. Complete aggregation requires the separate source
coverage evidence below; successful dedup alone proves neither history nor completeness.

## Proposed exact school/period read and honest unknowns

Working design name: `ai.school_usage.read`, POST `/internal/v1/school-usage/read`, owner
`ai`, consumer `school/Analytics`. This is **not present in v1**, not an authorization grant,
and not a reserved/approved public API. Owners must adopt/register the actual contract,
handler, consumer and authority protocol before implementation admission.

| Proposed input | Required binding / validation |
|:--|:--|
| Standard operation/correlation context; school scope, owner=ai, purpose=school_usage.read; current ephemeral actor proof | Authenticated School service plus current Ai-audience principal and independently approved school/action/read permission. A scheduled machine/obligation reader requires its separately approved authority; null actor is not a default positive. |
| school_id, from_utc, to_utc, period_basis_ref, timezone/rule revision | Envelope school equals selected school and authorized object. Finite half-open `[from_utc,to_utc)`, from < to; approved business-period/timezone mapping and immutable attribution basis required. No implicit server timezone. |
| snapshot_ref=null and cursor=null on first page; both bound on continuation; limit 1..500 | Owner-issued opaque cursor pins caller/principal binding, school, purpose, period/basis, source generation/frontier, projection version and page position. Maximum 1000 pages is a proposed read budget, not a financial limit. Missing/changed/expired pin fails rather than restarting mid-read. |

The **business period basis is not decided here**: dispatch time, provider completion and
owner recording time can place a cross-boundary call differently. Product/AiCore/School owe
the accepted basis, timezone/DST mapping, late-result/correction rule and immutable timestamp
producer (M2 below). Existing updated_at changes during settlement and cannot be that witness;
started_at is not completion. Legacy missing time remains unassigned/unknown, not charged
to today's period. The half-open usage proposal does not reinterpret old ledger dates or
silently adopt completion-time accounting. Until M2 exists, a complete business-period total
cannot be served; any permitted known subset must say what its time evidence actually is.

Proposed response: echoed school/period/basis, snapshot_ref, source generation/frontier,
source/projection revisions, observed_at, coverage interval/baseline reference and status,
bounded aggregate rows and next_cursor. Rows group only by policy-permitted agent/initiator/
student dimensions, including explicit unknown buckets. Internal fact IDs, recipient lists,
prompt/output and credentials are excluded from the school summary. Names/contact enrichment
or person-level disclosure require their own policy; authorization to a school total is not
authorization to every student row. Response allowlist/suppression is decided in M4.

Each metric carries known_subtotal, exact_total (nullable), availability/reason and a count
of unresolved contributions when knowable. If the source universe is not bounded, that count
also remains unknown. Source inventory coverage, quantity availability, attribution quality
and monetary-price availability are separate axes:

| Observation | Required meaning |
|:--|:--|
| Complete admitted baseline, continuous committed frontier for the full interval, all pages verified, all applicable quantities known | Exact usage total may equal the known subtotal. A verified empty applicable set may return zero. Coverage is only as of that frontier; later corrections yield a new snapshot. |
| Known result before capture or after release | Include its known quantities once. Financial state does not erase usage or permit output disclosure. Capture/release status is a separate owner observation. |
| Queued work | Retained queued inventory may be known; it is not measured zero usage or a completed execution. Pending potentially applicable work must be represented when deciding a period's completeness. |
| Running/uncertain/lost or invalid provider reply | Unknown quantities/outcome; retain unresolved custody. No free retry, fabricated result, zero cost or automatic release. A later known result can revise the same logical fact/inventory. |
| Known quantities with null/ambiguous actor | Preserve quantities in an unknown attribution bucket. Whole-school quantity can be exact only with proven school/time/coverage; per-person completeness remains limited. Do not duplicate into guessed persons. |
| Retained rows/empty page, no historical baseline, missing classification/time, capture frontier only | Source coverage partial/unknown/unknown_before, with exact reason and covered interval. Exact total and unknown denominator remain null; known subtotal, if authorized, is explicitly incomplete. |
| Missing/later failed/malformed page, changed frontier, duplicate or nonadvancing cursor, budget exceeded | Unavailable/incomplete read, no successful whole-period total or published projection generation. A coherent partial source status is different from a transport-truncated read. |
| No ledger account or no positive granted denominator | Existing burn percentage stays null. This is not zero usage, no cost, no entitlement or a prerequisite for a separately authorized school-metered usage read. |
| Provider price or approved conversion absent | Actual provider monetary total stays unknown with currency/basis absent; known tokens, estimates and confirmed credits stay distinct. A complete usage inventory can coexist with unknown price. |
| Current authority denied, revoked or unavailable | Denied/unavailable with safe reason; no data, empty-success fallback, cached successful result or unprivileged subtotal. |

The source frontier must denote a **fully committed prefix**, with a complete admitted
execution/classification inventory and corrections through that prefix. A sequence number,
largest ID, timestamp, current task list or all returned pages alone is insufficient.
Baseline/capture epoch, omissions, potentially applicable pending/uncertain executions,
unassigned legacy periods and lost result observations must be accounted for in owner
coverage. Implementation may use a qualified journal or snapshot, but cannot label an
unverified current scan historical completeness. Source content revision and observation
time remain separate. No distributed snapshot/instantaneous revoke is promised across
AiCore, Identity, School and Commerce; a combined display carries their separate observations.

## Current holder/object authority and bounded recovery

Follow the [wire authorization contract](../../../../contracts/README.md#authorization-and-outcomes):
service authentication, canonical principal, school/object/action permission, consent and
financial authority are distinct. Replaying a stored result requires current permission to
receive it. Neither IDs, body roles, ParentLink consent, teacher/homeroom grants, nor a
matching school/account establish report or money authority.

| Boundary | Required owner input / enforcement; current limit |
|:--|:--|
| Usage read/disclosure | Identity supplies online current principal/session/audience facts; School supplies accepted current permission facts for the exact school/purpose/dimensions; AiCore authorizes its source before sensitive reads and each page/disclosure. Existing ai.runs.* grants cannot be relabeled. The specific School permission and carrier still need M4 adoption. |
| Resolve/read a financial account | Commerce must resolve the authorized current holder/account binding and enforce a separately approved read action for the current canonical actor or narrowly admitted service obligation. Verify scope and authority even when both selected school and account are foreign but mutually consistent. Recheck binding and current permission on every page and stored replay. Current handlers do logical binding only. |
| New reserve/spend | Product/Commerce define accepted principal/obligation→holder/account/school/action/amount/unit/purpose/audience limits and trusted producer. Commerce admits before a new effect; Identity proof alone does not grant spending. M5 is absent; do not invent a school-admin allowance, a new school wallet or a universal platform grant. |
| Previously admitted recovery | Retain authenticated caller, original operation/body, exact account/reservation/task/execution/quote and selected settlement. Product/Commerce/Identity must define the approved bounded-obligation authority, revocation, permitted status/renew/settle actions and expiry/operator handoff. Existing caller/reservation consistency is useful custody, not retroactive proof that original admission was financially authorized. |

Current principal/permission/consent/material checks precede sensitive IO and disclosure;
unknown authority defaults unavailable. Reads and prepare calls stay outside SQL transactions
and locks, followed by local binding/revision/expiry rechecks. No secrets enter durable intents,
audit/outbox, request hashes, cursors or logs. Current authorization cannot be cached as an
everlasting grant, and a worker cannot mint a replacement browser credential by service bearer.

The following **existing mechanics are preserved**, without declaring M5/M6 approved:

- [RunIntentBinding](../../../../modules/ai/AiCore/src/Application/Run/RunIntentBinding.php)
  compares school/task/execution/intent/reservation/account/agent/exact quote and native
  operation/body. Drift retains original custody for an operator before IO/output. It is
  consistency, not permission or the proposed package RuntimeBinding.
- [ReserveRunIntent](../../../../modules/ai/AiCore/src/Application/Run/ReserveRunIntent.php)
  reuses the same reserve operation/body after lost replies, bounded by five attempts and
  the existing 29-day replay window. Exhaustion retains operator work; it never creates a
  replacement reserve to make unknown disappear.
- [MaintainRunLeases](../../../../modules/ai/AiCore/src/Application/Run/MaintainRunLeases.php)
  reads status before replaying the saved renew identity/body/baseline. Existing five-renewal,
  five-recovery and one-hour windows remain custody bounds, not new financial grants.
  Expired/unknown work retains its hold and operator state; no provider replay follows.
- [SettleReservation](../../../../modules/commerce/Billing/src/Application/Reservations/SettleReservation.php)
  commits capture and Consume atomically; release writes no Consume. Winning terminal replay
  is once-only; opposite settlement or changed capture amount conflicts. Expiry/status does
  not free funds; known outcomes can settle retained expired holds. No balance is rebuilt
  from usage. Capture may be bounded by the reservation amount; I22 does not reprice it.
- [ReconcileRunPayments](../../../../modules/ai/AiCore/src/Application/Run/ReconcileRunPayments.php)
  observes owner status, reuses the selected settlement operation, and resumes local
  finalization after confirmed capture without another provider call/debit. Unknown terminal
  mismatch remains operator-needed; no guessed opposite action, refund or compensation.
  Revocation blocks new disclosure/domain effects separately from retained settlement.
- [ReconcileCreditBijection](../../../../modules/ai/AiCore/src/Application/Reconciliation/ReconcileCreditBijection.php)
  remains a legacy read-only audit (`repairs=0`), excluding durable execution/intent custody.
  It cannot repair money, grant H06 permission or backfill unknown execution usage.

Recovery of a usage projection only rereads/replays existing source facts and local commits.
It never dispatches a provider, calls reserve/capture/release or manufactures financial
adjustments. A new monetary rule or account-selection repair belongs to a separate admitted
Commerce change. No broad shutdown, activation or change to old settlements is authorized here.

## Missing owner inputs and return conditions

These are blockers for dependent implementation/qualification, **not choices made by this
design**. Their absence does not prevent recording this prerequisite. No synthetic positive
fixture is a substitute for owner adoption.

| ID | Accountable owner / exact missing input | Blocks / evidence required to return |
|:--|:--|:--|
| M1 | AiCore + School/Product: trusted producer and immutable classification of school-metered vs retained monetary work; authenticated school/agent/initiator/student provenance and legacy-null rules | New metered dispatch/attribution. Adopted source contract and actual admission/replay/forgery tests; no role/price/client-flag inference. Existing obligations remain monetary. |
| M2 | Product + AiCore + School Analytics: accepted period attribution/timezone/DST/late-result/correction rules and immutable time witness | Exact school/business-period totals. Verify cross-period executions and legacy unassigned time without using settlement updated_at. |
| M3 | AiCore: durable once-only usage/correction producer plus complete inventory, historical baseline/capture frontier, missing/uncertain coverage and bounded snapshot protocol | H05 complete usage. Actual producer/consumer commit/crash/reorder/correction and full-page coverage evidence; a new current scan cannot supply lost history. |
| M4 | School + AiCore + Identity/Product: current school/period read permission producer, trusted principal/carrier/audiences, allowed dimensions, suppression/privacy/processing/retention and authorized scheduled-read/replay rules | All new sensitive usage reads/projections/disclosures. Actual same-school allowed, foreign matched context denied, revoke/expiry/outage and page/replay tests. No report persistence or person disclosure admitted from this design. |
| M5 | Product/Commerce + Identity: adopted holder/account/action/limits/purpose/Commerce-audience policy, trusted issuing/lookup protocol, current revoke and financial read semantics | New financial admission and H06 positive qualification. Actual same-holder positive and matching foreign-pair/forged/absent/expired/revoked denial before account data/reserve. Payment terms remain a separate owner decision; school wallets are not reintroduced. |
| M6 | Product/Commerce + Identity + AiCore: accepted bounded-obligation recovery authority after user expiry/revoke, exact allowed status/renew/capture/release limits, horizon and operator handoff | Claim that retained service custody is financially approved recovery. Qualify original identity/body/amount preservation and no new spending/disclosure. Preserve existing mechanics while this input is absent. |
| M7 | Commerce: verified holder-alias inventory and explicit unique/canonical account selection rule for reads, consistent with reserve ambiguity refusal | Reliable canonical account resolution, if ambiguous aliases exist. Actual ambiguity has not been established; qualify absent/one/two-alias cases before repairing data/code. First-row selection is not an adopted rule. |
| M8 | Provider + Product/Commerce: actual monetary price/usage receipt, currency, price-version/adjustment and approved conversion/rounding rules if monetary reporting is required | Actual provider cost/economic equivalence. Tokens, quote, confirmed credits or fake provider prices cannot establish RUB cost. Quantity-only evidence remains usable within M1–M4. |
| M9 | Coordinator: actual applicable I18/I19 native registration/check/review receipts and confirmed_usage_account_predicate_gaps evidence, bound to current source | Admission/acceptance of the dependent implementation. Documentary adopted decisions and this source comparison are not those receipts. |

Billium migration, package RuntimeBinding/Invocation admission and real external status/
idempotency protocols retain I18/N1.5/B.2 gates. They are not prerequisites to writing this
design or a reason to invent a second ledger. No report approval, Government status, Files
K2 privilege, retention hold or ParentLink consent supplies any missing authority above.

## Executable dependent negative and recovery scenarios

These are implementation specifications, **not tests run here**. Use isolated owning
AiCore/Billing/Identity/School apps, real guarded PG16 for SQL/custody/auth claims and the
real installed consumer boundary. Explicit test-only principal/permission/funding/provider
fixtures must be labeled; they prove mechanics, not production policy or live prices.
For each row, snapshot ledger/reservation/provider-call counts before the action and assert
the stated deltas. Record exact source/fact/revision/operation and safe denial reason.

| ID / future owning test | Given → action / fault → required assertions |
|:--|:--|
| U01 — AiCore SchoolAiUsageReadTest | One trusted school S execution E has known tokens 10/4, latency 7, and pending capture. Read S/P, then release E and rebuild. Each read counts E once as 10/4/7; actual price unknown; release does not remove usage. Usage read/rebuild adds zero money/provider effects and exposes no text. |
| U02 — AiCore + Analytics | Deliver E/r1 twice and concurrently; crash consumer before commit, then after commit before ACK; restart/replay. Exactly one key/revision and contribution survive. No checkpoint-only or contribution-only commit, no second source/provider/financial effect. A distinct E2 with identical contents counts separately. |
| U03 — AiCore + Analytics | E/r1=10/4, r2=12/5; replay r1 after r2, duplicate r2, then submit different bytes under r2 and an r4 with missing r3. Total is 12/5, stale/duplicate are nonadditive, conflicts/gap are retained; authorized reread repairs the gap, no invented additive correction. |
| U04 — AiCore | Known quantity with unknown initiator/student remains in an unknown bucket; a proven non-personal execution is separately not_applicable. Substitute current teacher or another school's task/reservation. No guessed person/school and no sensitive foreign lookup; incomplete attribution stays explicit. |
| U05 — AiCore | Queued E plus uncertain provider work with a lost reply. Read/rebuild twice. No fabricated zero/exact total, no provider retry/release. Original call later returns 10/4; same logical work contributes once and retains original money custody. |
| U06 — AiCore + Analytics | Period boundary b with valid adopted M2 fixtures: occurrences at from, b−epsilon, b and cross-boundary dispatch/completion. Adjacent half-open windows include the adopted occurrence once. Mutate settlement updated_at: period unchanged. Missing immutable witness stays unassigned/unknown; timezone/DST behavior follows the explicitly adopted rule. |
| U07 — AiCore + Analytics | Empty retained source without baseline, then owner-backed complete empty snapshot, then snapshot with unresolved work. First exact_total=null; only the proven empty set yields zero; unresolved quantities remain null/partial. Missing classification/history never becomes complete. |
| U08 — AiCore + Analytics | Read page 1, then lose page 2; separately mutate school/period/frontier/cursor, repeat a cursor, exceed budget or expire the pin. No successful total/new projection pointer. Authorized resume uses the same valid pin; otherwise new staging generation. Late correction appears only in a new coherent snapshot. |
| U09 — AiCore + School + Identity | Start with an actual accepted same-school read; keep valid service bearer but choose foreign school B with a consistent B context. Also try absent/expired/revoked actor, wrong audience, body actor/role and legacy ai.runs.read grant. Deny before usage/body disclosure; no empty-success or machine fallback. |
| U10 — same owners | Revoke school permission/session after page 1 or before stored-result replay. Next page/replay denies before disclosure, staging is not published and old successful cache does not authorize. New approved authentication/permission can reread; it does not alter custody or replay generation. |
| U11 — Analytics | Missing account or zero granted denominator with valid quantity source. Burn percentage null, quantities preserved. Complete tokens with absent price keep monetary total unknown. Requested person breakdown without its policy is denied/suppressed as the adopted M4 rule requires. |
| A01 — Billing CreditAccountAuthorityTest + Identity | With accepted M5 issuer/policy, use a current legitimate same-holder principal to resolve/read/reserve a specific account/amount/action. Prove actual owner admission and one intended hold. Null-credential/testing-service success is not this positive; absent M5 leaves the positive blocked. |
| A02 — same owners | A01 actor for school A presents a valid service bearer and mutually matching foreign school B/account B; also try amount/action/purpose/audience substitution, forged body actor, expired/revoked principal and Identity outage. Deny/unavailable before sensitive account read/reserve; zero new holds/entries and no stored replay disclosure. |
| A03 — Billing | Zero, one, then two supported holder-alias accounts for the same school under an adopted M7 rule. Absent stays unavailable/null as specified; one resolves exactly; ambiguity refuses rather than choosing first. Rebinding between pages invalidates read. Current resolver lacks this proved ambiguity contract. |
| R01 — AiCore + Billing | Lose reserve reply after Commerce commits; replay original operation/body after restart. One original reservation, no replacement. Change amount/unit/body under that ID: conflict. Exhaust original bounds: operator_needed and original hold retained, no new reserve. |
| R02 — AiCore + Billing | Lose renew ACK; status confirms original extension, then race two recovery workers. Same saved renew ID/body, no second extension. Expiry/budget/deadline retains hold/operator; no new dispatch or provider replay. |
| R03 — AiCore + Billing | Lose capture ACK after owner debit, then fail local finalization; concurrently reconcile through expiry. Status confirms same reservation; one Consume, one provider call; local finalization retries only. Opposite release/amount drift conflicts. Usage remains one contribution before/after recovery. |
| R04 — AiCore + Billing + Identity | Revoke/expire human authority after admitted work. Under explicit M6 bounded recovery policy, finish only the original allowed obligation; new reserve/amount increase/new generation/disclosure denied. Without M6 the approval claim is blocked, not satisfied by a service fixture. Unknown provider state remains operator-held. |
| R05 — Analytics + AiCore/Billing | Kill a usage projection/read or detect a usage discrepancy. Recovery rereads source revisions only; assert provider/reserve/capture/release calls added = 0 and ledger unchanged. Original financial reconciler continues independently; audit repairs=0. |

Existing repository specifications to reuse selectively, inspected but **not executed**:

| Existing file | What its actual assertions/setup establish, and what they do not |
|:--|:--|
| [CreditSpendReportTest](../../../../modules/ai/AiCore/tests/Feature/Reconciliation/CreditSpendReportTest.php) | Attributed confirmed Consume while task finalization is pending; ambiguous reservation refusal, unknown foreign/unmatched attribution and later-page/cursor/frontier failures. Uses a Commerce HTTP double, not complete execution usage or actual holder authority. |
| [HttpCreditLedgerTest](../../../../modules/school/Analytics/tests/Unit/Clients/Commerce/HttpCreditLedgerTest.php) | Real WireClient/schema with in-memory HTTP; null denominator/account, malformed/foreign pages and later-page failure. No SQL, production opt-in or end-user financial authority qualification. |
| [SchoolCreditReadWireTest](../../../../modules/commerce/Billing/tests/Feature/Ledger/SchoolCreditReadWireTest.php) | Real owner ledger/pagination/logical pair checks, including wrong account under selected school. Helper sends null actor credential and explicit testing service grant; it does not deny an actor's consistently selected foreign pair or establish H06 same-holder positive. |
| [WireDurabilityTest](../../../../modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php) | Durable command/restart, changed body, renew replay, capture/outcome atomic rollback and lost commit ACK with one ledger effect. Explicit test service/funding fixtures are not M5/M6 approval. |
| [RunLeaseRuntimeTest](../../../../modules/ai/AiCore/tests/Feature/Run/RunLeaseRuntimeTest.php) | Actual separate owner HTTP/runtime LOGINs, lost capture/renew replies, kills, stale workers and operator-held unknown with one provider attempt. Test-owned grants/funding/controlled provider; no production financial holder, real provider price or live provider qualification. |
| [PrincipalProtocolTest](../../../../modules/identity/Identity/tests/Feature/PrincipalProtocolTest.php) | Current session/audience/revoke/revision and School source checks; the delegated AI child is explicitly created as a storage fixture, not issued by an exposed approved delegation path. No holder/account financial grant. |

`SchoolAiUsageReadTest` and `CreditAccountAuthorityTest` were not found in the inspected
AiCore/Analytics/Billing test trees. They are proposed selectors, not successful discovery.
Before dependent execution, coordinator/owner registers new cases in the active ledger and
admits the exact owner inputs. Future focused commands, **not run in this documentation task**:

```bash
tools/bin/suite ai AiCore integration --filter='SchoolAiUsageReadTest'
tools/bin/suite commerce Billing integration --filter='CreditAccountAuthorityTest'
```

Select affected Analytics/Identity consumer tests and existing recovery regressions according
to the actual implementation, with correct suite discovery; multiple tuples use sequential
`tools/bin/suite --batch` and run-owned guarded PG16. Empty/no-tests is failure. Do not rerun
unchanged GREEN or full/image/release/model/package/upload campaigns for this prerequisite.

## Candidate-bound documentary verification and limits

V2 is an observed **pass for design reconciliation only**: the owner-source map distinguishes
current facts from proposals, M1–M9 names missing owners/inputs, and U01–R05 provides negative/
recovery assertions without claiming they ran. No application tests, provider calls, native
plan lifecycle commands or acceptance V1 were run. No setup/generation is needed for this
Markdown artifact. Local verification checks repository links, document structure/source
identities and whitespace; runtime remains separately gated.

The exact historical paths `storage/hybrid/f03-school-ai-metering-preparation/assessment.json`,
`storage/hybrid/f03-holder-admission/acceptance.json` and
`storage/hybrid/suite/s2212203204316/batch.json` are absent in this checkout. I18/I19's
descriptions and recorded hashes remain documentary references; their receipt bytes/verdicts
were not reverified, copied into new evidence or promoted to candidate runtime proof.
No originals/backups search or historical ledger rewriting was performed.

The inspected validator's `--deliverable` path expects `I22.md`, whereas this input authorizes
`I22-contract.md`; without that option it checks the bundle, not this contract's semantics.
V1 is withheld and belongs to the conductor. Do not create an alias or change a check to make
it pass; coordinator must bind the authorized artifact in acceptance. Independent AGY Argon 4
review/admission is also coordinator-owned and not claimed by this executor.

The following SHA-256 observations bind principal decision/source bytes at the HEAD above.
They are reproducibility anchors, not prior receipt/runtime equivalence assertions.

| Source | SHA-256 |
|:--|:--|
| I18.md | `02a1320699d32a0845e8842846452a424440f525cb0b6d751c2ed84d8ab6035a` |
| I19.md | `266135e071510f14648c9071e8e309363e884b0a4555efa793f3ba7598501d18` |
| Owner_Actor_Authority_Questions.md | `531555a507801ceab66f6f51ab7ab5ed56c11a3fc2aaea76d93dc3672b08df42` |
| Product_Followup_Brief.md | `ce0c320ae00b58d8478ce6a00e7488bf0532ce6668ff3cebfaeef7eae7e56c0f` |
| AgentRunRequest.php | `c0eefa87082fa20c4ebc7cb3b559febb7e48187af0e9be36866be8a6ad1716af` |
| ExecuteRunExecution.php | `f3b2c54a27d418dd0f3cb30b0098cdf73001de8f7cf87eed65f43bcb8d12db3a` |
| SettleRunExecution.php | `3d505a9ed6b0638bcd87feca6c74a853459b0bf180977b1f93b52478db5afb2b` |
| ReservationHandlers.php | `1e825ca1b012612923c026ff1d7000c9ff7e66ac654993baca83f1d5f412897f` |
| SchoolCreditReadHandlers.php | `8a23a8ffedbdf6b6e0e45bc4ab06fbad9873dcfdce9780eabf118ee5a39bbb6d` |
| CreditAccountResolverImpl.php | `3451850b2f89078698597e6fdd5fd8a146ea3353c4906b8cc8c8806f0a5c6f38` |
| AnalyticsServiceProvider.php | `8ed95e5f5956aba488a65c054d787fc9b7e7829f445ad9777e3830dbb2c324a0` |
| ValidateActorCredential.php | `9c35dd7bfd4c085189614660064244131710c245f17542c18bd5d72c75ec7e13` |

This candidate closes only preparation of the I22 design prerequisite. H05/H06, financial
approval, complete historical usage, production admission, migration/cutover and parent
programme/runtime outcomes remain unaccepted. Existing sensitive report persistence and
nonconfirmable diagnostic preview gates remain unchanged.
