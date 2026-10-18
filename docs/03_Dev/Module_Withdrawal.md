# Module revision withdrawal

ContentStudio consumes module and KB revokes through the existing pinned
`content.kb_revision_withdrawal` key. The frozen v1 payload remains
`verdict_id`, `owner`, `object_revision`, optional nullable `school_id`.
No object ID, policy field, principal or new subscriber is added to that wire.

A complete current allowed module response is accepted as append-only local
prescreen custody under the module/material/final-QA lock before the final remote
metadata read. This binding grants no publication. The existing final metadata,
scope, financial and named FSM checks still decide publication; final accepted
observation, current publication pointer, audit, state and outbox commit together.
This earlier response binding lets a revoke arriving during the last HTTP read
leave an authoritative tombstone that rejects the late allowed reply. Negative,
held, incomplete or stale responses do not acquire an accepted binding.

The consumer resolves identity from exact immutable local request, material,
policy/hash, QA and allowed-response custody, or from the previously supported
final accepted observation. It rejects unknown or conflicting object bindings.
Retries and re-QA of identical material do not create a different object identity.
Under the same module lock used by publication, it compares the current pointer,
records an immutable material-revision tombstone, and archives only the matching
published revision through the autonomous `module.withdraw` edge. The tombstone,
state, local audit/outbox and transport inbox/ACK share one SQL transaction.
A failed effect leaves delivery unresolved. No owner-client or cache IO occurs
under delivery, module, SQL or FSM locks.

PublishedModuleEloquentReader, ResolveLibrarySegment (the existing clip reader)
and CourseAgeRating require the current exact accepted pointer and absence of a
tombstone. Library rechecks its selected pointer after fetching the candidate, so
a concurrent withdrawal cannot return that stale candidate. There is no module
clip cache to invalidate. Historical rows without a pointer stay quarantined;
no migration fabricates their approvals or reconstructs a positive pointer.
Tombstones and accepted bindings cannot be rewritten, deleted or removed by a
used-custody rollback. SQL also rejects republishing a withdrawn pointer.

Production module publication/read/helper paths require closed module admissions.
The prior U7b Library entry capability remains available in the catalog, with an
additional required closed module-reader admission checked before any SQL. Named test catalogs
exercise the positive components. Existing catalogs keep their pinned recipients:
this change does not enroll an empty historical v1 catalog or select any cutover,
backfill or new version protocol. See [KB withdrawal](KB_Withdrawal.md) and the
accepted revision-withdrawal producer evidence for that negative applicability proof.

The real producer tests use separate Moderation HTTP/process/SQL and Content
LOGINs. Canonical human attribution does not establish trusted interactive
reviewer/publisher authority; AI/provenance/financial collaborators remain named
components. The r2 case uses the same object with an earlier accepted r1
prescreen and then publishes its changed r2 material through the actual publisher.
Published module material remains immutable; no edit-after-publication lifecycle
is introduced. Separate cases prove withdrawal of an actually published revision.

The existing Library clip selection is covered here; the separate Library
catalog/embedding product is still absent. Showcase, other exposure owners,
providers, historical catalog applicability and full revision-withdrawal/publication acceptance remain
open. This bounded child does not close them.

Historical canonical evidence: `storage/hybrid/f07-content-module-revision-withdrawal/index.json`.
