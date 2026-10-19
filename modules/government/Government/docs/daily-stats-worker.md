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

Publication uses the Government `gov_projection_publications` head. Completion and
head advancement commit together under the live generation lease. A reader pins
that head once and follows its immutable `base_generation_id` lineage. A replay
cannot repoint the head backwards or change published rows/generation metadata.
Building or failed work leaves the previous accepted head visible.

`replace_window` means a full replacement of the intended inclusive date window
for all schools, using the persisted directory snapshot. It removes inherited rows
inside that window even when a school or jurisdiction row disappeared. Nightly and
backfill requests are incremental relative to the accepted snapshot: dates outside
the window survive through the explicit parent, with their original provenance.
The first publication has no parent and establishes only its verified window; it
does not certify all history. A full historical rebuild requires an explicit
window covering that history. No source-wide as-of consistency is asserted.

`recalculateSchool()` admits `replace_school_window` into the same serialized
stream. It replaces that school's window across all ministries, preserving other
schools and outside-window history. If another intent is ahead, it returns zero
and leaves the admitted request pending for the production worker. Its return
value is the number of rows written synchronously, not proof of publication.

Every fetched school/day must carry `completeness=complete`; partial, missing or
unknown facts leave the generation retryable without advancing its checkpoint.
An absent jurisdiction is a verified empty local result. Legacy rows and unrelated
old complete generations are retained as custody but never imported into the
accepted lineage. Legacy progress without publication metadata requires owner
resolution; rollback refuses to discard pending or published custody. No migration
fabricates source metadata or promotes old data to verified history.

The immutable lineage avoids copying all historical rows while a bounded worker
holds locks. Reader cost grows with accepted publications and a school's history;
lineage compaction is not implemented here.

This worker does not implement source HWM/catch-up/reconciliation,
annual durable work or full real-source acceptance. Those
remain separate reporting obligations. Console process tests use explicit directory,
facts and settings fixtures; they prove owner SQL/runtime behavior only.
