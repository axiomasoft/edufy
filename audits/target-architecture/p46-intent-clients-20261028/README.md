# P4.6 prepared Notifications and Files intent consumers

Each module owns a two-method `Application/Ports/Platform/PolicyIntents` port and
an `Infrastructure/Clients/Platform/HttpPolicyIntents` adapter. The fixed policy
is `ntf.retention_days` for Notifications and `privacy.att_retention_days` for
Files. Both use the existing Platform Wire acquire/read protocol from b4f5875e.
No foreign module internals are imported.

The caller supplies a persisted canonical school UUID, intent operation UUID and
immutable SHA-256 batch digest. Acquire reuses the intent UUID even after an
unknown outcome; read uses a separate transport UUID. Every returned identity
field must match exactly. Malformed, incomplete, pending, foreign and unavailable
responses cannot supply custody data. There is no automatic retry, cache fallback,
completion method or provider execution. A terminal status is an observation,
not trusted completion evidence.

Both ports remain unbound. No production credentials/grants, service provider
changes, scheduler, legacy retirement, deletion or production mutation are added.
Trusted provider completion, authoritative census and execution eligibility remain
absent. Live capability activation and consumer declarations remain future work.

The two new unit test files were registered under `active.files` in the test
migration ledger before their first run. Verification is limited to those new
classes, PHP syntax, formatting and introduced import checks. Existing passing
receipts under `audits/target-architecture/p46-intent-wire-20261028/` remain prior
evidence and are not rerun. The coordinator owns withheld V1 and the commit.

Compose uses rootless Docker, UID/GID 0, stable `TEST_RUN_ID=p46ic_79944889` and
project `edufy-p46ic-79944889`. The disposable project database is isolated; unit
tests themselves refuse SQL. Scoped test receipts and command output are retained
alongside this document.
