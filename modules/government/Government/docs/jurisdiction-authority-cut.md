# Local jurisdiction authority cuts

This bounded I20 prerequisite implements Government's local monotonic mutation
prefix. It supplies neither current principal authority nor historical source
completeness, period closure, retention approval or annual publication. The
existing official annual rows and all public wire/event shapes remain unchanged.

`JurisdictionAuthority::capture()` returns an epoch UUID and a canonical decimal
uint64 cursor string. Equality requires both values. The epoch starts at zero
under a history-table write lock; existing rows are retained without fabricated
versions, witnesses or a retrospective baseline. Observation timestamps do not
order changes. A different epoch is not numerically comparable with an old one.

Every INSERT/UPDATE/DELETE statement on `org_school_ministry_history` first locks
`gov_jurisdiction_authority_epoch`. The first such statement in a transaction
increments the counter; subsequent statements share it. Empty statements can
conservatively advance it. A row trigger appends immutable ordered before/after
jurisdiction values to `gov_jurisdiction_authority_changes`. Its ordinal is local
to the transaction's cursor. Rollback, including savepoints and constraint/K1
failures, rolls back history, counter and markers together. A concurrent writer
cannot obtain the next cursor until the previous transaction finishes. Exhaustion
of the uint64 counter or bigint ordinal fails closed instead of wrapping.

The change table is the Government-local durable audit/change-marker outbox
approved by Q1 (`local`) for this execution input. It is an immutable pull source,
not a new integration event or an installed reporting consumer. It retains only
history ID, school/ministry IDs and effective bounds, operation, local epoch/
cursor/ordinal, SQL session LOGIN and observation time. LOGIN identifies the
writing service, not an authorized human. It contains no user actor, reason or
credentials. DELETE records a tombstone; corrections preserve before/after.
This is future mutation capture, not a query API for reconstructing old history.
No retention, cleanup or erasure policy is introduced.

| Actual owning path | Fence and atomic effects |
|---|---|
| `ChangeSchoolJurisdiction::execute` | Existing outer transaction retains history, counter, local markers and existing v1 event together. Existing v1 per-school revisions are preserved. |
| Public `SchoolJurisdictionService::transfer` | Own transaction locks the global counter before reading/locking an open row, including the first assignment. A failed replacement undoes the interval close. Its local marker does not invent a v1 event. |
| Mutable `SchoolMinistryHistory`, query-builder bulk corrections | SQL statement/row triggers cover writes independently of ORM hooks and action callers. |
| Runtime SQL/PDO, CTE, multi-row INSERT, UPSERT, COPY, UPDATE and DELETE | Same triggers capture each actual row effect; multi-school writes share the transaction cursor. A no-op conflict may advance the counter without fabricating a row version. |
| Canonical-reference trigger or FK/exclusion/check failure | Failure rolls back the counter, versions and existing outbox effects. Statement fencing precedes the existing row-level K1 check. |

The inspected production writer definitions are the action/service and mutable
ORM carrier. Runtime CRUD is also a real write surface (`tools/bin/db::grantsOn`);
the annual owner test already corrects history directly. No additional production
history writer was found in the owning source/migrations. There is no cascading
delete into history: its ministry FK is restrictive. Future writers using this
table inherit the SQL fence. Code that explicitly locks a history row must lock
the counter first; arbitrary reversed SQL can deadlock and must roll back/retry,
never bypass capture.

Runtime cannot forge/reset/delete the counter or markers despite blanket CRUD
regrants: custody triggers accept only nested trigger-owned writes under the
relation owner's identity. Definer functions are trigger-only, schema-qualified
and use `pg_catalog` search path. Installation explicitly aligns their ownership
with the new custody relations: replacing a function must not retain an old
definer after a table reinstall. This adds no runtime grants. Runtime has no table ownership, owner role,
trigger-disabling or replication-role permission. TRUNCATE is rejected, and
capture/custody triggers are ALWAYS enabled. Trusted owner/migrator DDL remains
an administrative boundary: bypass/import/restore cannot be presented as an
intact old epoch. Compatible restore must preserve the counter and markers;
missing custody fails closed. Used custody refuses normal migration downgrade.

For a short future local publication commit, prepare all IO first and use
`JurisdictionAuthority::withCurrentCut($cut, $localSql)`. It locks the same counter
and checks epoch/cursor before and after the callback. Stale cuts never enter the
callback. Authority mutation inside it fails and rolls back its SQL effects.
Capture refuses provisional authority writes in the caller's own transaction.
This helper does not activate annual publication or integrate the existing annual
worker with a new head/source protocol. Accepted D1–D6 and I20 M6 retain their
remaining School sessions, source proofs, authority-history reconciliation and
whole-result publication obligations.

Owner verification is `JurisdictionAuthorityCutTest` (unit) and
`JurisdictionAuthorityOwnerTest` (guarded PG16 with actual `government_runtime`
connections/processes). Affected consumers are the Government v1 reference wire,
annual worker and Government-to-School delivery, plus SchoolOrg's jurisdiction
projection. Synthetic fixtures prove local SQL custody only. The prior escalation
for `cnd-20261106T214024Z-484386` is retained; no prior gate pass is asserted here.
