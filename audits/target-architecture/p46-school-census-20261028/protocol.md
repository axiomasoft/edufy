# SchoolOrg owner census

`school.tenants.census` is an additional, disconnected SchoolOrg query. The
existing `school.tenants.read` request, response, authorization and consumers are
unchanged. No Platform integration, acknowledgement replacement, lifecycle
cutover, policy activation or deletion is enabled. Default machine grants remain
empty. An authenticated Platform service needs both the exact operation in its
credential allowlist and `school.wire.tenant_census_machine_grants.platform`
containing `school`. User credentials, other callers and other scopes are denied.
The scope is exactly platform / school / null / `tenants.census`.

## Enumeration and completeness

Start with `{ "cursor": null, "limit": 1..1000 }`. Keep the initial operation UUID
on a lost first response. Continue using `next_cursor` and the same limit. There
is no caller-controlled starting ID and no unbounded list. Each page reads at
most limit + 1 rows in PostgreSQL UUID order and returns at most limit rows,
including inactive schools with their exact owner `is_active` value.

Each result contains `census_id` (the first operation UUID), `generation`,
`count` (the cumulative number of emitted rows), `digest`, `complete`, `proof`
and `next_cursor`. Nonterminal pages have `complete=false` and a next cursor;
an exact-limit final page and an empty owner registry have `complete=true` and
no next cursor. The final count is the full registry cardinality for that
generation, established by walking every ordered page and observing exhaustion.
It is not an acknowledgement count or a declaration supplied by the caller.

The digest starts with lowercase hex `SHA256("school.tenants.census:v1")`.
For each row, replace it with lowercase hex
`SHA256(previous_hex + ":" + lowercase_uuid + ":" + (is_active ? "1" : "0"))`.
A consumer must retain every page, check strict ID order, one census ID and
generation, cumulative count and digest, then require `complete=true`. A partial
prefix, missing page, duplicated page or reordered collection is not a complete
census. An incomplete proof cannot be edited to skip ahead or assert completion.

Proofs are bounded, deterministic HMAC-SHA256 tokens over a versioned,
domain-separated base64url JSON state using the owner app key. They bind caller,
census ID, generation, limit, last ID, cumulative count/digest and terminal state.
They contain no school names or per-school data. A malformed, forged or rebound
cursor is invalid (422). A generation mismatch is conflict (409,
`school.census_stale_restart`); discard the accumulated census and restart at
null. Key rotation invalidates old tokens and also requires a restart. The
owner's configured key must be available; there is no ephemeral signing fallback.

Repeating the same continuation at an unchanged generation returns the same
result and proof. No session rows, per-census snapshots, background cleanup or
expiration jobs are required. Passing a **complete** proof as the cursor validates
it against the current generation, returning the same certificate/count/digest
and an empty `tenants` array. This is validation of the already collected census,
not a new empty census. An incomplete proof continues enumeration and cannot be
used as terminal validation.

## Database barrier

The migration installs one trigger-owned generation row, initialized while
holding a lock against SchoolOrg writers. A BEFORE STATEMENT trigger on
`org_schools` INSERT, UPDATE, DELETE and TRUNCATE replaces its UUID transactionally.
This covers model writes, direct owner SQL, changes before an already emitted
cursor, primary-key movement, state changes and deletions. Even irrelevant or
zero-row updates may invalidate a census conservatively. Rollback restores the
previous generation. An update always locks the same row, so committed writers
cannot reuse a generation or publish out of order. Reinstalling the migration
also creates a new generation. Direct generation insertion/update/deletion and
truncate are refused by custody triggers; no new privileges or security-definer
function is introduced. The existing School runtime owns only its database.

Each page/validation uses a new READ COMMITTED transaction, locks the generation
FOR SHARE NOWAIT, compares it to the signed cursor and reads the source before
releasing the lock. Every writer takes the conflicting generation-row lock before
changing the source and keeps it through commit. Thus a committed change cannot
fall between a generation check and its page. A concurrent uncommitted writer
produces unavailable (503), never a certified empty page; retry the same cursor
after it resolves. A rolled-back writer preserves valid retries; a committed
writer makes the old cursor stale. A writer arriving during a page waits until
the page transaction finishes. Page lock and statement waits are bounded to
one/three seconds. Outer transactions, unavailable generation/source tables and
missing signing configuration are unavailable. Tenant context and transactions
are restored on success and failure.

## Exact remaining gap

This certifies the complete owner set **at the generation check**, including
the genuine empty set. There is no immutable historical snapshot service and
continuous concurrent mutations can force restarts; liveness under perpetual
mutation is not claimed. As with other owner data, trusted migrations/restore
operations must preserve the triggers and rotate the generation on restoration;
privileged DDL or reusing an old database backup and signing key is outside the
runtime writer guarantee.

A final proof does not freeze SchoolOrg across remote provider IO. A mutation
may commit immediately after a successful validation. Binding the census to an
immutable lifecycle batch, preserving existing acknowledgement identity/current
semantics, excluding later tenant/data/ancestry changes through provider
completion and verifying durable execution receipts still need a separate owner
protocol and actual integration proof. Existing acknowledgements cover their
supplied IDs only; this new inventory does not replace them or authorize effects.
Platform integration and deletion remain disabled. P4.6 is not accepted here.
