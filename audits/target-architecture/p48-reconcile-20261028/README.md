# P4.8 reconciliation preparation

Implemented a bounded, resumable local dry-run audit instead of guessing ownership
of legacy staff bans. The legacy writer never recorded deactivation provenance;
its null-token rows cannot be distinguished from manual dismissals using the
authoritative sanction directory. All audit rows therefore preserve membership.

The implementation and unresolved applying contract are specified in
`contracts/moderation/staff-sanction-reconciliation.md`. Existing bootstrap and
owner ledger are reused without modifying their protocol or activating delivery.

Focused evidence is produced by the new `StaffSanctionAuditTest` only, against an
isolated disposable PostgreSQL database through `tools/bin/test`. Test cases cover
legacy/manual/event provenance, explicit dismissal invalidation, scoped current
owner generations, overlapping grounds and tombstones, incomplete/expired/reset
coverage, bounded keyset resume after disconnection, output redaction, tenant
isolation, input limits and PostgreSQL read-only repeatable-read enforcement.

No full suite, V1, additional U8 review, ACCEPT, cutover, schedule, subscription or
production data mutation is part of this work. The coordinator owns acceptance
and commit. Scoped command output and its runner receipt accompany this document.

## Receipts

- `scoped-tests.json` and `scoped-tests.txt`: only
  `StaffSanctionAuditTest::test_` ran; 7 passed, 88 assertions, zero failed/errors/
  skipped, runner exit 0, approximately 12 seconds. The runner's one deferred
  existing file is not a pass and was not executed.
- Database: `pgsql:5432/edufy_p48rec_d14f_20261028_test`, on this run's private,
  disposable PostgreSQL. Compose project: `edufy-p48rec-d14f`; `TEST_RUN_ID` stayed
  `p48rec_d14f_20261028` for the entire project lifetime.
- `format.txt`: Pint passed on the four changed PHP files.
- `diff-check.txt`: final `git diff --check` output.
- `vendor-sync.txt`: initial setup failure, before any test, because container UID
  1000 could not rewrite host-owned Composer autoload files through rootless Docker.
  `vendor-sync-fixed.txt` and `autoload.txt`: vendor synchronization and explicit
  autoload regeneration completed using container UID 0 mapped to host UID 1000.
  The Docker endpoint was `unix:///run/user/1000/docker.sock`.
- `cleanup.txt`: removal of this run's own Compose resources only.

Captured `.log` outputs were renamed to `.txt` for handover because repository
ignore rules exclude `.log` files. No tests were repeated for this packaging step.

Existing passing bootstrap/owner tests were not rerun. V1 is withheld and remains
the coordinator's check; these scoped receipts do not claim rollout acceptance.
