# P5.2 validation

## Implemented scope

- Partitioned `notifications` storage with its current-month child partition,
  composite `(id, created_at)` primary key, unread/digest partial index, and
  tenant index.
- `ntf_preferences` uniqueness and database constraint that prevents disabling
  the crisis InApp channel.
- Category/channel policy, default preferences, crisis-recipient resolution,
  allowlist rejection audit, and explicit unconfigured drivers for Push, Email,
  and SMS.
- Notification and preference models, factories, contracts, service bindings,
  and P5.2 feature coverage.

## Evidence

- `make test-preflight` — PostgreSQL test database reachable.
- `make test-artisan ARGS="migrate --pretend"` — migrations compile.
- `make test ARGS="--testsuite=Feature --filter=Notifications"` — 5 tests,
  8 assertions passed.
- `make test ARGS="--testsuite=Arch --filter=TenantScopeCoverage"` — 1 test,
  70 assertions passed.
- `psql \\d+ notifications` confirmed `RANGE (created_at)`, composite primary
  key, partial index, and the `notifications_y2026_m09` child partition.
- PostgreSQL `EXPLAIN` with sequential scans disabled selected the unread/digest
  partial index.
- `vendor/bin/pint --test`, `git diff --check`, and
  `bash scripts/check-carry-forward.sh` passed.

Telegram is intentionally absent: the current P0.13 schema canon excludes it.
Concrete provider integrations for Push, Email, and SMS remain outside P5.2;
their drivers fail explicitly when selected.
