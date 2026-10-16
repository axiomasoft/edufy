[orch] 2026-10-17T00:30:00Z adhoc@f326725c690e review.1 finish: one pass over the committed range, verdict ATTENTION

I reviewed all 47 commits in `eb4bf126..HEAD` (product paths only, 89 files) against the original F08c2/F09–F12 text. The working tree is clean and `git diff --check` over the range is 0. The 24 new `2026_10_1*` migration entries in the data-ownership catalogs match the SHA-256 of the migration files on disk. I did not run the full matrix.

I tried one narrow reproduction of F1, `VettingOwnerTest::test_files_http_refuses_transactions_…`. It failed in test setup (`fixture_admin` connection, `VettingOwnerTest.php:824`) before reaching the assertion. F1 therefore rests on the code and the test as written, not on my run. The rejected WIP `cdc839fe` is not in the range.

## Code verdict: ATTENTION
There is one Major finding and three Minor ones. I found no Blocker.

The core machinery reads correctly:
- **Daily and annual workers:** lease and token fencing, checkpoints, the publication head, and the lineage triggers.
- **Export:** the phase machine, the one-time file bind, and the exact file/SHA callback purpose.
- **Files:** the `(caller, operation)` upload receipt, and byte intake that never deletes.
- **Vetting:** the observation lifetime, and every edge that publishes `submitted` or `in_review` has the administrator observation it needs.

## Original acceptance: not met

| Original | Status |
|---|---|
| F08c2, F08-rest (Q01) | **Blocked, OPEN.** There is no trusted same-account `audience=files` credential admission, and no Files prepare, staging or exact-set K2. Not delivered. |
| F12-government | **Partial.** Delivered: observations outside SQL, a short lock, the prescreen operation ID reused as the wire operation ID, and the layer correction. The documentary Files replace is blocked by Q01 (see F1). |
| F09 (Q03, Q04) | **Partial and blocked.** The durable daily and annual workers, fencing, immutable lineage and snapshot membership are in the code. There is no HWM, catch-up or source fence, and no accepted roster proof. The real School feed (`GovernmentSchoolFactsFeedReader.php:30,55,61`) never returns `complete` for daily, contingent or report facts. Against the real source the pipeline therefore cannot publish, so "a real report pipeline" is not proved. |
| F10 | **Proved at code level.** Provenance reaches the stored row and the export, and the export is denied per source if either source is not complete. Whether an empty eligible basis should be exportable is open (question 1). |
| F11 (Q05) | **Partial and blocked.** Durable phases, the receipt namespace, bind-once and the callback binding are present. The production scanner is still `PendingByDefaultScanner`, so no real clean-provider acceptance exists. |

## Findings

- **F1, Major, medium confidence.** With the production `ReplaceAttachments` binding (`GovernmentServiceProvider.php:196`), the whole Government vetting lifecycle stops working.
  - **Cause:** `submitAction`, the `resubmit` and `approve` transitions all call `replaceBasis()` inside the FSM transaction (`MinistryVettingProcessHandler.php:245,284,307`). The new guard in `HttpFilesReplaceAttachments.php:24-26` throws whenever a transaction is open.
  - **Effect:** every submit, resubmit and approve now rolls back, including a first submission with no basis file, where the replace list is empty. The new test asserts this for `submit()`. Before this change the same path worked, with Files IO under a lock.
  - **Documentation:** `CONTEXT.md:181` records the guard but not this production effect, and the receipt calls it "refuses".
  - **Correction:** moving the replace outside SQL for documentary files needs the Q01 prepare/staging protocol, which must not be invented. The narrow in-scope fix is to skip the replace for a fresh submission with an empty file set, and to state plainly that resubmit and approve with files are unavailable until Q01 closes.

- **F2, Minor, high confidence.** A keyless export can get stuck permanently (`ContingentExportPublisher.php:68,105`).
  - **Scenario:** a crash after `create` and before bytes, then a retry after the 15-minute upload TTL. Files returns 404, the row becomes `phase=bytes, outcome=rejected`, and `publish` skips it forever.
  - **Effect:** without a request key the key is the content hash, so identical content can never be exported again. Only a new explicit key escapes. The code comment says the intent has no renewal protocol.

- **F3, Minor, medium confidence (performance).** `GovMinistrySchoolStatsDaily::visibleRows` (`:59-97`) walks the entire parent lineage on every read.
  - **Effect:** that is two queries per link per `latestVisible` call, so after a year of nightly runs each school dashboard view costs about 700 queries. `daily-stats-worker.md` documents this as "compaction not implemented".

- **F4, Minor, medium confidence.** Daily and annual builds fail closed with no terminal state, attempt cap or backoff (`RebuildMinistryStatsDailyJob.php:187-189,299-302`, `BuildAnnualContingentSnapshotJob.php:92-103`).
  - **Effect:** one school/day that is never `complete` leaves its generation in `building` forever. The worker retries it every 3 seconds, each time calling School and bumping `attempts`. Later nightly requests pile up pending behind it, and the dashboard keeps showing stale data.
  - **Likelihood:** this is the expected state until Q03/Q04 close, because of the School feed behaviour above.

## Questions
1. Should an export with no eligible snapshot rows, or only pre-rollout rows, be allowed? Today `exportPackage` publishes an empty `[]` or a zero-byte CSV as a clean ready file. C2.2 item 3 says only that an unknown historical period closes the form. Nothing records which periods were expected, so I cannot call it a defect.
2. Is F1's availability loss an accepted interim state? If it is, `CONTEXT.md` and the F12 receipt should say so, so it is not read as delivered.
3. Should the F4 stall get an owner-visible failed state, or stay retryable until School supplies complete facts?

## Residual risk and gaps
The code verdict does not close any original criterion, and Q01, Q03, Q04 and Q05 stay OPEN. The real-owner paths (Files prepare and K2, distributed acceptance, the real scanner, School HWM and roster proof) were not exercised, and the nine deferred Government test files are not passes. I did not run the group gate or the broad matrix, and I could not run any test here (the one I tried failed in setup, see above).

```review-findings
{"verdict": "ATTENTION",
 "findings": [
  {"id": "F1", "severity": "Major", "confidence": "medium",
   "location": "modules/government/Government/src/Infrastructure/Clients/Files/HttpFilesReplaceAttachments.php:24",
   "failure_scenario": "Production binds ReplaceAttachments to HttpFilesReplaceAttachments (GovernmentServiceProvider.php:196). submitAction, resubmit and approve call replaceBasis() inside the FSM transaction (MinistryVettingProcessHandler.php:245,284,307). The adapter now throws 'Files replacement HTTP requires a call outside a transaction' whenever a transaction is open, so every vetting submit, resubmit and approve rolls back, including a first submission with no basis file (empty replace list, which is a no-op). Before the change this path worked, with IO under a lock. The fail-closed behaviour is the only thing delivered for the documentary part of F12; the real fix needs the Q01 prepare/staging protocol and must not be invented.",
   "basis": "correctness",
   "reproduction": "Not reproduced: the narrow run of VettingOwnerTest::test_files_http_refuses_transactions_before_context_or_transport_and_rolls_back_submission failed in test setup (fixture_admin connection, VettingOwnerTest.php:824) before the assertion. Static: the test as written (VettingOwnerTest.php:466-505) asserts process()->submit() throws that message with the real adapter."},
  {"id": "F2", "severity": "Minor", "confidence": "high",
   "location": "modules/government/Government/src/Application/Reporting/ContingentExportPublisher.php:68",
   "failure_scenario": "Crash after Files create and before bytes, retried after the 15-minute upload TTL: Files returns 404 and the row becomes phase=bytes, outcome=rejected. The claim at line 68 then skips it forever. Without a request key the key is the content hash, so identical content can never be exported again; only a new explicit key escapes.",
   "basis": "correctness",
   "reproduction": "Static reading of publish(); not run."},
  {"id": "F3", "severity": "Minor", "confidence": "medium",
   "location": "modules/government/Government/src/Domain/Models/GovMinistrySchoolStatsDaily.php:59",
   "failure_scenario": "visibleRows walks the whole parent lineage with two queries per link on every latestVisible call from MinistrySchoolDashboardReader. After a year of nightly publications each dashboard view costs about 700 queries. The docs state lineage compaction is not implemented.",
   "basis": "performance",
   "reproduction": "Static reading; not run."},
  {"id": "F4", "severity": "Minor", "confidence": "medium",
   "location": "modules/government/Government/src/Domain/Showcase/Jobs/RebuildMinistryStatsDailyJob.php:299",
   "failure_scenario": "A school/day whose facts are never complete (the real School feed returns only partial or missing for daily, contingent and report facts) leaves the generation building forever. The worker re-claims it every 3 seconds, calls School and increments attempts, with no cap, backoff or failed state. Later scheduled nightly requests stay pending behind it, and the same holds for the annual assertComplete.",
   "basis": "input contract",
   "reproduction": "Static reading of claim() and build(); GovernmentSchoolFactsFeedReader.php:30,55,61."}
 ],
 "questions": [
  "Should an export whose eligible basis is empty (no snapshot rows, or only pre-rollout rows) be allowed? exportPackage currently publishes an empty '[]' or zero-byte CSV as a clean ready file.",
  "Is the F1 availability loss (vetting submit, resubmit and approve failing with the real Files adapter until Q01 closes) an accepted interim state, to be documented as such and not read as delivered?",
  "Should the F4 stall be made owner-visible with a failed state, or stay retryable until School supplies complete facts (Q03/Q04)?"
 ],
 "residual_risk": "The code verdict does not close any original criterion. Q01 (Files prepare, staging, exact-set K2, same-account credential), Q03 and Q04 (School coverage, HWM, roster proof) and Q05 (real clean scanner) stay OPEN and are not delivered. Real-owner paths were not exercised, the nine deferred Government test files are not passes, and no group gate or full matrix was run. I could not run any test in this environment."}
```
