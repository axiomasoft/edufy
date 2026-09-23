# E07 — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 (Cursor Agent); default effort for this session.
- **Mode:** read-only product code; writable artifacts: this file; on PASS also `progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`.
- **Executor claims in `evidence/E07.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — large unrelated tree (branch `feat/edufy-core`); E07 hashed paths match recorded digests; not a clean commit |
| `evidence/E07/hashes.txt` | **21/21 match** — `sha256sum` on every listed path equals recorded digest |

Hashes verified (all OK; full list in `evidence/E07/hashes.txt`).

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/RUNBOOK.md`, `stages/E07.md`, `evidence/E07.md`, `evidence/E06-review.md`, `evidence/E07/hashes.txt`, `templates/stage-result.md`
- `audits/2026-09-19-edufy-audit.md` — F03
- `docs/03_Dev/design/12_MONETIZATION.md` — webhook financial unit (payment + invoice + ledger + inbox `processed`)
- `Modules/Billing/src/Application/Webhooks/ProcessWebhookEvent.php`, `ReceiveProviderWebhook.php`, `PermanentWebhookException.php`, `RetryableWebhookException.php`, `WebhookProcessingObserver.php`
- `Modules/Billing/src/Presentation/Console/ProcessWebhooksCommand.php`
- `Modules/Billing/src/Domain/Enums/WebhookStatus.php`, `Domain/Models/PaymentWebhook.php`
- `Modules/Billing/database/migrations/2026_09_19_180000_add_webhook_retry_fields.php`, `config/billing.php`
- `Modules/Platform/src/Infrastructure/Tenancy/TenantContextResolver.php` (`runPlatform` = context switch only)
- `Modules/Platform/src/Infrastructure/StateMachine/NamedStateMachine.php` — `transactional()` joins caller TX when `transactionLevel > 0`
- Target tests: `WebhooksTest.php` (F03 block), `WebhookConcurrencyTest.php`, `WebhookIdempotencyTest.php`, `PaymentsTest.php`, `RefundEntryRuleTest.php`, `BillingSchemaTest.php` (retryable schema row)

## Acceptance verification (F03 — code + tests)

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Financial unit = payment + invoice + ledger + inbox `processed` in **one** DB transaction | `ProcessWebhookEvent::execute`: `runPlatform` then `DB::transaction` with `lockForUpdate` inbox → `dispatch` → observer `processed` → `markProcessed`. FSM `fire()` uses nested join when `transactionLevel > 0` (`NamedStateMachine::transactional`) | Fault injection after `payment` / `invoice` / `processed`; ledger mock failure — all roll back to pending/issued/0 purchase + inbox `retryable`, replay succeeds |
| `runPlatform` is **not** the transaction boundary | `TenantContextResolver::runPlatform` only sets platform context; TX opened inside `ProcessWebhookEvent` | — |
| Inbox row lock held until financial TX commits | `PaymentWebhook::lockForUpdate()` first statement inside the same `DB::transaction` as payment/invoice/ledger/processed | Implicit in rollback tests; concurrency test exercises two workers on same webhook |
| Succeeded payment + unfinished invoice recovered | `applySucceeded`: no early return on already `Succeeded`; `settleInvoice` for issued/overdue | `recovers a succeeded payment with an unfinished invoice` |
| Early webhook (no payment row) → retryable; later one purchase | `RetryableWebhookException` when payment missing; `recordFailure` → `retryable` + backoff | `retries an early webhook after the local payment appears` |
| Permanent invalid ≠ retryable; command does not requeue | Event kind validated before payment lookup → `PermanentWebhookException`; `isPermanent` true; command selects only `received` + `retryable` | `does not requeue a permanent invalid webhook` (`invoice.voided`); `promotes exhausted retryable failures to terminal failed` |
| Two workers → one purchase | Inbox + payment locks under single TX; idempotent processed | `WebhookConcurrencyTest` — two real PHP processes, PostgreSQL `edufy_test`, 1 purchase |
| Refund path not regressed | Refund branch unchanged in `dispatch`; same TX envelope | `RefundEntryRuleTest` `refunds once through the webhook unit…` |
| Dedup / at-least-once delivery | `ReceiveProviderWebhook` `insertOrIgnore` on `(provider, external_event_id)` | `WebhookIdempotencyTest`, receive duplicate cases in `WebhooksTest` |

Failure recording: outer `catch` calls `recordFailure` in a **separate** `DB::transaction` after the financial TX has rolled back — retryable vs terminal per exception type and `billing.webhook.max_attempts`.

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `pg_isready` (pgsql container) | accepting connections, exit **0** |
| `run-test-artisan.php tinker` `app()->environment()` | `testing` |
| `current_database()` | `edufy_test` |
| `filesystems.default` / testing root | `testing` / `/var/www/html/storage/framework/testing` |
| `cache` / `session` / `queue` | `array` / `array` / `sync` |
| `bootstrap/cache/config.php` | absent (`config_cached`: false) |
| Other `pg_stat_activity` on `edufy_test` (excl. self) | **0** |
| `migrate:status` (wrapper) | Many app migrations **Pending** on shared test DB snapshot; target suites use `DatabaseMigrations` / schema tests apply billing path — `BillingSchemaTest` includes retryable inbox columns (**passed**) |

Preflight **PASS** — DB-mutating target suite allowed. `migrate:fresh` **not** run.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Hashes | `sha256sum` × 21 vs `evidence/E07/hashes.txt` | **0** | 21/21 match |
| Isolation | `pg_isready`; tinker env/db/fs/cache/session/queue/config; `pg_stat_activity` | **0** | see table above |
| Target suite (card E07) | `php scripts/test-artisan.php --no-tia` WebhooksTest, WebhookConcurrencyTest, WebhookIdempotencyTest, PaymentsTest, RefundEntryRuleTest, BillingSchemaTest | **0** | **45 passed**, 213 assertions, seed **1789843232**, ~34.0s |
| Pint E07 PHP paths (from hashes) | `vendor/bin/pint --test --format=json` (21 paths) | **0** | passed (no violations) |
| PHPStan E07 webhook src (8 files) | `phpstan analyse …` | **0** | file_errors **0** (matches [E07/phpstan-e07.json](E07/phpstan-e07.json)) |
| Audit package | `python3 audits/2026-09-19-execution/validate.py` | **0** | 25 stages, 0 errors |

Reviewer log: [E07/target-webhooks-review.log](E07/target-webhooks-review.log).

Executor log [E07/target-webhooks.txt](E07/target-webhooks.txt): same suite composition, seed `1789842898`, 45 passed — consistent with reviewer re-run (seed differs; counts match).

**Not run (do not treat as PASS):** Deptrac delta; full Pest; hosted CI (E17); global PHPStan.

## Findings

No **Major** or **Minor** defects for E07 acceptance (F03) on this snapshot.

| Sev | Location | Note |
|---|---|---|
| **Nit** | `ProcessWebhooksCommand` | No `SKIP LOCKED`; serialization relies on inbox `lockForUpdate` — acceptable per executor; concurrency test green. |
| **Nit** | `eventKind()` | `str_contains` for succeeded/failed/refunded preserved; tests use canonical `payment.*` types. |
| **Nit** | Historical inbox `failed` (pre-fix) | Command does not auto-replay; owner must call `ProcessWebhookEvent::execute()` — documented in E07 evidence. |
| **Nit** | `migrate:status` on shared `edufy_test` | Shows broad **Pending** while per-test `DatabaseMigrations` applies billing DDL; schema acceptance covered by `BillingSchemaTest` retryable row. |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E07.md`) | Disposition |
|---|---|
| Old `failed` rows not picked up by command | **Accepted** — forward-fix + owner replay; not E07 regression. |
| No `SKIP LOCKED` | **Accepted** — lock semantics + concurrency test. |
| Fuzzy event type matching | **Accepted** — unchanged contract; tests use explicit types. |
| Global PHPStan / CI | **Deferred** E16/E17 per runbook. |

## Verdict

**PASS**

F03 is addressed: one transaction holds inbox lock through payment, invoice, ledger, and `processed`; partial failure rolls back financial state and records retryable or terminal inbox status; recovery paths for early webhook and succeeded-but-unsettled invoice; permanent invalid distinct from retryable; two-worker concurrency yields one purchase; refund webhook behavior preserved. Snapshot hashes match; target suite green on reviewer run. Stage **E07** may be marked **VERIFIED**.

---

```text
Вердикт: approve
Находки:
1. [nit] ProcessWebhooksCommand — no SKIP LOCKED; inbox lock + test suffice.
2. [nit] Pre-fix failed inbox rows — manual owner replay only.
3. [nit] migrate:status Pending on shared test DB vs per-test migrations — schema test covers retryable columns.
Прогон инструментов: tests (ok 45 passed, exit 0, seed 1789843232); pint (ok); phpstan scoped webhook src (ok 0 file_errors); validate.py (ok); hashes 21/21
Не проверено: Deptrac delta, full Pest, hosted CI
```
