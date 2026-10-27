# P4.6 retention coordination invariant

This change prepares the existing Platform-local `RetentionDays::during` callback.
It does not authorize Notifications partition deletion, Files byte deletion, or
retirement of a legacy lifecycle runner. Commit `c1940704` is not an input.

## Required invariant at irreversible deletion

For every row or byte object in a destructive batch, the effective retention
policy (including territorial floors, absent overrides, catalog definitions and
verified ancestry) must remain applicable until deletion is known to have
completed. Every policy writer and ancestry writer must participate in the same
exclusion mechanism. A policy snapshot proves a value at a point in time; it
does not exclude a writer after that read.

For a whole partition, the proof must cover every tenant represented in that
partition, including inactive tenants and owner-local retained or detached data.
No destructive action may start after receiving only part of a traversal. An
empty result needs explicit complete-scope evidence, rather than being treated
as permission to drop. New rows and tenant/ancestry changes must either be
excluded through deletion or invalidate the proof before deletion starts.

## Existing owner mechanisms and the missing link

* `CachedSettingsRepository::mutate` and `SettingsCatalog::synchronize` acquire
  the exclusive transaction lock `settings-catalog`. Authoritative settings
  reads also lock policy families, target slots and school/region ancestry.
* `ResolveEffectiveRetention::during` retains matching shared session locks
  while a synchronous callback runs after the resolution transaction commits.
  Its session belongs to Platform. Returning days over HTTP cannot transfer the
  session, the callback lifetime, or exclusion to another owner.
* `HttpTenantPageReader` validates ordered owner pages. Its cursor has no census
  identity, total or mutation barrier. A tenant inserted behind the cursor may
  be missed. A final page does not prove that the traversal was complete at one
  common boundary.
* `LocalLifecycleSchoolDirectory` serves acknowledged lifecycle entry IDs.
  A complete acknowledgement is complete only for those entry IDs, not for all
  schools that own rows in a Notifications partition or retained Files objects.
* Files has a local `file-retention:<id>` lock and hold checks; these do not hold
  Platform policy or establish a complete tenant census. Notifications' snapshot
  adapter explicitly refuses `during`; its destructive capability remains gated.

A finite HTTP lease alone cannot close the gap: deletion can succeed after a
timeout, a connection loss, or lease expiry. Releasing the owner barrier at that
point allows a stricter policy to activate while old authorization is still in
flight. Retrying or rereading a snapshot does not cancel the first deletion.

## Safe local piece implemented here

Platform now rejects an outer transaction before entering the callback; takes
session locks directly on the captured write PDO; fails immediately on a busy
session lock; and limits SQL lock waits in the resolution transaction to one
second. Catalog reads and authoritative resolution run on the writer inside
that transaction. The caller's timeout is restored by commit or rollback.

Before invoking the callback, the guard verifies the same PDO is still installed
and probes the original session without Laravel's automatic reconnect. Cleanup
uses that original session, checks unlock results and attempts every remaining
unlock even after a failure. Provider exceptions release the acquired locks.
The focused PostgreSQL tests exercise real competing owner policy writes,
ancestry contention, absent overrides, inherited floors, callback failure,
read/write splitting, connection replacement and lost-lock cleanup.

This remains a synchronous local primitive. The callback must not mutate the
guarded settings on its own session, switch connections, release locks, or
outlive the call. A session can still be lost during external provider I/O;
detecting that loss afterward cannot undo deletion. No remote or destructive
capability is enabled by this work.

## Proof needed before a consumer cutover

A future owner-coordinated implementation needs an owner-persisted destructive
intent that all relevant policy writers honor, plus an owner-certified complete
tenant scope bound to the immutable batch. Acquisition, batch size and work per
attempt can be bounded. An uncertain in-flight deletion must keep policy
activation blocked until completion or confirmed non-execution; elapsed time
alone cannot clear it. Alternatively, the deletion provider must enforce a fence
that makes every expired authorization incapable of deleting, including requests
already in flight. Neither mechanism exists in the inspected ports.

That protocol also needs retry identity, crash recovery, stale/partial census
rejection and tests at the actual DDL/provider boundary under concurrent policy,
ancestry and tenant changes. Each owner must access its own database only. Until
those proofs exist, keep current fail-closed consumer bindings and legacy runtime
ownership.
