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
The earlier local-effect tests use `KbOwnerFixture`, named foreign ports and
administrator-created `TransportPublicationFixture` rows. Their limits remain.

`KbProducerDeliveryTest` additionally uses the actual Content HTTP prescreen
adapter and a separate Moderation app under `moderation_runtime`. Platform
requests follow the existing mandatory held path; the real queue/completion
action uses explicitly named canonical human attribution, then Content confirms
the identical material through the existing publication confirmation operation. This
does not prove trusted moderator authority or live LLM evaluation. The owner
revoke action commits its verdict, audit and outbox. Actual Relay/SQL append pins
the current recipient set in a fresh local test catalog; no administrator creates
these publication or delivery rows. Content applies the effect under
`content_runtime`, including with production admissions restored to closed.

The producer proof exposed generic `owner.audit.recorded` markers blocking the
entire publication transaction with SQL `42501`: `owner` has no concrete producer
alias. Relay now retains those markers as local dead letters with
`producer_identity_unavailable`, no `relayed_at` or completion, while publishing
real domain events. The actual local audit remains intact. No alias, grant,
event name, payload or SQL API changes. Other SQL permission failures still fail.

Two simultaneous Content processes prove competing delivery claims. A separate
runtime connection holds the actual audit lock during eight failed applications;
each effect/inbox transaction rolls back, SQL backoff/exhaustion owns retries,
and owner replay recovers the same recipient. Lost-claim/lease recovery fences
the old token. Named clock fixtures only advance due/expiry timestamps; they do
not manufacture attempts, outcomes or recipients. A failed cache invalidation
cannot restore text. These are disposable SQL integration proofs, not deployment
or process-kill/provider acceptance.

E1 fixes recipients at publication. SQL also pins catalog recipients on the first
`(producer,name,version)` append. The negative test creates an empty v1 catalog
through the real producer using an explicitly named older local registry config;
restoring today's registry changes neither old publications nor later v1
publications in that catalog. `regconsumer` only registers consumer identity;
the existing API has retirement but no recipient-enrollment/backfill operation.
No retrospective mutation, historical coverage or HWM is claimed or required by
this child. External catalog/data inventory is unavailable. If a target has this
empty v1 catalog, its forward recipient enrollment and any historical recovery
need an explicitly adopted owner cutover input; this proof chooses neither.

Real provider and human authority, historical uncertainty, unresolved module/clip
custody/readers, Marketplace, Community/SocKit/Chatom, Showcase and the remaining
full revision-aware withdrawal, publication and moderation acceptance stay open. The bounded producer/delivery/recovery
proof does not close them or enable any production admission.
