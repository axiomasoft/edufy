# C4.2 — U7a crash/lost-reply persistence boundaries

base: 9b90280be38bdbc586669a9ff363803d9a17077b; status: in_progress (item); U7a complete at 8735a3d0; next DEBT-ai B2 (not started).
paths: modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php, src/Application/Run/SettleRunExecution.php; hybrid-progress/test-migration; unit records.
ledger: existing moved RunIntentTest; no pending files promoted without probe.

U7 split by Step 0: this unit adds deterministic PostgreSQL persistence-boundary faults and verifies restart/replay invariants. 57 remaining pending:C4.2 rows (ai37/root12/commerce7/school1) prevent closing; DEBT units and migration batches precede U7c closing. No full gate/status transition in U7a.
checks: php tools/bin/test ai -> exit 0, 94 passed / 525 assertions / 0 skipped / 37 deferred; RunIntent 49 cases, including 11 new cases. Contracts check -> exit 0, 213 operations / 43 clients / 0 errors; ledger -> exit 0, 526 legacy files / 0 violations; deptrac -> exit 0, 0 violations; pint -> exit 0. Capabilities paths inspected for worker, settlement, reserve, reconcile and runner + writer create; no OFF owner cap, no catalog changes. Foreground bash tools/bin/gate --only=ai --suites -> exit 0, PASS g20233849289: suites 6/6, boot 3/3, unit 12/12, application and integration 94/94 each, static-arch 13/13. DB skipped (no schema inputs changed).
not_run: live Commerce/LLM sandbox, OS SIGKILL/crash matrix, consent event integration, whole-item closing/full gate.
decisions_needed: none.
rollback: tests/records only unless fault tests demonstrate a production defect; active payment operations preserved.

Implemented: test-local one-shot QueryExecuted/TransactionCommitted fault injector with mandatory fired assertion and dispatcher restoration; faults after reserve persistence, inbox insertion, committed dispatch claim, committed private reply, persisted payment selection, owner-confirmation persistence (capture/release), atomic publication and successful final-commit acknowledgment (capture/release). Re-entry uses persisted keys and never repeats provider work. Output/metering/task/inbox roll back together; uncertain dispatch remains operator-needed.
failure: added successful-final-commit acknowledgment test failed capture (exit 1: 1 failed / 1 passed). recordLocalFailure scheduled a retry despite a published inbox; finish returned early for completed tasks without clearing the old marker. Fix: retire markers for terminal published/released inboxes before incrementing a budget, and clear old markers when replay finds a terminal task. Release already converged. Rule 35 records post-commit classification and mandatory fault-hook assertions; tests cover both new and older-worker markers. No check weakened.

cleanup: doctor prune --projects after gate -> exit 0; docker builder prune -f -> exit 0 (0 B). Old gate logs removed except latest; no temporary clone created. Disk 29.1 GiB before / 29.0 GiB after. Only the original unrelated .composer-opt deletion remains outside the unit.

Records gate bash tools/bin/gate --only=ai -> exit 0, PASS g20253256743 (no suites repeated, no schema changes). Implementation remote SHA verified at 8735a3d0b2b94b51c9359bc619a64ac09a687c55. Final disk ~29.3 GiB; only latest gate logs retained.
