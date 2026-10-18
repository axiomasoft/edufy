# Annual contingent worker

From `apps/government`, use the Government runtime LOGIN and existing owner wire
credentials. Trusted local admission is
`php artisan government:annual-contingent:dispatch <requestKey> <YYYY-MM-DD>`.
It commits a pending intent and prints its ID without contacting School or Platform.
The same key/date returns the same intent, including after completion; a conflicting
key fails. Annual keys have their own persisted unique column, so daily and annual
requests with the same caller key and date cannot steal each other’s intent.
No accepted annual filing schedule exists in the owner runtime. The date remains
an explicit trusted local input; no official date or public report endpoint is added.

Supervise `php artisan government:annual-contingent:work` separately (development
compose: `svc-government-annual-worker`). `--once` advances at most one school.
Polling discovers committed intents directly; a dead dispatcher loses no admission.
Distinct requests remain pending behind the current annual generation. Daily work
uses a different kind/claim lock and its existing publication protocol is unchanged.

On first claim, capture the applicable Government jurisdiction history for the
requested date in one local read, then persist sorted school IDs and their ministry
mapping under the generation fence. This scope covers only schools in Government's
local dated jurisdiction, not a global School roster. Platform lifecycle
acknowledgements neither establish nor alter this membership. A school added after
capture belongs to a later intent; restart uses the saved membership. An explicitly
empty local jurisdiction scope can complete with zero rows. A legacy checkpoint
without intact membership fails closed and retains custody for owner resolution.

School aggregates, attestation and Platform settings are fetched before local SQL
write locks. A snapshot and its school checkpoint commit in one transaction under
the live building token, with an expiry recheck after inserts/unique-key waits.
Each step yields its 60-second database lease; a killed step resumes after expiry
with a new token. Stale membership, result, checkpoint, error and finalize writes
cannot change a successor. A killed process after the last checkpoint can finish
without rereading facts. Completion requires the last intended school checkpoint.

Official school/date snapshots keep their first immutable values and submission
time. Preparation and idempotent insert are separate; a concurrent existing row
wins without overwrite. Complete existing rows can satisfy a new intent without
inventing new historical counts. Partial/missing/unknown sources do not insert an
official row or advance a checkpoint. An existing incomplete/unknown immutable row
or a changed captured jurisdiction blocks progress with an explicit error; it is
never rewritten, silently skipped or promoted to complete. The generation remains
retryable, and its token/error/membership remain custody. Automatic resolution of
such official history needs a separate owner decision.

The additive migration refuses rollback while any annual intent exists, including
pending, and SQL preserves captured membership and completed generation metadata.
No annual pointer replaces individual official rows: their existing school/date
identity and visibility semantics remain intact. The legacy `handle(date)` admits
an idempotent `annual:<date>` intent and synchronously advances it through the same
bounded steps when it is next; its return counts advanced school checkpoints.
Production uses the separate dispatch and polling commands.

Process tests use actual production artisan entrypoints and `government_runtime`
SQL with explicit source IO fixtures. They do not certify real School historical
completeness. Source HWM/catch-up/reconcile, full real-source acceptance and report
truthfulness/completeness remain open parent obligations. The stored
`high_water_mark` is admission metadata, not a claimed source cutoff.

The owner registers a SELECT exemption only for `org_school_ministry_history`
from `BuildAnnualContingentSnapshotJob::schoolSnapshot`. Other tables, call sites
and writes keep the tenant guard. It adds no cross-owner database access or user
authority; console admission stays inside the trusted Government runtime.
