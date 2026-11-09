# Staff sanction reconciliation and legacy provenance

P4.8 preparation only. The two U8 review rounds remain exhausted without ACCEPT.
This work authorizes no cutover, subscription, schedule, completeness activation,
legacy retirement or production reconciliation. Existing owner export, consumer
bootstrap and `contingent:sanction-projection` behavior remain in place.

## Applying verified facts

`contingent:staff-sanction-reconcile --school=<uuid> --page-size=100` (or
`--platform`) applies at most 500 retained owner facts. It requires the same
explicit opt-in and production catalog admission as event delivery. It is not
scheduled or enabled by this change. First complete owner snapshot/replay passes
for the school and platform, with platform coverage at least the school's fence.
Reconciliation makes no network request and rejects incomplete, expired or reset
coverage before effects or progress. It uses the event consumer's existing
per-user serialization and kind-specific restoration policy.

Active facts deactivate active memberships and record local restore provenance.
Terminal and deletion facts can restore only inactive memberships retaining that
provenance. Previously inactive null-token rows, including ambiguous legacy bans
and manual dismissals, remain unchanged. Deleted facts retain their actual owner
status and revision; no synthetic revoke or event is created. Later delivery of
an older event is acknowledged as stale against verified retained tombstones.
Reconciliation never fabricates an event ID or an inbox receipt.

The last applied owner ID and completion flag are persisted on the exact scoped
projection run, atomically with all page effects and per-sanction revisions.
Repeat the same command after interruption. A failed page rolls back effects and
progress together. Restarting the snapshot or beginning another owner replay pass
resets this progress. Poll school and platform coverage again before reconciling
new owner changes. A completed pass is inert until that refresh; it proves only
application of the recorded generation, not cutover readiness or historic ownership.

## Provenance established by the implementation

`PlatformBanStaffMembershipWriter` defaults to legacy command mode. Its school
and platform deactivations update active memberships' `is_active` and `fired_at`
without recording a restore token or a sanction ID. Moderation's legacy issue
path invokes these commands before publishing sanction events. An issued event
can therefore find an already inactive membership and cannot claim its earlier
deactivation. A complete owner directory does not repair this missing evidence.

Event mode creates `sanction_restore_token` only when it actually deactivates an
active membership. The additive token migration leaves existing inactive staff
with null provenance. Explicit lifecycle/membership updates invalidate unchanged
tokens, including same-state dismissal; profile-only changes preserve them.
Neither `fired_at`, sanction dates, current owner status nor an empty owner scope
identifies who deactivated a historic membership. Manual and legacy deactivations
can have identical observable state. No token is synthesized by this work.

## Bounded local audit

The manually invoked command reads **one school** and at most 500 inactive
memberships per invocation (default 100):

```sh
php artisan contingent:staff-sanction-audit --school=<school-uuid> --page-size=100
php artisan contingent:staff-sanction-audit --school=<school-uuid> --page-size=100 --after=<next_after>
```

There is no apply option or background registration. Each invocation uses its own
PostgreSQL repeatable-read, read-only transaction and refuses a caller transaction.
The tenant context is restored after the command. There are no owner requests,
membership/projection/checkpoint/inbox writes, restore calls or activation flags.

The first output line is JSON. Every row has `action: preserve`; `provenance` is
`unproven` or `event_token_present`. Token presence is an observation, not a restore
authorization. Raw restore tokens, owner cursors and credentials are not output.
`owner_ground_at_fence` is `active`, `none` or `unknown`. Owner absence is reported
only when platform and exact-school generations are both complete, unexpired,
in the current source epoch and at their recorded target positions, and platform
coverage is at least the school fence. Only their current generation records count;
overlapping active IDs survive terminal siblings and deletion tombstones are inert.
Missing/partial/invalid/reset/expired/misaligned coverage reports `unknown`, never
absence. The two watermarks identify the bounds of the observation.

The audit observes platform bans and this school's teaching suspensions for each
membership. It does not evaluate a particular terminal event's restoration policy
or claim real-time absence: newer event facts and later owner commits may exist.
Existing kind-specific restoration remains unchanged: platform release considers
other platform bans; school release considers platform plus this school's grounds.

`next_after` is a staff membership UUID, usable after interruption or disconnection.
It is a keyset position in **live local rows**, not a retained scan generation.
`page_exhausted` means only that this local observation had no further eligible row.
Concurrent inserts or membership changes can require restarting observation; neither
page exhaustion nor `coverage: verified_at_fences` is a completeness or cutover claim.

## Contract still needed before any historic restoration

An applying reconciliation needs authoritative, retained evidence linking each
specific membership deactivation to its owning sanction action, its school and
membership lifecycle/version, and evidence that no subsequent manual dismissal or
other owner action superseded it. The present legacy command and owner export
contracts do not provide that link. An owner must specify a trustworthy evidence
source or an explicitly authorized per-membership disposition for ambiguous rows.
Null tokens and owner absence alone must continue to preserve the membership.

Any future applying design also needs durable generation-bound progress, atomic
per-user revalidation of all required owner coverage and local revisions, conflict
and retry rules, and the existing kind-specific restore predicate. This audit's
live-row resume key cannot implement that applying contract. Those decisions and
rollout prerequisites remain unresolved; this foundation makes no ACCEPT claim.
