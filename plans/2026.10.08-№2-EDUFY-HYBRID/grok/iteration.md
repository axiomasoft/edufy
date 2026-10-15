# C4.2 — U5 compensation/reconcile

base: fdd17803395a454c66120c4b3d8e6531b4618289; status: in_progress (item); U5 complete at d6bcd893; next: U6 owner proposals.
paths: modules/ai/AiCore, apps/ai/service.json, hybrid-progress ports index and test-migration ledger.

- ai:runs:reconcile <schoolId>: reserve recovery + status-first payment reconciliation, no LLM IO.
- Reserve attempts persist before IO, capped at 5 even after exceptions/crashes; late responses cannot overwrite a newer attempt.
- Settlement retries keep operation/action/amount; 5 durable attempts with 60/120/240/480/900 s backoff and claim-token fencing.
- Owner terminal evidence finalizes locally without another debit. Unavailable status backs off; mismatched/expired capture or uncertain LLM -> operator_needed.
- Orphan reservations and tasks cancelled before provider dispatch are released; compensation fences late task links and uses execution -> task -> intent lock order.
- Local post-capture finalization failures also back off and reach operator_needed without further Commerce/LLM IO. Worker respects operator holds; an expired queued lease cannot start a provider.

checks: focused RunIntent before cancellation cases -> exit 0, 36 passed / 209 assertions / 0 skipped / 39 deferred. Final php tools/bin/test ai -> exit 0, 72 passed / 310 assertions / 0 skipped / 39 deferred. Foreground bash tools/bin/gate --only=ai --suites -> exit 0, PASS g1802101426059: 6/6 suites, unit 12/12, application/integration 72/72 each, static-arch 13/13, deptrac 0 violations, DB 38/38 including C10 ai reset/re-migrate (left 0 tables). Final db 17 s, suites 14 s.
contracts check -> exit 0, 213 ops / 43 client calls / 0 errors; test ledger -> exit 0, 528 legacy files / 0 violations.
Capabilities path ReconcileRunPayments::execute and ReconcileRunIntents::execute -> exit 0, no owner capability changes; workspace manifest --write -> no changes (columns only).
Registries staged before gate. Gates ran serially in the foreground. Disk 27.0 GiB before/after doctor prune --projects (exit 0); no build cache produced.
ledger: existing tests extended; no pending file moved. ports.by_operation + ai consumes add commerce.reservations.status. No contract shape changes.
failure: gate g1759091417249 stopped at TenantBypassTest (2 whereRaw calls for nullable due-time and reason filtering). Runtime TenantSqlGuard had accepted them, but repository policy is stricter. Replaced with a non-null due timestamp and an explicit retry-enabled flag, no allowlist expansion; rule 32. Rule 31 pins budgets-before-IO, claim fencing, lock order and bounded local retries.
not_run: live Commerce/LLM sandbox, full crash matrix (U7), full gate (closing only). Ambiguous or expired busy runs remain operator-needed; no automatic provider replay/refund.
rollback: reconcile/archive active operations before reverting worker metadata; preserve undecided settlement keys.
