# C4.2 — U3 durable dispatch

base: faf281712432550105a4ef46490c35084bdb395d; status: in_progress (item); U3-dispatch complete at 148c365b; next: U4 capture/release.

paths: modules/ai/AiCore, ai catalogs, data-ownership/capabilities/test-migration registries.

- StartAgentRun commits task + intent.task_id + ai_run_executions atomically, returns queued without LLM IO.
- ai:runs:work <schoolId> polls at most 100 executions; claim + task.start commit before provider IO.
- One provider attempt, stable idempotency key, bounded output; response/metering stay private until U4 capture.
- Lost reply or worker crash -> uncertain, no automatic replay; SQL/HTTP/tenant boundaries fail closed.
- Paid task accepts opaque reservation_id without foreign FK. Rollback refuses losing live reservation references.

checks: php tools/bin/test ai RunIntent -> exit 0, 15 passed / 63 assertions / 0 skipped / 39 deferred.
php tools/bin/test ai -> exit 0, 49 passed / 156 assertions / 0 skipped / 39 deferred.
contracts check -> exit 0, 213 ops / 0 errors.
php tools/bin/test ledger -> exit 0, 528 files / 0 violations.
bash tools/bin/gate --only=ai --suites -> exit 0, PASS g1725041307713; 6/6 suites; 13 static-arch rules / 0 failures; db clean install 64/64 including C10 reset/re-migrate (ai left 0 tables).
Gate ~167 s (db 130 s); no parallel gate. Registries staged before gate.
Disk: 27.1 GiB before/after doctor prune --projects (exit 0); no build cache produced by this unit.
ledger: existing RunIntentTest row updated with 15 passing cases; no pending rows moved, no new links/dispositions.

failures + systemic fixes:
- Missing python alias / safe-dirs Docker flag false positive -> python3 + host Pint/canonical wrappers (rule 27).
- Existing paid success path violated legacy credit_account_xor -> opaque reservation reference + paid success regression (rule 28).
- Unscoped Eloquent reload rejected by TenantSqlGuard -> qualified reloads (rule 28).
- Per-test DatabaseMigrations rollback conflicted with live reservation-backed tasks -> transaction-free RefreshDatabase in the run-owned DB; down restores the old CHECK before removing reservation references (rule 28).

not_run: real provider sandbox, live Commerce, capture/release/exposure (U4), full gate (closing only).
rollback: drain/reconcile reservation-backed tasks before reverting schema and worker.
