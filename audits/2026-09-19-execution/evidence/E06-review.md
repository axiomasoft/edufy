# E06 — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 (Cursor Agent); default effort for this session.
- **Mode:** read-only product code; writable artifacts: this file; on PASS also `progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`.
- **Executor claims in `evidence/E06.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — large unrelated tree (branch `feat/edufy-core`); E06 hashed paths match recorded digests; not a clean commit |
| `evidence/E06/hashes.txt` | **29/29 match** — `sha256sum` on every listed path equals recorded digest |

Hashes verified (all OK; full list in `evidence/E06/hashes.txt`).

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/RUNBOOK.md`, `stages/E06.md`, `evidence/E06.md`, `evidence/E06/hashes.txt`, `templates/stage-result.md`
- `audits/2026-09-19-edufy-audit.md` — F05
- `audits/2026-09-19-structure-and-naming.md` — S06 (ledger row)
- `docs/03_Dev/design/12_MONETIZATION.md` — chain canon (`prev_entry_id` walk + `seq`)
- `Modules/Billing/src/Application/Ledger/AppendEntry.php`, `WriteCheckpoints.php`, `BackfillLedgerSeq.php`
- `Modules/Billing/src/Application/Reconciliation/ReconcileChain.php`
- `Modules/Billing/src/Infrastructure/Ledger/LedgerQueryRepository.php`, `LedgerTailLocator.php`, `LedgerTailQuery.php`
- `Modules/Billing/src/Infrastructure/Ledger/AccountRowLock.php`
- `Modules/Billing/src/Domain/Models/CreditEntry.php`
- `Modules/Billing/database/migrations/2026_09_19_120000_add_seq_to_bil_credit_entries.php`
- Target tests: `LedgerAppendTest.php`, `LedgerCheckpointTest.php`, `LedgerConcurrencyTest.php`, `LedgerSeqBackfillTest.php` (+ card suite via `make test`)
- Spot-check: no `OFFSET` / `orderByDesc('created_at')` on ledger tail/read paths under `Infrastructure/Ledger`

## Acceptance verification (code + tests)

### F05 — canonical chain position, same-second entries, retry, concurrency

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Canon = `prev_entry_id` walk + stored `seq`, not `created_at`/UUID | `LedgerTailQuery`: `orderByDesc('seq')`; `AppendEntry::insert` sets `seq = tail.seq + 1`, `prev_entry_id = tail.id`; `LedgerQueryRepository::entriesFor` / `balanceAt` use `seq`; doc in `12_MONETIZATION.md` | `LedgerAppendTest` chain + `orders three same-second entries…` |
| ≥3 entries same `created_at`, then checkpoint, then another same-second entry | Frozen clock; grants/purchases share timestamp; checkpoint at seq 3; consume adds seq 4 with same timestamp | `LedgerCheckpointTest` `seeks the tail after a same-second post-checkpoint entry…` |
| Retry after PG unique on **savepoint**; account lock outside inner TX | Caller must hold TX (`transactionLevel >= 1`); `AccountRowLock` before `while`; inner `DB::transaction` → savepoint; `isChainConflict` only chain/seq uniques | `LedgerAppendTest` `retries a stale tail unique violation on a savepoint…` (mock stale tail, caller TX completes) |
| Two real writers do not branch chain | Account `FOR UPDATE` + unique `(account_id, prev_entry_id)` / `(account_id, seq)` | `LedgerConcurrencyTest` — 20 parallel PHP processes on real PostgreSQL, single linear chain seq 1..21 |
| No tail selection by `created_at DESC` on ledger path | Grep: ledger infra has no `created_at` ordering for tail | — |

### S06:ledger (ledger slice only; digest/tenant out of E06 scope)

| Requirement | Evidence |
|---|---|
| `entriesAfterCheckpoint` / tail work = `WHERE seq > last_seq ORDER BY seq`, not OFFSET | `LedgerQueryRepository::entriesAfterCheckpoint`, `tailEntryCount`; checkpoint `last_seq` = tail `seq` in `WriteCheckpoints` |
| Checkpoint tail sum uses same predicate | `WriteCheckpoints` sums `delta` where `seq > last_checkpoint.last_seq` |
| EXPLAIN / SQL without OFFSET; no fabricated latency SLO | Test asserts `toSql` has no `offset`; `EXPLAIN (FORMAT JSON)` JSON must not match `"Offset": [1-9]`; no SLO claims in evidence or tests |
| Deterministic backfill by walk; stop on broken chain | `BackfillLedgerSeq::planForAccount` — genesis/branch/cycle/disconnected; `apply()` throws on broken; migration calls `apply()` then NOT NULL + unique index | `LedgerSeqBackfillTest` healthy chain + disconnected orphan (`missing_genesis`, apply throws, artisan exit 1) |

`ReconcileChain` replays tail via `entriesAfterCheckpoint` (seek) and validates `prev_entry_id` walk; anchor uses `last_entry_id` or `seq` — consistent with checkpoint additive FK.

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `pg_isready` (pgsql container) | accepting connections, exit **0** |
| `run-test-artisan.php tinker` `app()->environment()` | `testing` |
| `current_database()` | `edufy_test` |
| `filesystems.default` / testing root | `testing` / `/var/www/html/storage/framework/testing` |
| `cache` / `session` / `queue` | `array` / `array` / `sync` |
| `bootstrap/cache/config.php` | absent (`config_cached`: false) |
| `2026_09_19_120000_add_seq_to_bil_credit_entries` | **Ran** on test DB |
| Other `pg_stat_activity` on current DB (excl. self) | **1** (likely ambient connection; suite including 20-worker concurrency still green) |
| compose services | `app` / `pgsql` / `redis` healthy |

Preflight **PASS** — DB-mutating target suite allowed. `migrate:fresh` **not** run.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Hashes | `sha256sum` × 29 vs `evidence/E06/hashes.txt` | **0** | 29/29 match |
| Isolation | `pg_isready`; tinker env/db/fs/cache/session/queue/config | **0** | see table above |
| Target suite (card E06) | `make test ARGS='--compact --no-tia tests/Feature/Billing/Ledger/LedgerAppendTest.php tests/Feature/Billing/Ledger/LedgerCheckpointTest.php tests/Feature/Billing/Ledger/LedgerConcurrencyTest.php tests/Feature/Billing/Ledger/LedgerConsumeAtomicityTest.php tests/Feature/Billing/Ledger/LedgerSeqBackfillTest.php tests/Feature/Billing/Reconciliation/ChainReconciliationTest.php tests/Feature/Billing/Invariants/Inv02_AppendOnlyChainTest.php tests/Arch/LedgerWritePathTest.php'` | **0** | **23 passed**, 147 assertions, seed **1789840203**, ~28.9s |
| Pint (29 PHP paths from hashes) | `vendor/bin/pint --test --format=json` (in container) | **0** | `result: passed` |
| PHPStan E06 src (12 files) | `phpstan analyse …` | **1** | file_errors **29** — matches executor [phpstan-e06.json](E06/phpstan-e06.json); rerun [phpstan-e06-review-rerun.json](E06/phpstan-e06-review-rerun.json). Scoped baseline Eloquent debt, not F05/S06 regression |
| BillingSchemaTest | `make test ARGS='tests/Feature/Billing/Schema/BillingSchemaTest.php'` | **0** | **14 passed**, 70 assertions, seed **1789841023** |
| Audit package | `python3 audits/2026-09-19-execution/validate.py` | **0** | 25 stages, 0 errors |

**Not run (do not treat as PASS):** Deptrac delta; full Pest; hosted CI (E17).

Executor log [E06/target-ledger.log](E06/target-ledger.log): same suite, seed `1789839323`, 23 passed — consistent with reviewer re-run.

## Findings

No **Major** or **Minor** defects for E06 acceptance (F05 + S06 ledger row) on this snapshot.

| Sev | Location | Note |
|---|---|---|
| **Nit** | `LedgerSeqBackfillTest` | `branch` / `cycle` / `multiple_genesis` reasons implemented in `BackfillLedgerSeq` but only `missing_genesis`/disconnected exercised in tests. |
| **Nit** | `LedgerCheckpointTest` EXPLAIN | Plan checked on small fixture; structure audit asked for representative history — not done; no numeric SLO claimed (correct). |
| **Nit** | `CreditEntry` Eloquent `seq` cast | NULL in DB could read as `0` via accessor; backfill correctly uses `DB::table` — residual documented by executor. |
| **Nit** | S06 non-ledger rows | Parent digest batching and `TenantSqlGuard` remain for E11/E15; not a regression on E06 scope. |
| **Nit** | Scoped PHPStan (29 file errors) | Re-run confirms same count as executor; TailLocator/TailQuery/LedgerQueryRepository/CreditEntry still 0 errors in scope. |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E06.md`) | Disposition |
|---|---|
| Retry only for named chain/seq unique indexes; other uniques not retried | **Accepted** — reference idempotency is separate concern. |
| EXPLAIN not on production-scale history | **Accepted** — seek predicate verified; no false SLO. |
| `BillingSchemaTest` not in final exclusive log | **Closed on review** — 14 passed on reviewer run (seed 1789841023). |
| Global PHPStan / CI | **Deferred** E16/E17 per runbook. |

## Verdict

**PASS**

F05 is addressed: tail and readers use `seq` under account lock; same-second multi-entry and post-checkpoint scenarios hold; savepoint retry preserves caller transaction; real multi-connection concurrency yields one chain. S06 **ledger** slice: seek by `seq > last_seq`, no OFFSET in tail SQL, checkpoint boundary aligned with tail `seq`. Backfill is walk-based with hard stop on broken chains. Snapshot hashes match; target suite green on reviewer run. Stage **E06** may be marked **VERIFIED**.

---

```text
Вердикт: approve
Находки:
1. [nit] tests/Feature/Billing/Ledger/LedgerSeqBackfillTest.php — branch/cycle genesis cases not isolated in tests. Как чинить: optional extra cases; logic present in BackfillLedgerSeq.
2. [nit] LedgerCheckpointTest — EXPLAIN on tiny dataset only. Как чинить: load test if needed before production SLO claims (none made).
3. [nit] S06 digest/tenant paths — unchanged; out of E06 scope.
Прогон инструментов: tests (ok 23 passed, exit 0, seed 1789840203); BillingSchemaTest (ok 14 passed, seed 1789841023); pint (ok passed); phpstan scoped (exit 1, 29 file_errors, unchanged); validate.py (ok); deptrac NOT_RUN
Не проверено: Deptrac delta, full Pest, hosted CI
```
