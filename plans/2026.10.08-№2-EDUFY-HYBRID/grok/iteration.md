# C4.2 — U4 capture/release

base: aeecffd63213587b643a5d0491d04959b6df58ba; status: in_progress (item); U4 complete at 32c61415; next: U5 compensation/reconcile.

paths: modules/ai/AiCore, apps/ai/service.json, capability catalogs, hybrid-progress ports index, test-migration registry.

- Paid launches always use durable intents; no legacy in-process credit gate for new runs.
- Capture/release action + operation ID + pending outcome commit before Commerce IO. Unknown reply cannot expose output, repeat IO or choose the opposite action.
- Response must confirm done + the expected reservation id/state. Capture confirmation commits separately from local output/metering/finalization.
- Worker resumes ready results and confirmed releases after crashes without replaying LLM or Commerce. Terminal inbox rows leave the poll set.
- Both output reader and writer require confirmed capture for paid tasks; free runs remain local. Cancellation cannot race an undecided capture.
- Migration checks action/outcome/key consistency, terminal inbox states and refuses deleting live settlement metadata on rollback.

checks: php tools/bin/test ai -> exit 0, 57 passed / 211 assertions / 0 skipped / 39 deferred. Focused RunIntent before recovery additions: 21/21, 101 assertions.
contracts check -> exit 0, 213 ops, 42 client calls, 0 errors. Final focused php tools/bin/test ai RunIntent -> exit 0, 23 passed / 119 assertions / 0 skipped / 39 deferred.
php tools/bin/test ledger -> exit 0, 528 legacy files, 0 violations.
bash tools/bin/gate --only=ai --suites -> exit 0, PASS g1742311370637: 6/6 suites (unit 6, application/integration 57 each), deptrac 0 violations, static-arch 13 rules / 0 failures, DB 38/38 including C10 reset/re-migrate of ai (left 0 tables). Final gate db 16 s, suites 11 s.
Earlier gate g1740481361861 also PASS; repeated after tightening cancellation during the post-confirmation window. Gates ran serially and in the foreground.
Disk: 27.0 GiB before/after doctor prune --projects, exit 0 (unit start df rounded to 28 GiB); no build cache produced.
ledger: existing RunIntentTest 23 cases and HttpCommerceReservationsTest 6 cases; no pending file moved. Contract lookup index gains capture/release.

failures + systemic fix: contracts check initially rejected the two new Unavailable operation markers (missing ports.by_operation entries); updated the contract index + consumes and added rule 29 covering atomic port/registry edits and strict settlement evidence.
review fix: cancellation after captured-but-not-finalized could win the task lock; now blocked until local output finalization, covered by the post-confirmation crash test and rule 30.
not_run: live Commerce/LLM provider sandbox, automated retry/status/compensation (U5), full crash matrix (U7), full gate (closing only).
rollback: reconcile/archive active settlement rows before reverting metadata; never delete an undecided operation key.
