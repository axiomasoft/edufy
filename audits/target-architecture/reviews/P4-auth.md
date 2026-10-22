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
