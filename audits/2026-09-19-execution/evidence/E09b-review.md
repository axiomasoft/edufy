# E09b — independent model review

## Reviewer identity

- **Model / effort (observed):** Grok 4.6 (Cursor Agent); high.
- **Mode:** review с доведением до PASS (RUNBOOK): при дефекте acceptance — правки в scope этапа + перепрогон. Writable: продукт/тесты в scope, `evidence/E09b/hashes.txt`, этот файл; on PASS also `progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`, `evidence/E09b.md`.
- **Executor claims in `evidence/E09b.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — branch `feat/edufy-core`; not a clean commit |
| `evidence/E09b/hashes.txt` | **18/18 match after reviewer refresh** (HEAD/date lines skipped) |

Executor hashes were stale on three test files (`GenerationRetryTest`, `ProductionCreditsTest`, `Inv65_StyleProfileOnDispatchTest`) — files changed ~40s after `hashes.txt` was written. Reviewer also Pint-fixed three hashed PHP files and removed a no-effect `use LogicException` from Inv65. Product pipeline sources (`GenerateScript` / `GenerateStoryboard` / `RunConsistencyCheck` / `AssembleModule` / parsers / `RequirePipelineActor` / `FakeLlmDriver`) kept executor digests.

## Reviewer edits (this session)

| Path | Change |
|---|---|
| `ContentDemoCourseSeeder.php`, `ContentStudioServiceProvider.php`, `ContentPipelineTest.php` | Pint: `ordered_imports` (+ ContentPipeline class/FQCN/braces) |
| `Inv65_StyleProfileOnDispatchTest.php` and five sibling ContentEngine Pest files | Removed no-effect `use LogicException` in non-namespaced files (`failOnWarning`) |
| `stages.json` + `stages/E09b.md` `read` | `Pipeline/ArchiveModule.php` → `Publication/ArchiveModule.php` after wrapper deletion |
| `evidence/E09b/hashes.txt` | Recalculated 18 paths |

**Product application logic was not changed.**

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/RUNBOOK.md`, `CONTINUATION.md`, `progress.md`, `stages/E09b.md`, `evidence/E09b.md`, `evidence/E09b/hashes.txt`, `evidence/E09a-review.md` (format)
- F16 in `audits/2026-09-19-edufy-audit.md`; S04 wrapper nit in `audits/2026-09-19-structure-and-naming.md`
- `GenerateScript.php`, `GenerateStoryboard.php`, `RunConsistencyCheck.php`, `AssembleModule.php`, `RequirePipelineActor.php`, `ContentScriptFromAiOutput.php`, `ContentConsistencyFromAiOutput.php`, `ContentAssemblyFromAiOutput.php`
- `FakeLlmDriver.php`, `AgentRunnerGateway.php`, `ContentStudioServiceProvider.php`, `Publication/ArchiveModule.php`, `RestartModule.php` (residual), `ContentDemoCourseSeeder.php`
- Target tests: `ContentPipelineTest.php`, `ProductionManifestTest.php`, `ContentDemoCourseTest.php`, `ProductionCreditsTest.php`, `GenerationRetryTest.php`, `Inv65_StyleProfileOnDispatchTest.php`, `tests/Feature/Invariants/ContentEngine/`

## Acceptance verification

### F16 — no factory actor / literal approved content in application paths; AI output, verdict, storage artifact

| Requirement | Code behavior | Test coverage |
|---|---|---|
| No `User::factory()` in Application | Zero matches under `Modules/ContentStudio/src`. `RequirePipelineActor` throws if `actorId` missing/empty. Demo seeder factories are explicit seed fixtures | `ContentPipelineTest` — requires explicit actor |
| Script/storyboard from attested AI output, not literals | `GenerateScript` runs `ContentScriptWriter`, requires `isAttested` + `output`, parses via `ContentScriptFromAiOutput`, creates **draft** then stamps `approved` + `approved_by = actorId`. `GenerateStoryboard` re-parses the same attested script output into scenes (duration 42 from fixture, not hardcoded 30 / `Scene 1`) | `persists script and storyboard from ai output` — `visual-from-ai:` / `audio-from-ai:` / `scene-from-ai:` |
| Negative consistency verdict does not advance FSM | `RunConsistencyCheck` reads `passed`/`verdict`; fail → job `Failed`, return `null`, no `module.consistency_pass` | `does not advance module when consistency verdict fails` |
| Missing assembly artifact does not succeed | `AssembleModule` requires `storage_ref` then `Storage::disk(default)->exists`; missing → job `Failed`, no `VidAsset`, no `module.assemble`. Fake LLM returns a ref only; bytes are written by test/seeder helpers | `does not assemble when storage artifact is missing`; happy path `contentPipelinePrepareAssemblyArtifact` |
| Demo uses fake wiring | Seeder sets `aicore.llm.driver=fake`, fake video/TTS adapters, writes assembly bytes, then pipeline | `ContentDemoCourseTest` |

Same-call draft→approve is the operator `actorId` (human principal), not `User::factory()`. Separate human QA remains later (`SubmitForQa` / review). Accepted for this card.

### S04:archive-wrapper — forwarding `Pipeline\ArchiveModule` removed

Wrapper file absent. `ContentStudioServiceProvider` and `ContentPipelineTest` bind/call `Publication\ArchiveModule` only. No remaining `Pipeline\ArchiveModule` references.

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `docker compose ps` | `app`, `pgsql`, `redis` up; **queue/scheduler not running** |
| `pg_isready` (pgsql) | accepting connections, exit **0** |
| `run-test-artisan.php tinker` | `env=testing`, `db=edufy_test`, `fs=testing`, root `/var/www/html/storage/framework/testing`, `cache/session=array`, `queue=sync`, `config_cached=false` |
| Other `pg_stat_activity` on `edufy_test` (excl. self) | **0** |
| `migrate:status` (wrapper) | exit **0** |

Preflight **PASS** — DB-mutating target suite allowed. Host Pest against the same `assembled/` directory failed with `UnableToWriteFile` because that subdirectory is `www-data` with ACL `mask::---`; **Docker `www-data` is the isolated writer**. Reviewer target runs used `docker compose exec`.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Isolation | compose / `pg_isready` / tinker / `pg_stat_activity` / `migrate:status` | **0** | see table |
| Host Pest (invalid FS ACL) | `php scripts/test-artisan.php --compact --no-tia` (6 paths) | **2** | 22 passed / 3 errors — `assembled/` permission; **not product FAIL** |
| Target suite (Docker + PAO) | `docker compose exec -T -e CURSOR_AGENT=1 app php scripts/test-artisan.php --compact --no-tia` (6 paths) | process **1** / PAO **passed** | **25 passed**, 104 assertions, ~18.9s; [target-contentstudio-review.json](E09b/target-contentstudio-review.json) |
| ContentEngine invariants | same wrapper on `tests/Feature/Invariants/ContentEngine/` | process **1** / PAO **passed** | **24 passed**, 55 assertions, ~16.4s; [target-contentengine-review.json](E09b/target-contentengine-review.json) |
| Pint hashed PHP (after fix) | `vendor/bin/pint --test --format=agent` (18 paths) | **0** | `{"tool":"pint","result":"passed"}` |
| PHPStan scoped (9 src files) | `phpstan analyse` pipeline + FakeLlm | **1** | file_errors **5**: AssembleModule disk mixed; GenerateScript `course_id`/max cast; GenerateStoryboard `ai_task_id` — typing, **not F16 holes**. [phpstan-e09b.json](E09b/phpstan-e09b.json) |
| Audit package | `python3 audits/2026-09-19-execution/validate.py` | **0** | after review file + Publication `read` path |

**Not run (do not treat as PASS):** Deptrac delta; full Pest; hosted CI (E17); global PHPStan.

Process exit **1** with PAO `result=passed` and no `warnings` matches the Feature Pest/`failOnWarning` wrapper residual recorded on E07. Assertions were green. Not treated as failed tests.

## Findings

No **Major** defects for E09b acceptance (F16, S04:archive-wrapper) on this snapshot.

| Sev | Location | Note |
|---|---|---|
| **Nit** | `RestartModule.php` | Still writes literal `visual-restart` / `audio-restart` **draft** (not approved, not in F16 named files). Residual placeholder for `module.restart`. |
| **Nit** | PHPStan 5 file_errors | Eloquent property / `config()` mixed — **deferred E16** |
| **Nit** | Pest process exit 1 | PAO passed; wrapper residual |
| **Nit** | Host `assembled/` ACL | Docker-only writer; do not treat host Pest on that dir as product evidence |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E09b.md`) | Disposition |
|---|---|
| Reviewer must confirm F16 on snapshot | **Confirmed** |
| Global PHPStan / Deptrac / CI | **Deferred** E16/E17 |
| Real external providers | **Out of scope** (explicit fake fixtures only) |

## Verdict

**PASS**

F16: production pipeline paths require an explicit actor, persist script/storyboard from attested AI output, fail closed on a negative consistency verdict, and refuse assembly without a real testing-disk artifact. S04: `Pipeline\ArchiveModule` wrapper is gone; callers use `Publication\ArchiveModule`. Target suites green on Docker isolation. Stage **E09b** may be marked **VERIFIED**.

---

```text
Вердикт: approve
Находки:
1. [nit] RestartModule still uses literal draft visual/audio-restart — not approved F16 path.
2. [nit] Scoped PHPStan 5 file_errors (Eloquent/config mixed) — E16.
3. [nit] Pest process exit 1 with PAO passed — wrapper residual, not assertion failure.
Прогон инструментов: tests Docker (ok 25 passed + 24 passed ContentEngine, PAO passed, process exit 1); pint (ok after fix); phpstan scoped (exit 1, 5 file_errors typing); validate.py (ok); hashes 18/18 after refresh
Не проверено: Deptrac delta, full Pest, hosted CI, global PHPStan
```
