# E08 — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 (Cursor Agent); default effort for this session.
- **Mode:** review с доведением до PASS (RUNBOOK): при дефекте acceptance — правки в scope этапа + перепрогон; writable: продукт в scope, `evidence/E08/hashes.txt` при изменениях, этот файл; on PASS also `progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`. Эта сессия: дефектов не найдено, продукт не менялся.
- **Executor claims in `evidence/E08.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — 555 lines `git status --short` (branch `feat/edufy-core`); E08 hashed paths match recorded digests; not a clean commit |
| `evidence/E08/hashes.txt` | **23/23 match** — `sha256sum` on every listed path equals recorded digest (HEAD line matches) |

Hashes verified (all OK; full list in `evidence/E08/hashes.txt`).

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/RUNBOOK.md`, `CONTINUATION.md`, `progress.md`, `stages/E08.md`, `evidence/E08.md`, `evidence/E08/hashes.txt`, `templates/stage-result.md`, `evidence/E07-review.md` (format reference)
- `Modules/AiCore/src/Application/Run/StartAgentRun.php`, `ConfirmAgentRun.php`
- `Modules/AiCore/src/Infrastructure/Persistence/AgentTaskReaderImpl.php`
- `Modules/Journal/src/Application/Homework/RejectAiCheckAction.php`, `ConfirmAiCheckAction.php`, `ReviewAndReturnAction.php`, `ResolveSubmissionTerm.php`, `HomeworkAiCheckObserver.php`
- `Modules/Journal/src/JournalServiceProvider.php` (PHPStan residual line)
- Target tests (spot + suite): `AgentRunnerLifecycleTest.php` (F04 reader paths), `HomeworkCheckE2eTest.php` (F14 fault/recover/race/term), `HomeworkAiCheckConcurrencyTest.php`, full card suite per `stages/E08.md`

## Acceptance verification

### F04 — automatic output before complete; reader for auto/prescreen/confirm without second metering

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Automatic agents (`confirmRequired=false`) persist output before `complete` | `StartAgentRun::dispatchLlm`: after `metering->record` once, non-confirm path runs `DB::transaction` with `writer->writeOutput` then `complete->execute` | `exposes validated automatic output through the public reader after complete` (LessonSummary → Completed + payload count 1) |
| Confirm-required path stores output on `await_confirmation`, not on complete-only | `task.await_confirmation` payload includes `output` | `keeps confirmation-path output available before confirm…` |
| Prescreen / no confirmation status on output read | Moderation agent completes; reader returns verdict array | `exposes prescreen output through the public reader without a confirmation status` |
| Public reader reads `ai_task_payloads.output` | `AgentTaskReaderImpl::output` queries payload table, decodes JSON | Lifecycle tests above |
| Confirm does not rewrite output or re-meter | `ConfirmAgentRun::confirm` fires confirm + complete only; `ConfirmAiCheckAction` asserts `outputAfter === outputBefore`; tokens/credit_entry unchanged in lifecycle test | Lifecycle + E2E confirm path |

Metering: single `metering->record` in `dispatchLlm` before branch; no second LLM call on confirm.

### F14 — atomic reject AI check (lock+TX, fault rollback, recover, confirm↔reject)

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Reject holds submission lock for whole unit | `RejectAiCheckAction::reject` outer `DB::transaction`; `Submission::lockForUpdate()` first | E2E fault tests roll back when observer fails after `task` / `review` / `cleared` |
| Task reject under confirmation with idempotent `rejected` | `ConfirmAgentRun::reject`: TX + `AiTask::lockForUpdate()`; already `Rejected` → return | `is safe to reject an already rejected AI check twice`; FSM idempotent cases in `AiTaskFsmTest` (suite) |
| Recover split brain (task rejected, submission `ai_checked`) | `ai_checked` branch calls `rejectLinkedTask` (no-op if rejected) then review + clear `ai_task_id` | `recovers a rejected task left on an ai_checked submission` |
| Confirm after reject / reject after confirm | Status guards on task/submission | `does not confirm after reject or reject after confirm` |
| Two workers confirm↔reject | Real `Symfony\Component\Process` workers on `edufy_test` | `HomeworkAiCheckConcurrencyTest` — 1 passed, 9 assertions |

Fault injection: `HomeworkAiCheckObserver::failAt` between steps; prod observer is test-only hook pattern (no prod side effects in default binding).

### S04:journal-term — shared `ResolveSubmissionTerm`

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Single resolver for manual + AI paths | `ConfirmAiCheckAction` and `ReviewAndReturnAction` inject `ResolveSubmissionTerm` | `HomeworkWorkflowTest` manual term (suite); E2E `rejects AI confirmation when assignment and submission terms diverge` |
| Matching term_ids pass through; mismatch throws | `resolve()` equality check + throw on divergence | E2E term mismatch |
| Both null → resolve by session date / `JournalSubjectReader`, write both rows | Lines 25–37 `ResolveSubmissionTerm.php` | Covered via workflow/boundary tests in refresh suite |

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `pg_isready` (pgsql container) | accepting connections, exit **0** |
| `run-test-artisan.php tinker` `app()->environment()` | `testing` |
| `current_database()` | `edufy_test` |
| `filesystems.default` / testing root | `testing` / `/var/www/html/storage/framework/testing` |
| `cache` / `session` / `queue` | `array` / `array` / `sync` |
| `bootstrap/cache/config.php` | absent (`config_cached`: false) |
| Other `pg_stat_activity` on `edufy_test` (excl. self) | **0** (before refresh suite and before concurrency) |
| `migrate:status` (wrapper) | Many app migrations **Pending** on shared test DB; target suites use `DatabaseMigrations` / per-test DDL — same pattern as E07 review |

Preflight **PASS** — DB-mutating target suite allowed. `migrate:fresh` **not** run.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Hashes | `sha256sum` × 23 vs `evidence/E08/hashes.txt` | **0** | 23/23 match |
| Isolation | `pg_isready`; tinker env/db/fs/cache/session/queue/config; `pg_stat_activity` | **0** | see table above |
| Target suite (card E08) | `php scripts/test-artisan.php --no-tia` AgentRunnerLifecycle, AiTaskFsm, AiTaskOutbox, AiTaskWriteGuard, Inv41_42, CreditBijection, HomeworkCheckE2e, Inv20, HomeworkWorkflow, SubmissionBoundary | **0** | **99 passed**, 310 assertions, seed **1789845530**, ~90.1s |
| Concurrency (separate) | `php scripts/test-artisan.php --no-tia` HomeworkAiCheckConcurrencyTest | **0** | **1 passed**, 9 assertions, seed **1789845631**, ~8.0s |
| Pint E08 PHP paths (from hashes) | `vendor/bin/pint --test --format=json` (module + test PHP paths) | **0** | no violations |
| PHPStan E08 src (11 files) | `phpstan analyse …` on hashed `Modules/` paths | **1** | file_errors **1** — `JournalServiceProvider.php:104` `argument.type` on `NamedStateMachine::register()` `modelClass` (matches [E08/phpstan-e08.json](E08/phpstan-e08.json); pre-existing pattern, not output/reject/term logic) |
| Audit package | `python3 audits/2026-09-19-execution/validate.py` | **0** | 25 stages, 0 errors |

Reviewer logs: [E08/target-refresh-review.log](E08/target-refresh-review.log), [E08/target-concurrency-review.log](E08/target-concurrency-review.log).

Executor logs [E08/target-refresh-rerun.txt](E08/target-refresh-rerun.txt) (seed `1789844963`, 99 passed) and [E08/target-concurrency.txt](E08/target-concurrency.txt) (seed `1789845066`, 1 passed) — same composition and counts; reviewer seeds differ (PHPUnit random order).

**Not run (do not treat as PASS):** Deptrac delta; full Pest; hosted CI (E17); global PHPStan.

## Findings

No **Major** or **Minor** defects for E08 acceptance (F04, F14, S04:journal-term) on this snapshot.

| Sev | Location | Note |
|---|---|---|
| **Nit** | `JournalServiceProvider.php:104` | Scoped PHPStan `class-string<Model>` vs `SubmissionMachine::model()` string — executor residual; **deferred E16**; does not invalidate F04/F14/S04 fixes. |
| **Nit** | Historical `completed` tasks without payload | No backfill by design (card); reader still returns null for those rows. |
| **Nit** | Reject path | No `SKIP LOCKED`; serialization via `Submission::lockForUpdate()` + concurrency test — acceptable. |
| **Nit** | `migrate:status` Pending on shared `edufy_test` | Per-test migrations; acceptance via green feature suites. |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E08.md`) | Disposition |
|---|---|
| PHPStan scoped 1 file_error | **Deferred E16** — matches reviewer re-run; not introduced by E08 behavioral changes reviewed here. |
| Old completed tasks without payload | **Accepted** — documented forward-only writers. |
| No `SKIP LOCKED` on homework reject | **Accepted** — lock order + concurrency test. |
| Global PHPStan / Deptrac / CI | **Deferred** E16/E17 per runbook. |

## Verdict

**PASS**

F04: automatic path writes output in the same transaction as complete; prescreen and confirm-path outputs are readable via `AgentTaskReader` without a second metering/LLM pass. F14: reject runs under submission lock and outer transaction with test-proven rollback, recovery, idempotency, and confirm↔reject ordering; two-process race is consistent. S04:journal-term: shared `ResolveSubmissionTerm` in confirm and manual return with mismatch guard. Snapshot hashes match; target suite and concurrency test green on reviewer run. Stage **E08** may be marked **VERIFIED**.

---

```text
Вердикт: approve
Находки:
1. [nit] JournalServiceProvider PHPStan class-string — E16, not E08 blocker.
2. [nit] No backfill for legacy completed tasks without payload.
3. [nit] migrate:status Pending on shared test DB — per-test migrations.
Прогон инструментов: tests (ok 99+1 passed, exit 0, seeds 1789845530 / 1789845631); pint (ok); phpstan scoped (1 file_error baseline JSP:104); validate.py (ok); hashes 23/23
Не проверено: Deptrac delta, full Pest, hosted CI
```
