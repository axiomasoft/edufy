# KB revision withdrawal

ContentStudio consumes `moderation.verdict.revoked` v1 as
`content.kb_revision_withdrawal`. The frozen payload contains `verdict_id`,
`owner`, `object_revision` and optional nullable `school_id`. Object identity,
material hash and policy custody come from the owner's immutable accepted
`kb_publication_bases`, never from guessed wire fields or a foreign table.

The existing SQL transport authenticates the concrete publisher role against
both producer and event-name aliases, requires explicit school/platform origin,
and checks the delivery lease before invoking the consumer. The handler is an
internal SQL-only subscriber, not an authenticated public command endpoint.
Direct handler injection is not producer authentication evidence.

Under the same entry-then-basis lock order as publication, the consumer records
an immutable `kb_revision_withdrawals` row. It archives only a currently published
entry whose pointer, material revision, exact material and school custody still
match. A previously accepted revision can also block an in-flight publication.
An old revision records `retained_current` without withdrawing its replacement.
The tombstone, local status effect, audit/outbox and fenced inbox/ACK commit or
roll back together. Audit attributes the autonomous effect to no invented human.

Publication rechecks the tombstone after locking. A SQL guard also prevents
republishing a withdrawn pointer. Tombstones survive inbox retention, duplicate
events and reader rebuilds; used authority cannot be deleted, rewritten or
removed by a down migration. Code rollback must retain this custody.

Actual candidates require exact accepted custody with no tombstone. Warm cache
payloads carry basis/revision references and are rechecked against current local
SQL authority and content before return. A stale selection is resolved again so
scope precedence and fallback continue to apply. SQL failure propagates even
when the cache is warm. Cache IO and generation invalidation happen outside SQL
transactions; invalidation failure cannot restore withdrawn text. SessionKnowledge
uses the guarded resolver. Historical published rows without accepted custody
are quarantined by reads; this change does not manufacture their approvals.

A valid event for another owner has an explicitly audited ignored disposition.
Invalid scope, unknown/unaccepted KB custody and inconsistent current binding
fail delivery and retain retry/recovery work, rather than pretending withdrawal
completed. Content module/clip verdicts have no KB basis and remain unresolved
until their own owner consumer exists.

Production publication, reading and their helper admissions remain closed.
Positive component tests explicitly use `KbOwnerFixture` and a named Moderation
prescreen port fixture, Platform scope registry and School class-directory port
fixtures. SQL delivery tests use the existing administrator-created
`TransportPublicationFixture`, real Content runtime LOGINs and committed K1
fixtures; they do not establish a deployed Moderation producer or live provider.

E1 fixes recipients at publication. Registration applies to newly published
events; it does not backfill historical empty-recipient publications. A separate
bounded delivery/cutover/recovery closure must prove real Moderation outbox →
relay → Content consumer, define an authorized historical cutover/backfill and
prove outage/DLQ recovery against that exact recipient set. These criteria remain
open, as do module/clip readers, Marketplace, Community/SocKit/Chatom, Showcase
and the remaining original F07/C4.3/C5.1 acceptance.
