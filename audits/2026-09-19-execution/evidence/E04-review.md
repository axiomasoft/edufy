# E04 — independent model review

## Reviewer identity

- **Model / effort (observed):** Grok 4.6 (Cursor Agent subagent); high effort for this session.
- **Mode:** read-only product code; single writable artifact: this file.
- **Executor claims in `evidence/E04.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — large unrelated tree (branch `feat/edufy-core`); E04 hashed paths are modified in the worktree; not a clean commit |
| `evidence/E04/hashes.txt` | **6/6 match** — `sha256sum` on every listed path equals recorded digest |

Hashes verified:

```
7ad3794abe4378fb243df892d16e982aeeba2ab430bc538409da67407b1eb1bd  Modules/Journal/src/Application/Finalization/FinalizeTermAction.php
ccb0e25ee1ef530c175108787609effd7907223f2d6c3c858ab90ba2a923a92c  Modules/Journal/src/Domain/Queries/ActiveTeachingsQuery.php
788328e531c181ba7dcd5c900edb44d0efcfc8e55a1a7bc49756c9af77c65cdf  Modules/SchoolOrg/src/Contracts/JournalSubjectReader.php
c707b1436822de9b382f4b3193cdfaf871e28629c3f0cd6fca81d6d1a68d8dbf  Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php
93305652a280bc98dc3846f37779483acb17d18b6a0dfc952ada22b3f5794938  tests/Feature/Journal/TermMark/FinalMarkBoundaryTest.php
9b587b53a40677ad7667d0841a09cdeaf3ad38149270f1cf856dc6ba50dc4a38  tests/Feature/Journal/TermMark/ActiveTeachingsQueryTest.php
```

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/stages/E04.md`, `evidence/E04.md`, `evidence/E04/hashes.txt`
- `audits/2026-09-19-edufy-audit.md` — F02, F15
- `Modules/Journal/src/Application/Finalization/FinalizeTermAction.php`
- `Modules/Journal/src/Policies/JournalPolicy.php`
- `Modules/Journal/CONTEXT.md`
- `Modules/Journal/src/Domain/Queries/ActiveTeachingsQuery.php`
- `Modules/Journal/src/Domain/Queries/EffectiveMarkQuery.php`
- `Modules/Journal/src/Domain/Calculation/TermMarkCalculator.php`
- `Modules/Contingent/src/Contracts/JournalStudentReader.php`
- `Modules/Contingent/src/Infrastructure/JournalStudentReader.php`
- `Modules/SchoolOrg/src/Contracts/JournalSubjectReader.php` (`yearPeriod`)
- `Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php`
- `tests/Feature/Journal/TermMark/FinalMarkBoundaryTest.php`
- `tests/Feature/Journal/TermMark/ActiveTeachingsQueryTest.php`
- `tests/Feature/Journal/TermMark/FinalizeTermActionTest.php` (attempt vs correction)
- `tests/Feature/Journal/Schema/MarkCorrectionConstraintsTest.php`
- Spot-check: `AcademicYearFactory` dates (`2026-09-01`–`2027-05-31`)

## Acceptance verification (code)

### F02 — historical year teaching, not active-only

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Historical owner-relation for the evaluated year | `finalizeFinal` after actor `policy->write` calls `ActiveTeachingsQuery::idsForYear` → `JournalSubjectReader::yearPeriod` (year `starts_on`/`ends_on`) → same overlap as term: `classIdsOverlapping` + `activeTeachingIds`. Missing subject → `Ученик не участвовал в преподавании в оцениваемом учебном году.` | `FinalMarkBoundaryTest` dataset adult / other-class / other-school → exception + **0** exam rows |
| Not current `is_active` / enrolled(today) | Overlap: `enrolled_at <= endsOn` and (`left_at` null or `left_at > startsOn`). Group members use the same interval. No `is_active` filter. | Left after year: `left_at=2027-06-02`, `is_active=false`, clock `2027-06-15`; year ends `2027-05-31`. Year mark written; `idsForYear` contains the subject |
| Reject other school / class / adult | Foreign class enrollments do not include the target `class_subject_id`. Adult (`parent` user) has no overlapping student enrollment. Other-school student created in a separate tenant run still fails membership on the teacher’s subject. | parameterized `rejects a final mark for a student outside the historical teaching…` |
| Actor permission before/independent of membership | `JournalPolicy::write`: tenant school + admin/director **or** teacher matching `subject.teacherId`. Checked **before** `idsForYear`. | `rejects a final mark from a teacher who does not own the teaching` |
| Year vs subject year | `$subject->academicYearId !== $input->academicYearId` still rejects | pre-existing path; not removed |

`JournalStudentReader::classIdsOverlapping` is interval intersection, not `enrolled($date)`. Term path already used this; year path now reuses `idsOverlapping`.

### F15 — exam_weighted uses effective leaf, not original PK

| Requirement | Evidence |
|---|---|
| Effective leaf, not original PK | `examNumericValue`: load given exam row (scoped to student/subject/year/`exam`) → `EffectiveMarkQuery::roots` → `effective(rootIds)` → **one** `numeric_value` of the leaf |
| No double-count of corrections | Calculator receives a single `examNumericValue`. Chain 2→4→5 yields **one** exam root (`corrects_mark_id` null) and three exam rows. Year `exam_weighted` with **original** PK stores value `5` |
| Discriminator vs superseded 2 | Direct `TermMarkCalculator::year(..., examNumericValue: '2', examWeight: '0.2')` on terms 4+5 yields value `4`; stored year is `5`. Formula: avg(4,5)=4.5; `4.5*0.8+5*0.2=4.6→5` vs `4.5*0.8+2*0.2=4.0→4` |
| Attempt ≠ correction | Exam re-`finalizeFinal` after a root exists → `изменение возможно только коррекцией`. `correct()` is append-only (new row, `corrects_mark_id`). Term retakes still grouped by `assignment_id`/`attempt` in `applyRetakeRule` (`FinalizeTermActionTest`) |
| Calculator contract | `TermMarkCalculator` documents callers supply effective leaves; year method weights one exam numeric, does not sum the chain |

CONTEXT: корень / коррекция / действующая оценка / попытка сдачи remain distinct; E04 did not collapse attempt into correction.

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"` | accepting connections, exit **0** |
| `run-test-artisan.php tinker` `app()->environment()` | `testing` |
| `current_database()` | `edufy_test` (matches `^[a-z0-9_]+_test$`) |
| `filesystems.default` | `testing` |
| `cache` / `session` / `queue` | `array` / `array` / `sync` |
| `bootstrap/cache/config.php` | absent |
| Other `pg_stat_activity` on current DB | **0** |
| compose services | `app` / `pgsql` / `redis` healthy; **no** queue/scheduler |

Preflight **PASS** — DB tests allowed. `migrate:fresh` **not** run.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Hashes | `sha256sum` × 6 vs `evidence/E04/hashes.txt` | **0** | 6/6 match |
| Isolation | `pg_isready`; tinker env/db/fs (+ cache/session/queue/sessions) | **0** | testing / edufy_test / testing |
| Target suite (card E04) | `make test ARGS='--compact --no-tia tests/Feature/Journal/TermMark/FinalMarkBoundaryTest.php tests/Feature/Journal/TermMark/FinalizeTermActionTest.php tests/Feature/Journal/TermMark/ActiveTeachingsQueryTest.php tests/Unit/Journal/Calculation/TermMarkCalculatorTest.php tests/Feature/Journal/Schema/MarkCorrectionConstraintsTest.php'` | **0** | **22 passed**, 80 assertions, seed **1789835391** |

**Not run (do not treat as PASS):** concurrency helper (`concurrency.php`); Pint; PHPStan; full Pest; hosted CI. Stage card asked to check concurrency in an isolated DB separately; this review skipped it per owner instruction.

## Findings

No **Major** or **Minor** defects found for F02/F15 acceptance on this snapshot.

| Sev | Location | Note |
|---|---|---|
| **Nit** | `JournalSubjectReader::activeTeachingIds` | Name still says “active”; implementation is interval overlap. Acceptable; year path reuses it. |
| **Nit** | `examNumericValue` + `FinalMarkBoundaryTest` | Mid-chain `examMarkId` is not a separate case; `roots`→`effective` covers it. Executor already recorded this residual. |
| **Nit** | `ClassSubject.teacher_id` | Actor check uses current teaching owner, not historical teacher assignment. F02 is student participation over year dates; residual matches executor. |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E04.md`) | Disposition |
|---|---|
| Historical teaching = class/group overlap with **year dates**, not `ClassSubject.teacher_id` history | **Accepted** for F02 student-membership gate. |
| Stored year `numeric_value` is scale of rounded `value` (`5.00`), not raw calculator `4.60` | **Accepted** — pre-existing final-mark format; F15 is which exam leaf enters the calculator, not how the rounded letter/digit is stored. |
| Year finalize not called with mid-chain exam ID in tests | **Accepted** — code path is the same `roots`→leaf. |
| Illegal marks already written were not cleaned | **Accepted** — append-only / no delete, per stage rollback rule. |
| Concurrency helper | **Not re-run** here; not scored PASS. |

## Verdict

**PASS**

F02 and F15 hold on the hashed snapshot: year finalization uses historical year overlap (not `is_active`); other school/class/adult and non-owner teacher are rejected; a student who left after the year can still receive a year mark; `exam_weighted` consumes the effective exam leaf from the original PK without summing the correction chain; attempt vs correction remains distinct. Target tests green, exit **0**. Stage may proceed to owner **VERIFIED** after progress update (reviewer did not modify `progress.md`).

---

```text
Вердикт: approve
Находки:
1. [nit] Modules/SchoolOrg/src/Infrastructure/JournalSubjectReader.php:69 — имя activeTeachingIds при overlap-семантике. Как чинить: не обязательно в E04.
2. [nit] FinalizeTermAction::examNumericValue — mid-chain examMarkId не покрыт отдельным тестом. Как чинить: опциональный кейс с ID коррекции.
3. [nit] JournalPolicy::write — текущий ClassSubject.teacher_id, не история смены учителя. Как чинить: вне F02, если понадобится исторический teacher.
Прогон инструментов: tests (ok 22 passed, exit 0, seed 1789835391); pint NOT_RUN; phpstan NOT_RUN; concurrency helper NOT_RUN
Не проверено: concurrency.php, Pint, PHPStan, full Pest, hosted CI
```
