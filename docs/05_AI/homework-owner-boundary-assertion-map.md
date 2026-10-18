# Homework owner boundary assertion map

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

This bounded C4.2#5 batch moves the independent Journal integrity predicates to their owning service. It preserves all four historical files byte for byte. Two files are replaced; `Inv44_SubjectWithdrawalTest.php` and `HomeworkAiCheckConcurrencyTest.php` remain **pending:C4.2**. Local component results do not establish cross-owner delivery, current user authority or a shared transaction. This child does not close C4.2.

## Frozen assertions and correspondence

[The assertion mapping](homework-owner-boundary-assertions.json) retains the exact four source hashes, nine original block names and excerpt hashes, all **21 original assertion expressions** with individual hashes, and the executed successor declarations, source hashes and canonical result paths. An expression containing chained expectations retains the whole chain. Source expressions are not runtime testcase counts. Full frozen copies and the initial inventory are also retained under `storage/hybrid/c42-homework-owner-boundary-assertions/`.

| Original block | Successors | Disposition |
|---|---|---|
| O1, Inv01/05 L27: clean attestation detector | J1 | Native Journal detector on a populated mark with an explicitly attested component fact. |
| O2, Inv01/05 L35: imported unattested mark | J2 | Native Journal detector returns the exact injected mark; false attestation is an explicit AI fact. |
| O3, Inv01/05 L57: refuse an unattested write | J1 | Actual MarkWriter throws JournalException with a negative owner fact and writes zero marks. Its default unavailable port is also tested. |
| O4, Inv20 L27: clean submission/mark scans | N1 | Both scans are empty before and after an actual owning ConfirmAiCheck return with a coherent mark. |
| O5, Inv20 L32: returned-without-mark and broken AI pair | N1, J2 | Imported invalid owner history returns exactly the submission and broken mark; another school sees neither. No foreign AI SQL. |
| O6, Inv44 L29: clean withdrawal detector | A1 | **Open.** Actual native call fails with SQLSTATE 42P01 for absent jrn_submissions. Failure is not an empty clean result. |
| O7, Inv44 L33: active task whose owner link withdrew | A1 | **Open.** No adopted owner withdrawal read exists. Component facts cannot prove the foreign task/submission join. |
| O8, Inv44 L64: owner withdrawal cancels actual task and clears detector | N3, N4, F1 | **Partial.** Journal link clearing and AI cancellation execute independently. Real owner command/reader, principal and durable delivery/recovery remain open; the detector predicate remains open. |
| O9, concurrency L51: confirm/reject yields one consistent cross-owner outcome | N7, N8, N2, F2, F3, P1 | **Partial.** Actual Journal row serialization and independent native AI transitions/paid attestation are proved. Original automatic AI admission and joined cross-owner task outcomes remain open. The mapping accounts separately for every original assertion, including both outcome branches and worker controls. |

J1/J2 are the existing `AiAttestationInvariantTest.php` cases, executed again in this batch. F1–F3 are the existing native AiTaskFsm cancellation, confirmation and rejection cases. P1 is the existing captured homework proposal/initiator-confirmation case in RunIntentTest. Their complete declarations and final executed references are in the mapping.

## New local behavior proof

`NativeHomeworkOwnerBoundaryTest.php` supplies eight native School cases:

- N1 preserves both integrity scan predicates with populated valid and deliberately broken pairs, including school isolation.
- N2 executes the default unavailable confirmation, rejection and withdrawal boundaries and proves unchanged submission, mark, audit and outbox state.
- N3 clears only the owner AI link after an answered cancellation; another withdrawal sends no second command and creates no mark.
- N4 preserves the link for a non-cancellable task or a lost cancellation reply. The answered remote cancellation fact survives the lost reply; no recovery success is claimed.
- N5 injects return-event persistence loss after answered confirmation. Journal rolls back mark, review, link, audit and outbox writes. The named AI fact remains completed: it is outside Journal's transaction. This explicitly preserves the missing recovery obligation instead of claiming global rollback.
- N6 denies a student's confirm/reject before any component command despite positive AI facts.
- N7/N8 run each winning outcome with committed fixture rows and two actual **school_runtime LOGIN** connections in separate processes. The winner holds the submission lock in an uncommitted transaction; PostgreSQL reports the contender waiting on a Lock. After commit, the contender is denied before its component command. Exactly one owning command occurs; confirm leaves one coherent AI mark/returned link, reject leaves no mark and clears the link. Both integrity scans remain clean.

`HomeworkOwnerFacts` contains named task status/output/command answers only. It implements no AI policy, consent, principal delegation, transport or durable command protocol. Existing Journal policy, named FSM edges, MarkWriter, archive port and local transaction code execute unchanged. The runtime fixture uses existing owning CRUD grants and explicit school context; no production grants change.

The new owner fixture requires the full School suite. Its first full run exposed the strict-schema test sharing a database with owner fixtures. `JournalRunsAloneTest` now uses the runner's existing `isolated_tests` grouping; its four assertions-based cases run separately without companion schemas. Its assertions and the harness are unchanged. Identity is provisioned as the existing canonical-reference fixture, not a newly modified owner implementation.

## Actual unavailable boundary

The input lead called the withdrawal detector capability closed. The actual source catalogs declare it **available**, with reason `C4.2-X2-ai: exercised by AiCore owner tests after SchoolRef/UserRef doubles`. Its platform scan still attempts the legacy foreign join and PostgreSQL rejects the absent `jrn_submissions` relation. The AI `HomeworkIntegrityScan` collaborator is also genuinely unbound: actual calls throw `BindingResolutionException` naming that interface, rather than `CapabilityUnavailable`.

A1 executes these exact failures. It is negative evidence only; neither failure is a successful withdrawal scan. Catalogs, SQL guards and grants are unchanged. No foreign table, enabling fixture, owner read API or delegation protocol is added. Production School reader/confirmation/cancellation adapters remain unavailable. Resumption requires an adopted owner read/command/durable recovery contract and current authorized user/deferred principal. An actor ID or a component success cannot supply them.

## Executed checks and accounting

- `php tools/bin/test school`, final `l872385cd6d`, exit 0: **497 cases / 2969 assertions**, zero failures/errors/skips. Journal 151 plus isolated4, Contingent218, Analytics37, SchoolOrg35, Timetable52. The historical cross-owner race remains deferred.
- `php tools/bin/test ai 'HomeworkOwnerBoundaryTest|AiTaskFsmTest|AgentRunnerLifecycleTest|RunIntentTest|ProposalBoundaryTest'`, final `l4c0f1bcab6`, exit 0: **109 cases / 735 assertions**, zero failures/errors/skips; seven historical AI files remain deferred.
- Final nonoverlapping proof: **606 cases / 3704 assertions**. The nine new cases (School8 + AI1) are already included. Earlier targets, the separate strict-schema run, failed full runs and earlier AI positives are not added again. Empty companion reports are NOT RUN.
- Default-level isolation0 and its blocking gate pass for AI/School; all six affected composer dependency analysers exit 0. Pint, Deptrac, all33 static architecture rules, contracts/compatibility, workspace, generated manifests and ledger pass. Exact commands, exits, logs, canonical input/target metadata, source freezes and source/vendor hashes are in `storage/hybrid/c42-homework-owner-boundary-assertions/commands.json` and its companion evidence.
- Twenty-two first-party installed path packages across AI, School and the canonical Identity fixture match2016 source files exactly. Private package source is excluded from this run; unchanged application locks retain its references. No schema/SQL implementation changed, so migration/down/used-custody/fresh-install checks are NOT RUN. No broad gate, full AI suite, paid predecessor rerun or review is claimed. R03F2/Q14 is untouched.

All failed attempts are retained. The initial test startup exhausted Docker address pools; only this run's unused formatting network was removed. One School assertion initially compared factory JSON encoding with PostgreSQL's normalized encoding and was corrected to compare persisted values. AI negative assertions initially assumed the input's closed catalog, then a SQL-guard refusal, then a CapabilityUnavailable collaborator; actual execution established the precise catalog/42P01/unbound-interface behavior above. A subsequent Pint preflight caught import ordering and was fixed before final tests. The first full School run failed only the strict-schema grouping collision described above; final full School is green.

## Remaining inventory

Pending ledger paths decrease **14→12**: **11 tests +1 support**. Only Inv01/05 and Inv20 are replaced; all unsupported criteria remain in C4.2.

- `tests/Feature/Crisis/CrisisForkTest.php`
- `tests/Feature/Crisis/CrisisIndependenceTest.php`
- `tests/Feature/Crisis/support.php`
- `modules/ai/AiCore/tests/Feature/PersonalData/ConsentExclusionReviewTest.php`
- `modules/ai/AiCore/tests/Feature/Acceptance/InteractiveEndToEndTest.php`
- `modules/ai/AiCore/tests/Feature/HomeworkCheck/HomeworkCheckE2eTest.php`
- `modules/ai/AiCore/tests/Feature/Invariants/Inv44_SubjectWithdrawalTest.php`
- `modules/ai/AiCore/tests/Feature/KnowledgeMapMaterialBindingTest.php`
- `modules/ai/AiCore/tests/Feature/Lifecycle/InteractiveRetentionTest.php`
- `modules/ai/AiCore/tests/Feature/PersonalData/AiPersonalDataLifecycleTest.php`
- `modules/commerce/Billing/tests/Feature/Gate/CreditGateTest.php`
- `modules/school/Journal/tests/Feature/Homework/HomeworkAiCheckConcurrencyTest.php`

O6/O7 and the remaining portions of O8/O9 are blocked on the owner boundary above. Earlier paid-policy/metric/delivery and personal-data owner-authority gaps retain their predecessor dispositions. Content publication, real provider execution and full original-point acceptance are not supplied by this child.

The closest candidate for an independent local assertion batch is `InteractiveRetentionTest.php`, subject to its own source/owner audit; its independence is not established here. No successor work was started. Coordinator alone selects the next batch, records plan state and commits.
