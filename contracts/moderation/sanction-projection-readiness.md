# Staff sanction projection: owner export and catch-up contract

P4.8/U6 preparation only. U8's two independent rounds have exhausted without ACCEPT;
this document does not authorize another review, production application, cutover, or legacy retirement.

The additive owner export below supplies authoritative initial facts and a durable
catch-up watermark. The legacy decision APIs alone cannot supply these guarantees.
Contingent now has an explicitly invoked bounded bootstrap and a default-off guarded subscription;
neither supplies review ACCEPT or activates production application.
`contingent.sanction_projection_complete` must remain false outside complete test fixtures.

## Prepared production wiring

The owner registry declares `contingent.staff_sanctions` for exactly
`moderation.sanction.issued` v2, `moderation.sanction.revoked` v1,
`moderation.sanction.expired` v1 and `moderation.appeal.resolved` v2. Contingent imports
only value metadata and binds `SanctionEventsSubscription` through the existing authenticated,
fenced SQL relay. Legacy issued/appeal v1 and prescreen verdict events are excluded.
The event schemas' `x-edufy-consumers` annotations retain exact version attribution in AsyncAPI;
the service manifest is the unversioned dependency declaration, not an admission grant.

Recipients capture durable deliveries even while application is disabled. With
`CONTINGENT_SANCTION_EVENTS_ENABLED` absent (default false), handler resolution is unavailable
and the sweep does not claim these deliveries. Explicit delivery attempts remain retryable.
Enabling the flag in production still requires the separately admitted
`school.contingent.sanction_events` capability, currently **unavailable** because ACCEPT is missing.
Only an explicitly opted-in isolated `testing` application may exercise the prepared binding
before that admission. No ACCEPT is inferred from the flag, the test environment or bootstrap.

Every relevant fact, including issuance, also needs the durable, unexpired bootstrap proof
for platform and the exact school (platform events require platform coverage), a consistent
source epoch and fence, and matching owner facts. A later verified owner revision lets an old
fact be acknowledged as stale without applying it. Missing, partial, failed, expired or
out-of-date coverage aborts the local transaction before inbox/revision/membership effects.
Bootstrap has no automatic poller: operators must explicitly advance the existing bounded
bootstrap command before retrying newer facts. Scope completion grants no other school's authority.

Existing SQL catalogs pin recipients. The prepared `db reconcile-recipients` allowlist permits
only Moderation maintenance to add the four exact pairs above, using the existing dry-run by
default and explicit `--apply` protocol. It preserves tombstones and existing recipients and
creates no historical deliveries. No reconciliation is executed by this change. Before any
future production opt-in, the owner must inspect and explicitly reconcile already pinned
catalogs; retained pre-subscription history still needs bounded bootstrap and provenance
reconciliation. All legacy synchronous membership operations and their grants remain active.

## Existing guarantees and their limits

- `moderation.sanctions.check` returns `blocked` and active `sanction_ids` for one
  actor's teaching policy across schools. Its response revision is null. It does
  not enumerate actors, identify each ground's school/kind/status/revision, return
  terminal grounds, or provide a snapshot identity or delivery cursor. The
  teaching-sanction lookup boolean supplies still less information.
- The persisted `mod_sanctions.revision` starts at one for existing rows and
  advances on that row's status transitions. Event `aggregate_revision` and
  `payload.sanction_revision` carry that same per-sanction revision. Another
  sanction can start at revision one after any revision of the first sanction.
  Taking a maximum revision cannot establish source-wide progress or absence.
- Legacy rows receive a revision baseline without synthetic issued events.
  Replaying the retained outbox therefore cannot enumerate all existing grounds.
  Event UUIDs, occurrence timestamps and an empty current outbox do not supply a
  documented snapshot/replay boundary either.
- Contingent's prepared consumer serializes each user's effects and rolls back
  inbox, projected revision and membership writes together. With incomplete
  projection it rejects terminal delivery, leaving the same event ID retryable.
  Those local guarantees do not establish source completeness.

## Requirements governing owner export and future consumer backfill

An owner-controlled export and catch-up contract must specify all of the following:

1. **Coverage and authority.** An authenticated, authorized scope and enumeration
   of every relevant `platform_ban` and `teaching_suspension`, including legacy
   grounds. Each record needs the existing event facts: `sanction_id`, `user_id`,
   nullable `school_id`, `scope`, `kind`, `sanction_status`, `sanction_revision`.
   Terminal rows, or equivalent retained revision tombstones, must prevent stale
   issued events from recreating a retired ground. Every overlapping ID survives;
   no deduplication by user or school. Coverage must explicitly distinguish
   platform grounds from each school's grounds; the cross-school teaching check
   is not itself authority to export a cross-school directory.
2. **Consistent enumeration.** A stable snapshot/generation identity, its covered
   scope and an explicit end/completeness assertion, including the empty case.
   If paged, every page must share that same source snapshot, with resumable
   opaque continuation and expiry/restart semantics. Mutable live pagination is
   insufficient. Define concurrent inserts, transitions, deletions and erasure.
3. **Gap-free handoff.** A source-owned durable cursor or equivalent fence tied
   to the snapshot's visibility boundary, plus replay from that boundary through
   a verifiable catch-up point. Define ordering/partitions, in-flight transaction
   visibility, retention, gaps and reset behavior. Per-sanction revisions remain
   the conflict/staleness rule, not this cursor. The snapshot and stream must
   cover every committed change across their boundary without a missing ground.
4. **Consumer completion proof.** Durable scope/generation/cursor progress may
   become complete only after every page and catch-up effect commits. Interrupted,
   expired, conflicted or partial work remains incomplete. Completion for one
   school cannot imply platform-wide or other-school completeness. Existing
   tenant guards, per-user serialization, revision checks, duplicate/replay and
   inbox/effect atomicity must also govern bootstrap and catch-up.
5. **Membership provenance.** Initial owner facts are not evidence that Contingent
   deactivated a membership. Loading a ground must not invent a restore token,
   reactivate manually/previously inactive staff, or reinterpret dates as owner
   status. A later integration must reconcile existing legacy deactivations and
   preserve the existing kind-specific restoration predicate explicitly.

The owner implementation below closes the export and watermark gap. Consumer
completion and provenance work remain separate: review ACCEPT and authenticated
delivery are still rollout prerequisites, and owner export success grants neither.

## Additive owner protocol

All four POST operations use the existing Wire envelope, authenticated service
bearer, exact operation allowlist, schema validation and tenant context. Existing
`moderation.sanctions.check` and teaching-reader grants authorize none of them.

| Operation | Path under `/internal/v1/sanctions/` | Covered authority |
| --- | --- | --- |
| `moderation.sanctions.snapshot` | `snapshot` | Exactly the envelope school ID |
| `moderation.sanctions.changes` | `changes` | Exactly that same school ID |
| `moderation.sanctions.platform_snapshot` | `platform-snapshot` | Platform rows (`school_id = null`) only |
| `moderation.sanctions.platform_changes` | `platform-changes` | Platform rows only |

A school operation rejects a platform scope and vice versa. School exports never
include platform or other-school rows. Platform export never enumerates schools.
A deployment must explicitly grant the platform operations to a trusted bootstrap
service; the cross-school teaching decision grant is insufficient. A generation
and every continuation are bound to authenticated caller service, exact covered
scope and source epoch; continuations are authenticated encrypted owner tokens.
Changing caller, school or scope fails forbidden. Invalid, altered or wrong-mode
tokens fail invalid. Page size defaults to 100, range 1–500.

### Snapshot and concurrent changes

Start a snapshot with `{}` (optionally `page_size`); resume it with `continuation`.
Each page returns the same `snapshot_id`, `source_epoch`, `covered_scope`,
`snapshot_watermark` and `expires_at`. `watermark` equals `snapshot_watermark`.
`records` enumerates every overlapping `platform_ban` and `teaching_suspension`
in that scope, including legacy, active, revoked and expired rows, with the seven
existing owner event facts plus `deleted`. Dates never replace owner status.
Legacy migration seeds retained owner facts, without synthetic issued events.

Each ID appears once at its latest state at or below the fixed watermark, ordered
by ID. Historical ledger versions, rather than mutable live rows, supply all
pages. Later inserts are absent; later transitions and deletions do not change
earlier pages. `continuation = null` and `complete = true` explicitly terminate
enumeration, including an empty scope. A fresh request starts a new generation;
it is not a replay of a previous start request's operation ID.

### Ordered ledger and replay fence

`mod_sanction_source` holds one source epoch and one transactional bigint counter.
An AFTER row trigger appends every relevant insert, status transition or deletion
to `mod_sanction_changes`, updating that counter in the same transaction. This
singleton row lock is held through commit; a later writer cannot allocate or
commit a higher position before an earlier one commits or aborts. Rollback rolls
back both the ledger entry and counter. Named sanction writes retain their existing
outbox/audit transaction, so an event failure also rolls back the ledger and a
ledger failure aborts the sanction and its events. Direct SQL writes also pass
through the trigger. Migration locks sanction writes while seeding and installing
the trigger in one transaction; no legacy/activation gap is exposed.

Watermarks and change positions are decimal strings, ordered numerically within
one source epoch. They are neither event UUIDs nor per-sanction revisions. There
are no partitions. A source head read sees only committed positions, including
all earlier ledger entries. In-flight transactions remain beyond that head and
appear on subsequent replay after commit. The historical snapshot is therefore
exactly the state at that head even if concurrent commits occur while it is read.

Every snapshot page supplies a `replay_cursor` starting strictly after its fixed
boundary. Submit it as `cursor` to the corresponding changes operation. The first
page fixes the current committed head as `watermark`; all subsequent pages of that
catch-up pass keep that target. Changes are ordered by `position`. `complete = true`
proves enumeration through that target for the covered scope, including an empty
pass. The returned `cursor` resumes the next page, or starts another bounded poll
after a complete pass. Positions for other scopes are intentionally skipped;
their identities are never disclosed. An empty scoped pass still advances to the
source head. Changes committed beyond a fixed pass target arrive in the next pass.
Retries of a bounded continuation preserve its target and facts; repeating an
initial replay token can select a later head, retaining every intervening change.

### Retention, identity, deletion and reset

Ledger versions and deletion tombstones are retained without pruning. Generations
expire after 24 hours; expiry returns conflict with
`moderation.snapshot_restart_required` and requires a fresh snapshot. Source epoch
changes also invalidate generations. Recreating the ledger creates a fresh epoch;
old tokens cannot establish progress against it. There is no silent truncation,
cursor coercion or inference of completeness from an empty outbox. Storage restore
procedures must rotate the source epoch before serving requests if history or
generation records have been lost; restoring an old epoch under existing cursors
is not supported. No automatic retention or reset job is enabled.

Relevant sanction ID, user, school and kind are immutable: correct a ground by
retiring it and issuing a fresh ID. The database rejects identity mutation,
reusing a retained ID and TRUNCATE of sanctions. Physical DELETE appends a retained
`deleted = true` tombstone at the previous revision plus one; snapshots include it
and replay treats it as removal regardless of its last `sanction_status`.
Terminal rows otherwise retain their real status and revision. This prevents
late issued facts from recreating retired or deleted grounds. A reason-only
anonymization follows existing erasure behavior, changes no exported fact and
advances neither sanction revision nor ledger watermark. Export retains only
the existing legally retained subject facts; it includes no reason or issuer.

### Future consumer completion obligations

An owner `complete` flag is a page/pass assertion, not permission to set
`contingent.sanction_projection_complete`. A future consumer must durably commit
all snapshot pages, every catch-up effect through a recorded head, scope, epoch,
generation and progress together with its inbox/projection writes. Partial,
interrupted, expired or conflicted work stays incomplete. It must combine explicit
platform coverage with each required school's coverage; school completion cannot
prove either other-school or platform completion. Per-user serialization,
per-sanction revision conflict checks, replay deduplication, effect atomicity and
existing tenant guards remain mandatory. Loading owner facts supplies no membership
restore provenance. Legacy deactivations and the existing kind-specific restore
predicate require their own reconciliation before integration or cutover.

## Focused executable evidence

- `ModerationReadWireTest::test_sanctions_check_cannot_supply_a_revisioned_snapshot_or_replay_boundary_for_legacy_grounds`
  creates overlapping legacy grounds with no outbox facts and a terminal row at
  baseline revision one. The real HTTP read returns only active IDs with no response revision.
- `SchoolWireBoundaryTest::test_SanctionEvents_late_unseen_platform_ground_keeps_incomplete_school_terminal_retryable`
  rejects a terminal before an unseen overlapping platform ground arrives,
  preserves inbox/projection/provenance on retry, then checks blocking, duplicate
  replay and eventual provenance-owned restoration in an explicitly complete fixture.

Those existing tests establish the legacy API limitation and fail-closed behavior.
`SanctionProjectionWireTest` exercises the additive owner HTTP protocol against
PostgreSQL: overlapping and terminal legacy enumeration, fixed snapshot pages,
concurrent in-flight commits and counter contention, rollback, bounded replay,
empty scopes, tenant/caller/grant isolation, expiry/reset, erasure and retained
deletion tombstones. It proves owner behavior, not consumer delivery completeness
or cutover readiness.

Legacy membership provenance investigation and the bounded local read-only audit
are specified in [staff-sanction-reconciliation.md](staff-sanction-reconciliation.md).
The audit preserves every membership; authoritative owner facts cannot supply the
missing legacy deactivation ownership or authorize historic restoration.
