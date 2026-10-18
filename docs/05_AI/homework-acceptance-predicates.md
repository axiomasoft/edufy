# Homework acceptance predicates

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

This bounded U7b child preserves `HomeworkCheckE2eTest.php` unchanged and **pending:C4.2**. The original inventory is **13 declarations / 17 dataset cases**, not 17 declarations. Its **22 assertion expressions / 53 predicate parts**, complete blocks, source hashes and successor references are retained in [the predicate map](homework-acceptance-predicates.json). Full original/helper copies and the required input excerpts are frozen under `storage/hybrid/c42-native-homework-acceptance-predicates/source/`.

No production implementation, schema, SQL, grant, provider, transport or principal contract changes. The new School cases run actual Journal handlers, policies, named state transitions, MarkWriter and owning records. `HomeworkOwnerFacts` accepts an optional explicit output fact; its previous default is unchanged. Strict runner expectations return named admission handles, including a reused handle; they contain no AI admission or deduplication algorithm.

| Original | Owning successor proof | Remaining original criterion |
|---|---|---|
| O1: confirm and return one AI mark | J1 covers both original overrides `4` and `3`, exact mark/task/submission links, feedback and retained suggestion `5`. J8 mirrors the named preview; P1/F2 execute native AI confirmation. | Actual automatic admission and authorized cross-owner command delivery. |
| O2: task rollback on mark INSERT failure | J2 retains the exact INSERT fault and proves unchanged Journal row, zero marks and unchanged local audit/outbox. D2 independently proves actual AI-local terminal rollback. | **OPEN:** remote task remains awaiting confirmation after the Journal fault. The answered AI fact stays completed. |
| O3: immutable AI output with teacher override | P1 now compares the actual AI reader output before/after confirmation, including the original suggestion `5`. J1 preserves the preview and records `3`. | Connected School-to-AI workflow; independent owner proofs do not establish delivery. |
| O4: rejection followed by manual grading | J3 preserves feedback, clears the link, creates no AI mark and later returns manual mark `2`. F3/F4 prove native AI rejection/reason retention. | Actual cross-owner rejection and current/deferred user principal. |
| O5: all three modes | J8 executes off, teacher request and automatic mode using explicit owner answers. M1 reexecutes default unavailability/degradation without losing submissions. | Production admission remains unavailable. Named success is component evidence. |
| O6: repeated check reuses one task | J8 retains the named reused task ID across teacher requests. D1 independently proves one native active task. | Actual School-to-AI round trip and deduplication across that boundary. |
| O7: unattested task cannot create an AI mark | Existing BJ1/BN2 reexecute the negative attestation/default unavailable owner boundaries; P1 proves native AI remains unattested before initiator confirmation. | No additional independent local predicate. |
| O8: withdrawal cancels task and clears link | Existing BN3/BN4 and F1 reexecute owning link-clearing, failure retention and actual native AI cancellation independently. | Production cancellation delivery/principal and durable recovery. |
| O9: reject rollback at task/review/cleared | J4 injects all three original faults, preserves the whole Journal row/audit/outbox and finishes retry with no second reject command. | **OPEN for all three datasets:** remote task rollback to awaiting confirmation. The answered AI fact stays rejected. |
| O10: recover already rejected task | J4 recovers each faulted `ai_checked` row from a named rejected answer and retains the first reason `Частичный отказ.`. F4 independently proves native AI reason retention on repeat. | Actual direct remote rejection followed by owning recovery. |
| O11: repeated rejection | J3 proves the second rejection changes no local state/audit/outbox and sends no second command; F4/F6 retain native reason/initiator checks. | No additional independent local predicate. |
| O12: confirm/reject cannot reverse outcomes | J5 rejects both opposite operations and repeated confirmation, retaining exactly one returned mark. F5 proves native AI confirm-after-reject denial. | No additional independent local predicate. |
| O13: divergent assignment/submission terms | J6 retains the exact term exception, unchanged local row and zero marks. | **OPEN:** remote task rollback. Current handler confirms AI before resolving terms; the answered AI fact stays completed. |

J7 additionally proves that replacing the responsible teacher denies confirmation, rejection and an otherwise idempotent rejection before any new owner command. Existing BN6 student denial, BN7/BN8 concurrent winners, mark/submission consistency and AI expired-custody/settlement checks are reexecuted, not copied into new tests.

The full School run includes both existing concurrency cases: committed rows, explicit school tenant context, two actual `school_runtime` LOGIN processes, a PostgreSQL lock wait, exactly one winner and coherent owning mark/submission outcomes. Canonical Identity account fixtures use the existing owner grouping. The full suites are not claimed to run entirely under that LOGIN.

## Checks and evidence

- `php tools/bin/test school NativeHomeworkAcceptanceTest`: final scoped `l4d432195bb`, exit 0, **13 cases / 164 assertions**.
- `php tools/bin/test school`: `l90453f57ff`, exit 0, **510 cases / 3134 assertions**, including isolated Journal schema cases and the two existing concurrency scenarios. The new 13 cases are included, not added again.
- `php tools/bin/test ai "AiTaskFsmTest|AgentRunnerLifecycleTest|RunIntentTest"`: `lc641d9043c`, exit 0, **103 cases / 698 assertions**. Native AI output immutability adds assertions to an existing paid homework case; it adds no testcase.
- Current nonoverlapping execution: **613 cases / 3832 assertions**, zero failures/errors/skips in the final reports. Empty companion scope reports remain `no-tests`/exit 3, not passing test coverage. The deferred original files remain deferred.

Exact command strings, exits, UTC windows and log SHA-256 hashes are recorded incrementally in `storage/hybrid/c42-native-homework-acceptance-predicates/commands.jsonl`. Canonical per-file results, runtime traces, source/input/vendor correspondence, final closure and manual V2 evidence are retained in that directory. The AI reuse bridge reconstructs the previous full AI input digest exactly after substituting the frozen previous RunIntentTest; that test is the only relevant AI source change. Historical full AI **472/3663** is preserved historical coverage, not a new full run or an additional count.

Pint, default level-0 isolation and both isolation gates, all six affected module CDAs, Deptrac, all 33 static architecture rules, contracts/compatibility, workspace manifests and ledger checks pass. Twenty-two first-party installed path packages across School, AI and the canonical Identity fixture match 2016 source files exactly. Private packages are outside the inspected source set; unchanged app locks retain their references. Final input hashes match the canonical reports. The later ledger registration changes no executable selection and the original pending inventory stays unchanged.

The first scoped School attempt found two fixture errors: comparing an unsaved timestamp representation with PostgreSQL's stored representation, and assigning a status through Eloquent. The corrected test compares persisted rows and creates its already-rejected state through the actual named rejection transition. Its failed log is retained. The first ledger check found the new test unregistered; only the new proved test is registered. The original file is not promoted.

No schema/SQL changes require migration/down/used-custody/fresh-install checks. No broad gate, full AI rerun, ALL15, provider sandbox or per-child review is run. The shared School fixture/grouping trigger is covered by the full School run. The coordinator owns group checkpoints, plan recording and commits.

## Exact open remainder

Pending C4.2 ledger paths stay **11 → 11**, with **zero original files promoted**. The original file and helpers are preserved; local component replacements do not close its connected workflow. In particular, O2, all three O9 fault datasets and O13 retain their exact remote rollback predicates as OPEN. Journal-local rollback cannot undo an AI commit. No command, compensation or principal protocol is invented to hide this recovery gap.

Resumption requires an adopted owner command/recovery policy and authorized School-to-AI user/deferred principal with actual delivery evidence. The other partial rows retain the concrete delivery gaps named in the mapping. Missing authority is not supplied by a payload actor ID, fixture, provider fake or financial component answer. Original C4.2/C/D stays OPEN; R03F2/Q14 stays RED at its exhausted review/correction limits.

There is also a concrete authority mismatch to retain at that boundary: `Submit` passes the student actor for automatic mode; `AiCheckPortAdapter` copies it to `initiatedBy`, whereas Journal confirmation passes the current teacher. Native AI confirmation/rejection accepts only the task initiator. The component mode answers deliberately bypass no production guard and do not resolve that mismatch. An approved authority policy is required before claiming the connected automatic workflow.

The closest independent follow-up candidate is an audit of `ConsentExclusionReviewTest.php` for owner-local predicates; its independence is not established by this child. No successor work is started or selected here. The coordinator alone chooses the next batch.
