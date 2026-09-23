# E04 — additional review snapshot (BLOCKED, env)

Это **дополнительный** snapshot, не замена PASS-отчёта [E04-review.md](E04-review.md).
Протокол: не переписывать старые отчёты. Файл восстановлен 2026-09-19 после несанкционированной перезаписи.

Причина BLOCKED: Feature RefreshDatabase упал на untracked Billing migration `use LogicException;`
(`2026_09_19_120000_add_seq_to_bil_credit_entries.php`). Это дефект окна E06, не регрессия hashed E04 paths.
На текущем дереве `use LogicException;` в миграции **уже снят** (E06). E04 **не** REOPENED: продукт F02/F15 не опровергнут.

---

## Reviewer identity

- **Model / effort (observed):** Grok 4.6 · high (Cursor Agent, laravel-reviewer subagent). This is a new read-only session, not the executor.
- **Mode:** product code untouched. Single writable artifact: this file (overwrites any prior `E04-review.md`).
- **Executor claims in `evidence/E04.md`:** treated as assertions, not proof.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` — **matches required** |
| Worktree | **dirty** — large unrelated tree on `feat/edufy-core` (status `--short` ~546 lines). E04 hashed paths are modified vs HEAD; not a clean commit |
| `evidence/E04/hashes.txt` | **yes — 6/6 match** (`sha256sum` identical before and after this review’s test attempt) |

```
7ad3794abe4378fb243df892d16e982aeeba2ab430bc538409da67407b1eb1bd  Modules/Journal/src/Application/Finalization/FinalizeTermAction.php
ccb0e25ee1ef530c175108787609effd7907223f2d6c3c858ab90ba2a923a92c  Modules/Journal/src/Domain/Queries/ActiveTeachingsQuery.php
788328e531c181ba7dcd5c900edb44d0efcfc8e55a1a7bc49756c9af77c65cdf  Modules/SchoolOrg/src/Contracts/JournalSubjectReader.php
c707b1436822de9b382f4b3193cdfaf871e28629c3f0cd6fca81d6d1a68d8dbf  Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php
93305652a280bc98dc3846f37779483acb17d18b6a0dfc952ada22b3f5794938  tests/Feature/Journal/TermMark/FinalMarkBoundaryTest.php
9b587b53a40677ad7667d0841a09cdeaf3ad38149270f1cf856dc6ba50dc4a38  tests/Feature/Journal/TermMark/ActiveTeachingsQueryTest.php
```

## Files actually read

- `audits/2026-09-19-execution/stages/E04.md`, `templates/stage-result.md`, `MODEL-ROUTING.md`, `evidence/E04.md`, `evidence/E04/hashes.txt`, `progress.md`
- `audits/2026-09-19-edufy-audit.md` — F02, F15
- `Modules/Journal/src/Application/Finalization/FinalizeTermAction.php` (`finalizeFinal`, `examNumericValue`, `correct`, `applyRetakeRule`)
- `Modules/Journal/src/Policies/JournalPolicy.php`
- `Modules/Journal/CONTEXT.md` (корень / коррекция / действующая оценка / попытка сдачи)
- `Modules/Journal/src/Domain/Queries/ActiveTeachingsQuery.php`
- `Modules/Journal/src/Domain/Queries/EffectiveMarkQuery.php`
- `Modules/Journal/src/Domain/Calculation/TermMarkCalculator.php` (`year`)
- `Modules/Journal/src/Application/Marks/JournalEvents.php`
- `Modules/Journal/src/Application/Marks/MarkValueValidator.php`
- `Modules/Journal/src/Domain/Models/Mark.php` (cast `numeric_value` decimal:2)
- `Modules/Contingent/src/Contracts/JournalStudentReader.php`
- `Modules/Contingent/src/Infrastructure/JournalStudentReader.php` (`classIdsOverlapping`)
- `Modules/SchoolOrg/src/Contracts/JournalSubjectReader.php` (`yearPeriod`)
- `Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php`
- `Modules/SchoolOrg/src/Domain/Models/AcademicYear.php` (`BelongsToSchool`, date casts)
- `Modules/SchoolOrg/database/factories/AcademicYearFactory.php` (`2026-09-01`–`2027-05-31`)
- `tests/Feature/Journal/Marks/JournalFixture.php`
- `tests/Feature/Journal/TermMark/FinalMarkBoundaryTest.php`
- `tests/Feature/Journal/TermMark/ActiveTeachingsQueryTest.php`
- `tests/Feature/Journal/TermMark/FinalizeTermActionTest.php` (attempt vs correction)
- `tests/Unit/Journal/Calculation/TermMarkCalculatorTest.php`
- `tests/Feature/Journal/Schema/MarkCorrectionConstraintsTest.php`
- Unrelated blocker source: `Modules/Billing/database/migrations/2026_09_19_120000_add_seq_to_bil_credit_entries.php` (untracked; `use LogicException;`)

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `docker compose exec -T pgsql sh -lc 'pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"'` | accepting connections, exit **0** |
| `run-test-artisan.php tinker` `app()->environment()` | `testing` |
| `current_database()` | `edufy_test` |
| `filesystems.default` | `testing` |
| cache / session / queue | `array` / `array` / `sync` |
| other `pg_stat_activity` on `edufy_test` (preflight) | **0** |

Preflight **PASS** — Feature tests were therefore allowed. `migrate:fresh` / `db:wipe` **not** run (forbidden). After the failed suite, `edufy_test` schema is **no longer trusted** (RefreshDatabase aborted mid-migrate); not repaired.

## Commands run

| Check | Command | Exit | Counts / notes | Итог |
|---|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` | PASS |
| Hashes | `sha256sum` × 6 vs `hashes.txt` | **0** | 6/6 match (also after failed tests) | PASS |
| Isolation preflight | `pg_isready`; tinker env/db/fs/cache/session/queue; `pg_stat_activity` | **0** | testing / edufy_test / testing; 0 other sessions | PASS |
| Pint E04 PHP | `docker compose exec -T app vendor/bin/pint --test --format=json` on 6 hashed paths | **0** | `"files":[]` | PASS |
| PHPStan E04 src | `docker compose exec -T app vendor/bin/phpstan analyse --error-format=json --memory-limit=1G` 4 src files | **1** | `file_errors` **90** — Eloquent `property.notFound` / `argument.type` on Mark/SchoolOrg models; new `examNumericValue` inherits `numeric_value` mixed; `idsOverlapping` list vs array. Same class of gap as executor log, not an F02/F15 logic defect | scoped, not product FAIL |
| Target suite (card E04) | `make test ARGS='--compact --no-tia tests/Feature/Journal/TermMark/FinalMarkBoundaryTest.php tests/Feature/Journal/TermMark/FinalizeTermActionTest.php tests/Feature/Journal/TermMark/ActiveTeachingsQueryTest.php tests/Unit/Journal/Calculation/TermMarkCalculatorTest.php tests/Feature/Journal/Schema/MarkCorrectionConstraintsTest.php'` | **2** | **19 failed**, **3 passed**, 19 assertions, seed **1789838966**. The 3 greens are the DB-free `TermMarkCalculatorTest`. Feature files aborted while loading untracked Billing migration `use LogicException;` then `edufy_test` lost a coherent `migrations` catalog (undefined `migrations`, duplicate `cache`) | **FAIL (env)** — not scored as E04 product FAIL |
| Concurrency helper | `tests/Feature/Journal/TermMark/concurrency.php` | — | skipped: exclusivity after the failed suite is unclear; schema no longer trusted | **NOT_RUN** |
| Full Pest / hosted CI / Deptrac | — | — | out of stage | **NOT_RUN** |

Do not treat NOT_RUN or the failed Feature re-run as PASS.

## Acceptance on the hashed code (static)

### F02 — historical year teaching, not current membership

| Requirement | Code on this snapshot | Tests on this snapshot |
|---|---|---|
| Foreign school / other class / adult rejected | `finalizeFinal` (after `JournalPolicy::write`) requires `$this->teachings->idsForYear(...)` to contain `classSubjectId`. `idsForYear` uses `yearPeriod` (year `starts_on`/`ends_on`) then the same overlap as term: `classIdsOverlapping` (`enrolled_at <= endsOn` and `left_at` null or `> startsOn`) + `activeTeachingIds` (group interval overlap). **No `is_active` / `enrolled(today)`.** | Dataset in `FinalMarkBoundaryTest` adult / other-class / other-school. **Not independently green in this session** (Feature suite env-fail) |
| Student who left AFTER the evaluated year can still be finalized | Factory year ends `2027-05-31`. Test sets `left_at=2027-06-02`, `is_active=false`, clock `2027-06-15`. Overlap with year dates still holds | Same Feature file; `ActiveTeachingsQueryTest` `idsForYear` contains the subject. **Not independently green here** |
| Actor permission still required | `policy->write` runs **before** `idsForYear`; outsider teacher message is the policy string | Dedicated test in `FinalMarkBoundaryTest`. **Not independently green here** |

`JournalStudentReader` contract unchanged; year path reuses historical overlap, not current membership.

### F15 — exam_weighted uses effective exam leaf

| Requirement | Code on this snapshot |
|---|---|
| Effective leaf of the correction chain, not original PK | `examNumericValue`: scoped exam row → `EffectiveMarkQuery::roots` → `effective(rootIds)` → **one** leaf `numeric_value`. Works for root or mid-chain IDs (test only passes root PK) |
| Multiple corrections not double-counted | Calculator receives a single `examNumericValue`. Chain 2→4→5: three exam rows, one root (`corrects_mark_id` null). Terms 4+5 average 4.5; `4.5*0.8+5*0.2=4.6→5` vs original 2 → `4.0→4` |
| Attempt vs correction preserved | `correct()` still append-only. Re-`finalizeFinal(exam)` still «только коррекцией». `applyRetakeRule` still groups homework by `assignment_id`/`attempt` (`FinalizeTermActionTest`) — not collapsed into corrections |
| Final value format | Stored `value` is scale alphabet (`$manualValue ?? $calculation->value`); stored `numeric_value` is `MarkValueValidator::numericValue` of that value (decimal:2 reads as `5.00`), not calculator raw `4.60` |

CONTEXT terms remain distinct. PHPStan 90 is the pre-existing model-property hole, not a new F15 logic bug.

## Executor claims vs this snapshot

| Claim | Holds on hashed **code**? | Independently confirmed by this session’s Feature tests? |
|---|---|---|
| F02 fixed | **Yes** (static + tests as written) | **No** — Feature suite did not complete |
| F15 fixed | **Yes** (static + tests as written) | **No** — Feature suite did not complete |

No new **Major** defect found **in the E04 delta**. Residual risks recorded by the executor (year overlap ≠ teacher_id history; mid-chain ID untested; illegal marks not deleted; stored numeric is scale of rounded value) are accepted for F02/F15 scope.

## Findings

No Major / Minor in the six hashed E04 paths.

1. **[Nit]** `Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php:69` — `activeTeachingIds` still named “active” while the predicate is interval overlap. Year path reuses it; rename is out of E04.
2. **[Nit]** `FinalizeTermAction.php:347` / `FinalMarkBoundaryTest.php:192` — year finalize with a **mid-chain** `examMarkId` is not a separate case; `roots`→leaf covers it in code.
3. **[Nit]** `JournalPolicy.php:31` — write still uses current `ClassSubject.teacher_id`, not historical teacher assignment. F02 is student participation over year dates.

**Environment (not an E04 product finding, but it blocks this review):** untracked `Modules/Billing/database/migrations/2026_09_19_120000_add_seq_to_bil_credit_entries.php:12` (`use LogicException;` — no effect / ErrorException). Feature RefreshDatabase loads it and aborts. Reviewer must not edit that file. Subsequent `edufy_test` catalog is inconsistent; not repaired (`migrate:fresh` forbidden).

## Verdict

**BLOCKED**

F02 and F15 look fixed on the hashed snapshot, and Pint is clean, but this reviewer session **could not independently re-run the card Feature suite to green**. The failure is an unrelated dirty Billing migration plus a damaged test catalog, not a demonstrated regression in the six E04 paths. PASS is refused because a failed/blocked check is not treated as green. Re-review after the test window is exclusive and `edufy_test` is a coherent isolated schema (without touching E04 product files). Concurrency helper remains **NOT_RUN**.

---

```text
Вердикт: needs-work
Находки:
1. [nit] Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php:69 — имя activeTeachingIds при overlap-семантике. Как чинить: не обязательно в E04.
2. [nit] FinalizeTermAction.php:347 — mid-chain examMarkId не покрыт отдельным тестом. Как чинить: опциональный кейс с ID коррекции.
3. [nit] JournalPolicy.php:31 — текущий ClassSubject.teacher_id, не история смены учителя. Как чинить: вне F02.
Прогон инструментов: phpstan (90 file_errors, pre-existing model stubs; exit 1), pint (ok, 0 files), tests (19 failed / 3 passed, exit 2, seed 1789838966 — Feature RefreshDatabase aborted by unrelated untracked Billing migration; Unit TermMarkCalculatorTest green)
Не проверено: concurrency.php (NOT_RUN); Feature F02/F15 scenarios independently green; full Pest; hosted CI; Deptrac. edufy_test schema after the failed run is not trusted; migrate:fresh not run.
```
