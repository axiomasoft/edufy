# Daily stats worker

Run commands from `apps/government` with the Government runtime LOGIN and existing
owner wire credentials. `government:daily-stats:dispatch` commits a pending generation
and prints its ID. The scheduler admits D-1 at 03:00 UTC with key `nightly:YYYY-MM-DD`.
For a backfill use `government:daily-stats:dispatch <requestKey> --from=YYYY-MM-DD --to=YYYY-MM-DD`.
Retry with the same key and dates to obtain the same intent, even after completion.
Use a new key for an intentional rebuild; a reused key with different dates fails.

Supervise `government:daily-stats:work` as a separate process (development compose:
`svc-government-daily-worker`). `--once` attempts one bounded school/day step and
exits. The worker polls every three seconds; admission never executes remote work.
It discovers committed pending intents directly from Government SQL. No queue
notification or producer process must survive for an admitted request to run.
The service scheduler must run to admit nightly requests automatically
(`svc-government-scheduler` in development compose).

Only one daily generation builds at a time; distinct pending requests remain queued.
Each school/day commits rows and checkpoint under the live token, then yields or
finalizes. A killed claim becomes eligible after its database lease expires (60s).
Takeover changes the token; stale snapshot, row, checkpoint, error and completion
writes remain fenced. Directory enumeration and facts IO happen outside SQL locks.
Snapshots keep their existing membership semantics, including an explicit empty
snapshot and fail-closed legacy checkpoints without a snapshot. An unavailable
source leaves the intent retryable and cannot produce a completed generation.

The additive request-key migration refuses rollback once any pending or used request
exists. Keep its schema and generation custody until the owner resolves that data.
The legacy synchronous `run()` remains for existing callers and component proofs;
production polling uses `workNext()` and never creates work when idle.

This worker does not implement source HWM/catch-up/reconciliation, full snapshot
pointer publication, annual durable work or full real-source acceptance. Those
remain separate F09 obligations. Console process tests use explicit directory,
facts and settings fixtures; they prove owner SQL/runtime behavior only.
