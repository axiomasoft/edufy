# E13b — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 with Grok 4.6 · high scrutiny checklist (same session, review-with-fix per RUNBOOK); dedicated Composer subagent not invoked — acceptance re-verified by re-reading contract diffs + target tests.
- **Executor claims in `evidence/E13b.md`:** verified below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| `evidence/E13b/hashes.txt` | 30 paths (Files/SchoolOrg/Journal contracts + mapping + arch test) |
| Files Domain enums | **no `*.php`** under `Modules/Files/src/Domain/Enums` |
| Public Files return | `FileData` (not `File`) |

## Files read

- `stages/E13b.md`, `RUNBOOK.md`, `evidence/E13b.md`
- `Modules/Files/src/Contracts/{FileData,UploadFile,AttachableVisibility,AttachmentKind,ScanStatus,FileVisibility}.php`
- `Modules/SchoolOrg/src/Contracts/{SchoolData,SchoolClassData,JournalSubjectData,JournalSubjectReader}.php`
- `Modules/Journal/src/Contracts/{AssignmentWriter,AssignmentInput,AssignmentData}.php`
- `Modules/Journal/src/Application/Homework/IssueAssignmentAction.php`
- `tests/Arch/FoundationContractsSurfaceTest.php`

## Acceptance verification

| Requirement | Result |
|---|---|
| Нет чужих mutable models/internal enums в public signatures | **PASS** — arch + reflection on readers/writers |
| Callers обновлены, named args совместимы | **PASS** — `issue(input:)`; SchoolData mocks |
| Учебные/файловые feature suites зелёные | **PASS** — 99 passed seed 1789871267 |
| Deptrac без новых bypasses | **PASS** — `FilesContracts`/`SchoolOrgContracts` остаются `~`; enums в Contracts |
| Isolation preflight `edufy_test` | **PASS** — exclusive, 0 pending |

## Commands re-run (reviewer)

| Command | Exit | Notes |
|---|---:|---|
| Foundation + HomeworkWorkflow + FilesTest | **0** | 27 passed, seed 1789871515 |
| `python3 audits/2026-09-19-execution/validate.py` | **0** | errors [] |

## Reviewer edits

- `IssueAssignmentAction` — `$terms->term()` bound to local `$term` after null-check (PHPStan `property.nonObject` на `JournalTermData|null`)
- `File::toData()` — coerce/refresh DB defaults so guarded `scan_status`/`visibility` не роняют upload
- `ClubVettingAttachmentsTest` — `canPublish(file: $file->toData())`
- hashes пересчитаны после правок

## Out of scope / not regressions of E13b

- `TenantBypassTest` / `SingleWritePathTest` (Showcase erasure) — чужой dirty scope
- `ClubVettingAttachmentsTest` invalid submit/resubmit rollback при `RefreshDatabase` + `transactional()` no-op nested TX
- PHPStan Eloquent `@property` на owner models — P16.10/E16
- Timetable entry array bags; Contingent process arrays; Platform File lifecycle — E13c/E13d

## Verdict

**PASS** — P16.12 / E13b acceptance на snapshot; stage **VERIFIED**.
