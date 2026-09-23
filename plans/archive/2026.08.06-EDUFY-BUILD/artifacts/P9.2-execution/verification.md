# P9.2 execution verification

**Item:** P9.2 — append-only CreditLedger  
**Date:** 2026-09-21 (re-verified; product from E06 / prior session)  
**Mechanism:** `SELECT … FOR UPDATE` on `bil_credit_accounts` (service discipline) + `UNIQUE NULLS NOT DISTINCT (account_id, prev_entry_id)` (structural guarantee, P0.5 / DP-07 §2.1). Price: per-account write serialization — concurrent consumes queue on the account row.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=BillingLedger"` | 13 passed (seed 1790002175) |
| `make test ARGS="tests/Feature/Billing/Ledger/LedgerConcurrencyTest.php"` | 1 passed (20 parallel consumes, seed 1790002195) |
| `make test ARGS="--testsuite=Arch --filter=LedgerWritePath"` | 1 passed |
| `make test ARGS="--testsuite=Feature --filter=BillingSchema"` | 14 passed (11 `billing.*` keys) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | `Billing\Contracts\{CreditLedger,CreditLedgerQuery,CreditEntryDraft}` | Public write/read surface |
| 2 | `CreditLedgerService` + `AppendEntry` + `AccountRowLock` | Single write path; FOR UPDATE before balance_after |
| 3 | Append-only trigger on `bil_credit_entries` | `BEFORE UPDATE OR DELETE → RAISE` |
| 4 | `CompleteAgentRun` path via `AiTaskRunWriter::consumeCreditsOnComplete` | `consume` + `credit_entry_id` backfill in FSM transaction |
| 5 | `WriteCheckpoints` + `billing:checkpoints` command | `billing.checkpoint_cadence_hours` (default 24) |
| 6 | Domain events `billing.entry.appended`, `billing.balance.low` | Outbox via P1.5 |
| 7 | `tests/Arch/LedgerWritePathTest.php` + `tests/Feature/Billing/Ledger/**` | Chain, append-only, checkpoints, concurrency, atomicity |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P9.3
