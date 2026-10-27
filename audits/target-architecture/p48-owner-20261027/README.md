# P4.8 U1 — additive owner read component

Base: `76223eec`. This component adds the real HTTP routes, owner handlers,
strict request/response schemas and examples for `moderation.case_status.read`
and `moderation.sanctions.check`. Existing operations, consumers, service
manifests, generated exports and sanction application remain in place.

`case_status.read` calls the existing owner readers: report active retains the
cross-school retention-hold boolean; listing flags retain tenant filtering and
in-review/resolution semantics; school count requires subject ID to match the
school scope. Irrelevant result fields are null. Both endpoints require the
existing bearer authentication and an explicit grant for the new operation.

`sanctions.check` implements the existing teaching policy: any active
teaching suspension or platform ban for that account across schools blocks;
status remains authoritative even when dates are past/future. It returns sorted
matching IDs. Revoked/expired sanctions, warnings and other accounts do not block.
The existing narrow owner SQL exemption also admits this ID read. No new general
SQL bypass, actor authority or membership mutation is introduced.

Only teaching has an existing executable capability policy. The schema retains
all four approved capability values; publishing, messaging and marketplace return
`unavailable`, rather than inventing a policy or asserting an allowance.

Evidence is indexed by `summary.json`. Eight distinct HTTP tests passed across
scoped receipts: five unchanged cases from `s192826439098`, report/listing cases
from `s193135448064`, teaching from `s193218450761`. Earlier failures are retained:
fixtures initially hit Eloquent and SQL named-FSM guards, then a platform fixture
omitted explicit `school_id=null`. Fixtures now use separately created states;
production guards were preserved. Unchanged green cases were not rerun.

The two new operation descriptors and four examples pass the focused schema
check (`check-read-contracts.php`, `contracts.log`). Scoped Pint and PHP syntax
checks cover the eight changed PHP files. All DB runs used their own marked
`_test` database via `tools/bin/suite`/`tools/bin/test`, with
`COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0`.

U1 and P4.8 are not accepted by these receipts. Remaining owner event work:

- v2 event schemas/publication and a proven revision/order model are pending.
- Existing `moderation.verdict.revoked` is a prescreen withdrawal event carrying
  verdict/object revision metadata, not a staff-sanction removal event. Reusing it
  as a restore instruction would change its contract. Establish the sanction
  revocation/expiry contract before implementing that dependent consumer path.
- Existing restore policy in `SanctionsProcessHandler::restoreMembershipIfAllowed`
  must be retained, including multiple simultaneous grounds. This component does
  not claim inbox/effect, stale-event, outage or restart coverage.
- Consumer migration and final manifests/export/retirement belong to later units.
  U7 requires the independent Grok U8 ACCEPT receipt first.

Planner/handoff and the unrelated CLAUDE.md were not edited. No full gate,
snapshot, worktree, subagent, push or independent review was run.
