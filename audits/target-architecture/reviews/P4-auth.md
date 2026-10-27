# P4-auth review (P4.1–P4.3), rounds 1–2

## Verdict
Round 2: APPROVED (notes: F-5). Every round-1 finding is closed or has its own decision:
- F-1, F-2 and F-4 are fixed.
- F-3 is triaged, with no new defects.
- F-7 is fixed by P-3 (the chassis guard `ce733f8e`). Government after P-3: application 18/18, integration 18/18 on rerun; the two earlier failures were timing flakes (D-24), the guard did not fire server-side (vetting prepare/observe already run outside the tx, `VettingOwnerReads::outsideTransaction`).
- F-5 (coverage under pending:C4.2) is left as a note.

## Findings
| # | Sev | Where | Finding | Status |
|---|---|---|---|---|
| F-1 | High | `Social\Application\Privacy\ConsentRevocationReview::resolve` | `pending()` → `identity.consent.read` (wire) ran inside `synchronized()`, which is a DB transaction plus an advisory lock (the D-19 wrapper). That is a network call in a transaction (D-22 class). | FIXED U12.1. The pending row is read before the lock. Under the lock the existing-decision check runs first, so the call is idempotent and a conflicting decision is still caught. |
| F-2 | High | `AiCore\Application\Profile\ConsentExclusionReview::resolve` | Same pattern: `targets()` (consent history + erasure source) ran inside `SerializePersonalArtifacts::synchronized`. | FIXED U12.1, same fix as F-1 |
| F-3 | Med | `helper/tools/tx_identity_sweep.py` | The D-22 sweep missed four cases: union-typed properties (`Port\|false\|null`, the OwnerAdmission style), ports passed as an argument (`OwnerAdmission::resolve($this->x, …)`), a hop into the class's own method, and `synchronized()` wrappers. With these added, the sweep reports 25 hits; triage is in U12.2. | TRIAGED U12.2 (25 hits, all safe) |
| F-4 | Med (decision) | D-8 `principal.resolve` | `suspended` (blocked_at) stays `writable=true`, so a consumer that checks only `writable` will write for a blocked account. Options: make `writable` true for active accounts only, or require consumers to check `status`. | FIXED U12.3 (writable = active only; contract description; WireTest suspended→false; no consumer reads `writable`, writes are guarded by K1 SQL) |
| F-5 | Low (coverage) | ledger `pending:C4.2` | `ConsentRevocationReviewTest` and `ConsentExclusionReviewTest` are deferred. F-1 and F-2 are covered only indirectly (AiCore application 480/480 incl. NativePersonalDataReviewTest; Social application 21/21 and integration 21/21). | RECORD (C4.2) |
| F-6 | Info | consent.grant | A duplicate operation_id is deduplicated durably (D-11, ConsentWireTest). A repeated grant with a new operation_id appends a record (append-only by design). | OK |
| F-7 | Med | raw identity wire clients | 17 clients call identity over WireClient with no in-transaction guard (Government HttpIdentityAccountReader / ReviewerPrincipalValidator, AiCore HttpPrivacyReviewAuthority / IdentityConsents / HttpStudentAgeReader, Notifications HttpIdentityContacts, Moderation HttpActorPrincipals, the 7 HttpParentRelationshipReader copies, Identity → School/Government clients). The current call sites are safe (see triage), but nothing prevents a future call under a lock. Proposal: one guard at the chassis level (a WireClient decorator in packages/runtime: transactionLevel>0 → CapabilityUnavailable `in_transaction`, opt-out only for owner-local calls) instead of 17 copies. | FIXED U12.4 (P-3: `WireClient::refuseInsideTransaction`, probe in OutboxServiceProvider, RefreshDatabase baseline in ServiceTestCase; TransactionGuardTest) |

### U12.2 triage of the widened sweep (25 hits)
- **Guarded by design (IdentityPrincipals memo, D-22: in-transaction miss → CapabilityUnavailable, no HTTP):** Marketplace Complete/Schedule/StartLiveSession (LiveSessionGuard), RecordAuthorPayout (actor and author are prefetched before the transaction by isPlatformAdministrator/effectiveId; assertWritable is served from the memo), Messenger HideMessage, Social Promote/PublishPost (ActorResolver/PostMeta/ScopeProjector via the memo), SchoolOrg EnsureSchool.
- **Pre-read + checkpoint (D-22 ReviewerAdmission pattern):** Government MinistryVettingProcessHandler:147/180/244/427 (`reads()->run(pre, tx)` reads administratorIds before `DB::transaction`; `checkpoint()` inside).
- **Outside the transaction (sweep window overshoot):** Notifications Notify:112 and ExternalIntentMachine:113 (the call comes after the claim transaction; HttpAccountReader also has an explicit guard), Social ConsentRevocationReview:95 (after F-1 the hit is overshoot into `overdue()`), Government ContingentExportPublisher:66 (exporter is called at :42/:144+ outside transactions; claim and publication use a lease fence and no lock across the network).
- Sweep limitation: a fixed 3000-character window. This is a known source of false positives; it is acceptable for an advisory list.

## Checked
- school.actor_context.resolve: the payload school must equal the scope school (`SchoolWireScope::assertSchool`). Platform scope (school_id=null) gets no roles. teaching_class_ids is tenant-scoped (ClassSubject BelongsToTenant, runFor per school).
- school.audience.resolve: every selector runs in the scope tenant. A foreign class or student resolves to an empty audience (AudienceWireTest:99). The club_vetting contribution requires verification.school_id === scope.
- No self-HTTP inside the school cell: no client in `modules/school/*/src/Infrastructure/Clients` calls `school.*`. The longest chain is notifications → school.audience → identity.global_grants (2 hops).
- identity: global_grants fails closed (CapabilityUnavailable becomes `unavailable`; a deny is an answer only for AuthorizationException). birth_date never goes on the wire; only age facts do. guardianship, consent and principal responses carry ids, status and age, and no profile PII.
- D-19: after F-1, no wire call runs under the local advisory lock.
- D-22..D-25: D-22 is extended by F-1..F-3. D-23, D-24 and D-25 were tooling or env issues confirmed against the baseline.
- P-1 and P-2 remain proposals; neither is a defect.


# Operator recovery addendum — 2026-10-27

Current operator: `codex/gpt-6.1-sol/xhigh`, session `01a17c39-d064-7ce1-ac33-35e35efa942d`.
Role: assigned bounded procedural reconciliation operator, not independent reviewer.
This addendum settles the existing historical round 2; new review rounds: **0**.
Source evidence: `72bf9935a377bd626664f11ec1f97e67828c36fe`.
The preceding historical report is preserved byte for byte.

## Verdict
ACCEPT

This is **current operator procedural acceptance** under the adopted P4.4 guidance
(“A missing procedural verdict must be settled from actual operator evidence”)
and the owner's current bounded instruction applying prior authorization «исправляй все».
It is not a recovered historical independent-review verdict.

The explicit accepted process deviation is current registration and finding-specific
acceptance of verified existing fixes in place of missing historical native
reopen/accepted-fix events. Original reviewer provider/model/effort/session and the
literal historical reopen procedure remain **unknown / unproved**. No backdated
events, artificial done→reopen, new reviewer attribution, or route/budget changes
are made. The original earliest report `93c350f6` already includes F-1/F-2 fixes;
it is not raw independent reviewer output. `3b9d61c8` and `28bed2b7` remain the
historical APPROVED_WITH_NOTES and APPROVED assertions.

## Findings

Old severities are retained with conservative mapping: High/Med → Major,
Low coverage → Minor, Info → Info. Corrected findings are not downgraded to close them.

| ID | Current operator disposition | Evidence and limit |
|---|---|---|
| F-1 High → Major | Existing fix accepted from static source evidence. | `93c350f6`: pending target read precedes synchronized transaction; existing immutable decision/conflict checks remain first. Direct Social test stays deferred. |
| F-2 High → Major | Existing fix accepted from static source evidence. | `93c350f6`: target reads precede SerializePersonalArtifacts::synchronized; existing decision/conflict checks retained. Direct AiCore test stays deferred. |
| F-3 Med → Major | Scanner correction and complete inventory disposition accepted. | `93c350f6`, `f8cf9457`; exact retained historical/current inventory is **45**, not25. All45 records are accounted for:44 narrow static rationales and TX-26 explicitly unresolved at the already assigned P4.12 boundary. This is not “all45 safe.” RecordAuthorPayout uses K1 SQL, not the historically asserted memo-only path. |
| F-4 Med → Major | Existing fix accepted from static source evidence. | `741622ea`: writable only for active; suspended=false assertion and schema retained. Helper attribution to the owner is historical; the original owner message was not recovered. |
| F-5 Low → Minor | **Deferred / nonpass, unchanged.** | AiCore `pending:ai.owner-runtime-acceptance`; Social `pending:community.communication-acceptance`. Both have `runner_results=[]`, `dependency_scan_exempt=true`. Historical labels were C4.2 and C5.2 respectively. No indirect suite count establishes direct coverage. |
| F-6 Info | Historical no-defect observation retained. | Same operation_id dedup is witnessed in ConsentWireTest source; new operation IDs append by declared design. No runtime test was executed now. |
| F-7 Med → Major | Existing guard fix accepted from static source evidence. | `ce733f8e`: WireClient call/postBytes refuse transaction I/O; provider probe and testing baseline retained. Core files match round2; provider guard fragment matches, its entire file has later P4.5 changes. Guard test source was read, not run. |

TX-26 remains **unresolved / nonpass** under canonical
`knowledge/progress-reconciliation#external-intent-lock-boundary`:
ExternalIntentMachine commits its claim transaction before deliver/reconcile, but
its session advisory lock spans network calls. P4.12 must settle row/transaction
versus session delivery serialization with concurrency/unknown-outcome evidence.
This acceptance grants no exception to the SQL-lock rule and removes no lock.

## Checked

- Current evidence verification:63 source hashes/Git blobs and113 source fragments
  match the retained prepared dispositions; fresh advisory scan matches the exact
  45-record inventory. Historical reconstruction remains an observed reconstruction,
  not an original historical execution receipt. Scanner output is advisory.
- V2 manual procedure remains exactly: `Critical/Major закрыты через reopen; последний раунд ACCEPT.`
  Its current reconciliation outcome uses the explicitly accepted procedural deviation
  above; no assertion that historical reopen or independent ACCEPT was recovered.
  The actual final manual observation, verdict, actor/session, candidate and times
  are recorded separately in `V2.json`, with no invented shell exit.
- Exact V1 is run after this addendum is final; its actual command/exit/log are
  recorded separately in `V1.json`. No prior V1 RED is relabeled.
- No product test suite, new independent review, subagent, paid model or conduct
  run was launched. Government18/18+18/18, AiCore480/480 and Social21/21 remain
  historical assertions without recovered raw command receipts.
- Evidence and current native registration:
  `@plan/artifacts/P4.4/operator-reconciliation-20261027/dispositions.json`,
  `recovery-event.json`, `prepared-evidence-verification.json`, `V1.json`, `V2.json`.
  The full seven dispositions and exact45 inventory retain their source references
  and limits; source observations do not claim a new full security review or phase gate.
