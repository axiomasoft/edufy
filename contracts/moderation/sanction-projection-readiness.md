# Staff sanction projection: initial state contract gap

P4.8/U6 preparation only. U8's two independent rounds have exhausted without ACCEPT;
this document does not authorize another review, subscription, cutover, or legacy retirement.

The existing owner APIs cannot supply an authoritative initial projection with a
delivery watermark. No backfill or completeness activation is implemented here.
`contingent.sanction_projection_complete` must remain false outside complete test fixtures.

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

## Missing owner contract before backfill can be implemented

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

This is a requirements gap, not a new endpoint/schema or a claim that an export
exists. It requires an owner contract before an implementation may assert
completeness. Review ACCEPT and authenticated delivery remain separate rollout
prerequisites even after that contract is implemented.

## Focused executable evidence

- `ModerationReadWireTest::test_sanctions_check_cannot_supply_a_revisioned_snapshot_or_replay_boundary_for_legacy_grounds`
  creates overlapping legacy grounds with no outbox facts and a terminal row at
  baseline revision one. The real HTTP read returns only active IDs with no response revision.
- `SchoolWireBoundaryTest::test_SanctionEvents_late_unseen_platform_ground_keeps_incomplete_school_terminal_retryable`
  rejects a terminal before an unseen overlapping platform ground arrives,
  preserves inbox/projection/provenance on retry, then checks blocking, duplicate
  replay and eventual provenance-owned restoration in an explicitly complete fixture.

These tests establish the limitation and fail-closed behavior; they do not prove
an authoritative snapshot, a watermark, delivery completeness or cutover readiness.
